<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The solved PDF of a unit's review exercise, uploaded in Nova (private storage, never in git).
     */
    public function up(): void
    {
        Schema::table('textbook_reviews', function (Blueprint $table) {
            $table->string('pdf_path')->nullable()->after('question_count');
            $table->unsignedInteger('pdf_bytes')->nullable()->after('pdf_path');
        });
    }

    public function down(): void
    {
        Schema::table('textbook_reviews', function (Blueprint $table) {
            $table->dropColumn(['pdf_path', 'pdf_bytes']);
        });
    }
};
