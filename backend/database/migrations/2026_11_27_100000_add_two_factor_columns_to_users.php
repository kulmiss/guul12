<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    /**
     * Two-step sign-in for staff in Nova (an authenticator app code after the password).
     * Students never use these columns. Each column is added only if it is missing: Fortify's own
     * migration (or an older copy of the project) may already have added the same columns.
     */
    public function up(): void
    {
        $add = [
            'two_factor_secret' => fn (Blueprint $t) => $t->text('two_factor_secret')->nullable()->after('password'),
            'two_factor_recovery_codes' => fn (Blueprint $t) => $t->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret'),
            'two_factor_confirmed_at' => fn (Blueprint $t) => $t->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes'),
        ];
        foreach ($add as $column => $define) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', $define);
            }
        }
    }

    public function down(): void
    {
        $existing = array_values(array_filter(self::COLUMNS, fn (string $c): bool => Schema::hasColumn('users', $c)));
        if ($existing !== []) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn($existing));
        }
    }
};
