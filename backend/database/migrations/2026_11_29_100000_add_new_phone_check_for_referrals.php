<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invites count only on a new phone (owner, QUESTIONS #40). The phone sends a one-way code of
     * its Android ID; the server stores only a keyed hash of that code (Device::hashHardwareKey).
     */
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('hardware_hash', 64)->nullable()->index()->after('device_hash');
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->string('invitee_phone', 64)->nullable()->unique()->after('invitee_id');
        });
        // Phones that already counted once as an invited friend: only the keyed hash, no student.
        Schema::create('referral_phones', function (Blueprint $table) {
            $table->string('hardware_hash', 64)->primary();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_phones');
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropUnique(['invitee_phone']);
            $table->dropColumn('invitee_phone');
        });
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['hardware_hash']);
            $table->dropColumn('hardware_hash');
        });
    }
};
