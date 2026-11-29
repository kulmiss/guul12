<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The two-step sign-in migration must also work on a database where Fortify's own migration
 * (or an older copy of the project) already added the same columns. That crashed on the
 * owner's PC: "Duplicate column name 'two_factor_secret'".
 */
class TwoFactorMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_11_27_100000_add_two_factor_columns_to_users.php');

        return $migration;
    }

    private function up(): void
    {
        $migration = $this->migration();
        assert(method_exists($migration, 'up'));
        $migration->up();
    }

    private function down(): void
    {
        $migration = $this->migration();
        assert(method_exists($migration, 'down'));
        $migration->down();
    }

    public function test_it_runs_when_the_columns_already_exist(): void
    {
        $this->down();
        // What Fortify's own migration adds.
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->after('password')->nullable();
            $table->text('two_factor_recovery_codes')->after('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->after('two_factor_recovery_codes')->nullable();
        });

        $this->up();

        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), $column);
        }
    }

    public function test_it_adds_only_the_missing_columns(): void
    {
        $this->down();
        Schema::table('users', fn (Blueprint $table) => $table->text('two_factor_secret')->nullable());

        $this->up();

        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), $column);
        }
        $this->down();
        $this->assertFalse(Schema::hasColumn('users', 'two_factor_secret'));
    }
}
