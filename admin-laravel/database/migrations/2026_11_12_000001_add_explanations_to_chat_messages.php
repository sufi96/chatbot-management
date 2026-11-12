<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why an answer said what it said, for the operator (the engine's explain.py):
     *
     * - evidence: JSON, the query searched and each passage the model was given
     *   with the scores that chose it. Never sent to the visitor.
     * - confidence: high, medium or low; null when nothing was looked up.
     * - attribution: JSON, each passage's measured influence on the answer,
     *   written only when a super admin asks for it.
     */
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->longText('evidence')->nullable();
            $table->string('confidence', 10)->nullable()->index();
            $table->longText('attribution')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['confidence']);
            $table->dropColumn(['evidence', 'confidence', 'attribution']);
        });
    }
};
