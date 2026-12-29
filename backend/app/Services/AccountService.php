<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Attempt;
use App\Models\AuditLog;
use App\Models\Bookmark;
use App\Models\Device;
use App\Models\PremiumGrant;
use App\Models\User;
use App\Services\Auth\GoogleIdentity;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Anonymous accounts (one per install) and optional Google sign-in.
 */
class AccountService
{
    use DetectsConcurrencyErrors;

    public function __construct(private readonly StudentIdGenerator $ids) {}

    /**
     * Finds the account for this install, or creates a new anonymous one.
     *
     * @return array{0: User, 1: bool} the user and whether it was just created
     */
    public function registerDevice(string $installId, string $platform, ?string $appVersion, ?string $deviceKey = null): array
    {
        $hash = Device::hashInstallId($installId);
        $hardware = $deviceKey === null ? null : Device::hashHardwareKey($deviceKey);
        $now = Carbon::now();

        // The same install can register twice at once (all of the app's requests signed out
        // together). On MySQL the second one then meets a deadlock; it tries again and finds the
        // account the first one made.
        return $this->againOnDeadlock(fn (): array => DB::transaction(function () use ($hash, $hardware, $platform, $appVersion, $now): array {
            $device = Device::query()->with('user')->where('device_hash', $hash)->lockForUpdate()->first();

            if ($device !== null) {
                $device->forceFill(['last_seen_at' => $now, 'app_version' => $appVersion, 'platform' => $platform]);
                if ($hardware !== null) {
                    $device->hardware_hash = $hardware;
                }
                $device->save();

                return [$device->user, false];
            }

            $user = new User;
            $user->student_id = $this->ids->generate();
            $user->role = UserRole::Student;
            $user->last_active_at = $now;
            $user->save();

            Device::query()->create([
                'user_id' => $user->id,
                'device_hash' => $hash,
                'hardware_hash' => $hardware,
                'platform' => $platform,
                'app_version' => $appVersion,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);

            return [$user, true];
        }));
    }

    /**
     * Runs [$work] again (at most 3 times in all) when the database stopped it because another
     * request held the same rows. Any other error is thrown at once.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function againOnDeadlock(callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $work();
            } catch (\Throwable $e) {
                if ($try >= 3 || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * An app installed before the invite check sends its phone code once. Only this student's own
     * install is updated.
     */
    public function rememberDeviceKey(User $user, string $installId, string $deviceKey): void
    {
        Device::query()->where('user_id', $user->id)->where('device_hash', Device::hashInstallId($installId))
            ->update(['hardware_hash' => Device::hashHardwareKey($deviceKey)]);
    }

    /**
     * Links Google to the current account, or moves this phone's progress into the account
     * that already uses this Google identity (sign-in on a new phone).
     *
     * @throws AccountConflict when the current account is already linked to a different Google identity
     */
    public function signInWithGoogle(User $current, GoogleIdentity $identity): User
    {
        if ($current->isStaff()) {
            throw new AccountConflict('Staff accounts cannot use Google sign-in in the app.');
        }

        if ($current->google_sub !== null && $current->google_sub !== $identity->sub) {
            throw new AccountConflict('This phone is signed in with another Google account.');
        }

        return DB::transaction(function () use ($current, $identity): User {
            $existing = User::query()->where('google_sub', $identity->sub)->lockForUpdate()->first();

            if ($existing === null || $existing->id === $current->id) {
                $current->google_sub = $identity->sub;
                if ($identity->emailVerified && $identity->email !== null && $current->email === null
                    && ! User::query()->where('email', $identity->email)->exists()) {
                    $current->email = $identity->email;
                }
                $current->save();

                AuditLog::write($current, 'account.google_linked', $current);

                return $current;
            }

            if ($existing->isStaff()) {
                throw new AccountConflict('This Google account belongs to a staff member.');
            }

            $this->mergeInto($current, $existing);

            return $existing;
        });
    }

    /**
     * Moves progress from an anonymous account into the signed-in account, then deletes the anonymous one.
     */
    private function mergeInto(User $from, User $into): void
    {
        $knownAttempts = Attempt::query()->where('user_id', $into->id)->pluck('client_uuid')->all();

        Attempt::query()->where('user_id', $from->id)
            ->whereNotIn('client_uuid', $knownAttempts)
            ->update(['user_id' => $into->id]);

        $knownBookmarks = Bookmark::query()->where('user_id', $into->id)->pluck('question_id')->all();

        Bookmark::query()->where('user_id', $from->id)
            ->whereNotIn('question_id', $knownBookmarks)
            ->update(['user_id' => $into->id]);

        Device::query()->where('user_id', $from->id)->update(['user_id' => $into->id]);

        // Premium paid on this phone's student ID must not be lost.
        PremiumGrant::query()->where('user_id', $from->id)->update(['user_id' => $into->id]);

        $this->moveTheRest($from, $into);

        AuditLog::write($into, 'account.merged', $into, ['from_student_id' => $from->student_id]);

        $from->tokens()->delete();
        $from->delete();
    }

    /**
     * Deleting the phone's account deletes every row that still points to it, so everything else is
     * moved too: friends' battles, payment requests, reports, ad rewards, today's AI use (the daily
     * limit), friends invited with this code, random exam draws. A row stays behind (and goes with the
     * account) only where the kept account already has the same row, or where it would make the student
     * battle, report or invite themselves. Being invited is not moved: the kept account is not new.
     */
    private function moveTheRest(User $from, User $into): void
    {
        $f = $from->id;
        $i = $into->id;

        foreach (['payment_requests', 'ad_rewards', 'ai_requests', 'random_exam_draws'] as $table) {
            DB::table($table)->where('user_id', $f)->update(['user_id' => $i]);
        }

        DB::table('battles')->where('creator_id', $f)->where(fn ($q) => $q->whereNull('opponent_id')->orWhere('opponent_id', '!=', $i))
            ->update(['creator_id' => $i]);
        DB::table('battles')->where('opponent_id', $f)->where('creator_id', '!=', $i)->update(['opponent_id' => $i]);

        DB::table('referrals')->where('inviter_id', $f)->where('invitee_id', '!=', $i)->update(['inviter_id' => $i]);

        $this->moveUnlessKept('question_reports', 'user_id', $f, $i, ['question_id', 'question_version']);
        $this->moveUnlessKept('ai_feedback', 'user_id', $f, $i, ['ai_explanation_id']);
        $this->moveUnlessKept('nickname_reports', 'reporter_id', $f, $i, ['reported_user_id', 'nickname'], 'reported_user_id');
        $this->moveUnlessKept('nickname_reports', 'reported_user_id', $f, $i, ['reporter_id', 'nickname'], 'reporter_id');
    }

    /**
     * Moves the rows of [$table] whose [$column] is [$from] to [$into], except a row the kept account
     * already has (same values in [$same]: a unique key) and a row whose [$otherSide] is [$into]
     * (a report about oneself). The rows are chosen first: MySQL cannot read the table it updates.
     * Few rows per student, so each moves on its own.
     *
     * @param  list<string>  $same
     */
    private function moveUnlessKept(string $table, string $column, int $from, int $into, array $same, ?string $otherSide = null): void
    {
        $key = fn (object $row): string => implode("\0", array_map(fn (string $c): string => (string) $row->{$c}, $same));
        $kept = DB::table($table)->where($column, $into)->get($same)->map($key)->flip();
        $ids = DB::table($table)->where($column, $from)->get(array_merge(['id'], $same))
            ->reject(fn (object $row): bool => isset($kept[$key($row)]) || ($otherSide !== null && (int) $row->{$otherSide} === $into))
            ->pluck('id');
        foreach ($ids as $id) {
            try {
                DB::table($table)->where('id', $id)->update([$column => $into]);
            } catch (UniqueConstraintViolationException) {
                // The database sees a duplicate the check above missed (e.g. a nickname in other letter
                // case): the row stays behind and goes with the phone's account.
            }
        }
    }
}
