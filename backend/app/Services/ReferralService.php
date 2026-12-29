<?php

namespace App\Services;

use App\Enums\PremiumPlan;
use App\Models\Device;
use App\Models\PremiumGrant;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Invite a friend: the friend enters the inviter's code soon after first opening the app. When the
 * friend has really studied (enough real answers in time), the inviter gets Premium days, up to a
 * monthly limit. All numbers are settings (Nova).
 */
class ReferralService
{
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly Settings $settings,
        private readonly PremiumService $premium,
    ) {}

    public function codeFor(User $user): string
    {
        $existing = User::query()->whereKey($user->id)->value('referral_code');
        if (is_string($existing)) {
            return $existing;
        }
        for ($try = 0; ; $try++) {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }
            try {
                // Only if still empty: two requests at once keep the first code.
                User::query()->whereKey($user->id)->whereNull('referral_code')->update(['referral_code' => $code]);

                return (string) User::query()->whereKey($user->id)->value('referral_code');
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) {
                    throw $e;
                }
            }
        }
    }

    /** True while the student may still enter a friend's code. */
    public function canEnterCode(User $user): bool
    {
        return ! $user->isStaff()
            && $user->created_at->copy()->addDays($this->settings->int('referral_enter_days'))->isFuture()
            && ! Referral::query()->where('invitee_id', $user->id)->exists();
    }

    /**
     * @param  string  $deviceKey  the phone's one-way Android ID code
     * @return string|null null when linked, else an error code: not_found, own_code, too_late, already_invited, phone_used
     */
    public function enterCode(User $invitee, string $code, string $deviceKey): ?string
    {
        $inviter = User::query()->where('referral_code', strtoupper(trim($code)))->first();
        if ($inviter === null || $inviter->isStaff()) {
            return 'not_found';
        }
        if ($inviter->id === $invitee->id) {
            return 'own_code';
        }
        if (Referral::query()->where('invitee_id', $invitee->id)->exists()) {
            return 'already_invited';
        }
        if (! $this->canEnterCode($invitee)) {
            return 'too_late';
        }
        $phone = Device::hashHardwareKey($deviceKey);
        if (! $this->isNewPhone($invitee, $phone)) {
            return 'phone_used';
        }
        try {
            Referral::query()->create([
                'inviter_id' => $inviter->id, 'invitee_id' => $invitee->id, 'invitee_phone' => $phone, 'status' => Referral::PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two taps at the same time: tell which unique rule stopped the second one.
            return Referral::query()->where('invitee_phone', $phone)->where('invitee_id', '!=', $invitee->id)->exists() ? 'phone_used' : 'already_invited';
        }

        return null;
    }

    /**
     * A new phone (owner, QUESTIONS #40): it never belonged to another account (the inviter's
     * included), no other invite used it, and it never counted before (kept after deletion,
     * with no link to a student).
     */
    private function isNewPhone(User $invitee, string $phone): bool
    {
        return ! DB::table('referral_phones')->where('hardware_hash', $phone)->exists()
            && ! Device::query()->where('hardware_hash', $phone)->where('user_id', '!=', $invitee->id)->exists()
            && ! Referral::query()->where('invitee_phone', $phone)->exists();
    }

    /** Remembers that this friend's phone has counted once (no student is linked). */
    public function rememberCountedPhone(Referral $referral): void
    {
        if ($referral->invitee_phone !== null) {
            DB::table('referral_phones')->insertOrIgnore(['hardware_hash' => $referral->invitee_phone, 'created_at' => Carbon::now()]);
        }
    }

    /**
     * Called after each upload: makes the friend's referral valid once they answered enough real
     * questions in time, and rewards the inviter (within the monthly limit).
     */
    public function check(User $invitee): void
    {
        $referral = Referral::query()->where('invitee_id', $invitee->id)->where('status', Referral::PENDING)->first();
        if ($referral === null) {
            return;
        }
        $deadline = $referral->created_at->copy()->addDays($this->settings->int('referral_qualify_days'));
        if (Carbon::now()->greaterThan($deadline)) {
            $referral->forceFill(['status' => Referral::EXPIRED])->save();

            return;
        }

        // Different questions answered for real: answering the same question again counts once.
        $real = (int) DB::table('attempt_answers')
            ->join('attempts', 'attempts.id', '=', 'attempt_answers.attempt_id')
            ->where('attempts.user_id', $invitee->id)
            ->where('attempt_answers.too_fast', false)
            ->where('attempt_answers.created_at', '>=', $referral->created_at)
            ->distinct()
            ->count('attempt_answers.question_id');
        if ($real < $this->settings->int('referral_min_answers')) {
            return;
        }

        DB::transaction(function () use ($referral): void {
            // Only one request turns it valid.
            $won = Referral::query()->whereKey($referral->id)->where('status', Referral::PENDING)
                ->update(['status' => Referral::VALID, 'valid_at' => Carbon::now()]);
            if ($won === 1) {
                $this->rememberCountedPhone($referral);
                $this->reward($referral->inviter);
            }
        });
    }

    /**
     * Gives the inviter the rewards that waited because of the monthly limit, once a new month
     * has started (the app tells them a reward "is waiting for next month"). Called when the
     * inviter opens the invite screen or uploads answers, so it never depends on a new friend.
     */
    public function releaseWaiting(User $inviter): void
    {
        if ($inviter->isStaff() || $this->settings->int('referral_premium_days') <= 0) {
            return;
        }
        $group = max(1, $this->settings->int('referral_friends_per_reward'));
        $unrewarded = Referral::query()
            ->where('inviter_id', $inviter->id)
            ->where('status', Referral::VALID)
            ->whereNull('premium_grant_id')
            ->count();
        // Two cheap counts first: most students have nothing waiting.
        if ($unrewarded < $group || $this->rewardsThisMonth($inviter) >= $this->settings->int('referral_max_per_month')) {
            return;
        }
        DB::transaction(fn () => $this->reward($inviter));
    }

    /**
     * Gives the inviter Premium for every full group of counted friends that has no reward yet,
     * within the monthly limit. Friends over the limit wait for the next month.
     */
    private function reward(User $inviter): void
    {
        if ($inviter->isStaff() || $this->settings->int('referral_premium_days') <= 0) {
            return;
        }
        // One reward check per inviter at a time, so two friends counting at once cannot share a group.
        User::query()->whereKey($inviter->id)->lockForUpdate()->first();
        $group = max(1, $this->settings->int('referral_friends_per_reward'));

        while ($this->rewardsThisMonth($inviter) < $this->settings->int('referral_max_per_month')) {
            $waiting = Referral::query()
                ->where('inviter_id', $inviter->id)
                ->where('status', Referral::VALID)
                ->whereNull('premium_grant_id')
                ->orderBy('valid_at')->orderBy('id')
                ->limit($group)
                ->pluck('id');
            if ($waiting->count() < $group) {
                return;
            }
            $grant = $this->premium->grant($inviter, PremiumPlan::Referral, null, null,
                'Friends invited: referrals #'.$waiting->implode(', #'));
            Referral::query()->whereIn('id', $waiting)->update(['premium_grant_id' => $grant->id]);
        }
    }

    private function rewardsThisMonth(User $inviter): int
    {
        return PremiumGrant::query()
            ->where('user_id', $inviter->id)
            ->where('plan', PremiumPlan::Referral)
            ->where('created_at', '>=', Carbon::now(DailyChallengeService::TIMEZONE)->startOfMonth()->utc())
            ->count();
    }

    /**
     * @return array{code: string, pending: int, valid: int, rewarded_days: int, can_enter_code: bool, reward_days: int, min_answers: int, qualify_days: int, max_per_month: int, friends_per_reward: int, toward_next: int, waiting_rewards: int}
     */
    public function summary(User $user): array
    {
        $this->releaseWaiting($user);
        $mine = Referral::query()->where('inviter_id', $user->id);
        $group = max(1, $this->settings->int('referral_friends_per_reward'));
        $unrewarded = (clone $mine)->where('status', Referral::VALID)->whereNull('premium_grant_id')->count();
        $grants = PremiumGrant::query()
            ->whereIn('id', (clone $mine)->whereNotNull('premium_grant_id')->select('premium_grant_id'))
            ->whereNull('revoked_at')
            ->get(['starts_at', 'ends_at']);

        return [
            'code' => $this->codeFor($user),
            'pending' => (clone $mine)->where('status', Referral::PENDING)->count(),
            'valid' => (clone $mine)->where('status', Referral::VALID)->count(),
            'rewarded_days' => (int) $grants->sum(fn (PremiumGrant $g): int => (int) round($g->starts_at->diffInDays($g->ends_at))),
            'can_enter_code' => $this->canEnterCode($user),
            'reward_days' => $this->settings->int('referral_premium_days'),
            'min_answers' => $this->settings->int('referral_min_answers'),
            'qualify_days' => $this->settings->int('referral_qualify_days'),
            'max_per_month' => $this->settings->int('referral_max_per_month'),
            'friends_per_reward' => $group,
            // Counted friends not yet part of a reward: "1 of 3" toward the next one, and full
            // groups that wait for next month because of the monthly limit.
            'toward_next' => $unrewarded % $group,
            'waiting_rewards' => intdiv($unrewarded, $group),
        ];
    }
}
