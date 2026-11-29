<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The grades each subject is taught in (owner, 29 Nov: every grade shows its exam subjects,
     * content comes later). Null = use the grades that have units.
     */
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->json('grades')->nullable()->after('stream');
        });
        $this->fillKnownSubjects();
    }

    /**
     * Subjects made by the seeder before this column existed. Staff-made subjects stay as they are.
     */
    public function fillKnownSubjects(): void
    {
        $all = ['english', 'mathematics', 'physics', 'chemistry', 'biology', 'geography', 'history', 'economics'];
        DB::table('subjects')->whereIn('code', $all)->whereNull('grades')->update(['grades' => json_encode([9, 10, 11, 12])]);
        DB::table('subjects')->where('code', 'aptitude')->whereNull('grades')->update(['grades' => json_encode([12])]);
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn('grades');
        });
    }
};
