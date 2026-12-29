<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Daily limits must hold when many requests arrive at the same moment. Seen on MySQL with parallel
 * processes before the fix: a free student got 4 random mocks (limit 1), 6 video unlocks (limit 2)
 * and 35 question reports (limit 30). The fix: lock the student's row, count, save, and only then
 * end the transaction, so the next request waits and sees the new row.
 */
trait ChecksDailyLimitLock
{
    /**
     * Runs [$request] and checks the order: the student's own row is locked, then [$table] is
     * counted, then a row is saved there, before a transaction commits.
     */
    protected function assertCountedAndSavedUnderOneLock(string $table, int $studentId, callable $request): void
    {
        /** @var list<array{0: string, 1: array<int, mixed>}> $steps */
        $steps = [];
        DB::listen(function (QueryExecuted $query) use (&$steps): void {
            $steps[] = [$query->sql, $query->bindings];
        });
        Event::listen(TransactionCommitted::class, function () use (&$steps): void {
            $steps[] = ['COMMIT', []];
        });

        $request();

        $first = function (string $pattern, ?int $binding = null) use (&$steps): ?int {
            foreach ($steps as $i => [$sql, $bindings]) {
                if (preg_match($pattern, $sql) === 1 && ($binding === null || (int) ($bindings[0] ?? 0) === $binding)) {
                    return $i;
                }
            }

            return null;
        };
        $lock = $first('/^select .* from [`"]users[`"] where [`"]users[`"]\.[`"]id[`"] = \?/i', $studentId);
        $count = $first('/^select count\(\*\) as aggregate from [`"]'.$table.'[`"]/i');
        $insert = $first('/^insert into [`"]'.$table.'[`"]/i');
        $commit = $first('/^COMMIT$/');
        $this->assertNotNull($lock, "the student's own row is locked");
        $this->assertNotNull($count, "{$table} is counted");
        $this->assertNotNull($insert, "a row is saved in {$table}");
        $this->assertNotNull($commit);
        $this->assertLessThan($count, $lock, 'locked before counting');
        $this->assertLessThan($insert, $count, 'counted before saving');
        $this->assertLessThan($commit, $insert, 'saved before the lock ends');
        if (DB::getDriverName() !== 'sqlite') {
            // SQLite has no row locks (one writer at a time); MySQL must lock the row.
            $this->assertStringContainsStringIgnoringCase('for update', $steps[$lock][0]);
        }
    }
}
