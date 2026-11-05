<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * guard_enabled stopped being read when the admin guardrail began running
     * on every bot (2026_11_05_000004_two_layer_guardrail). A bot's own rules
     * are switched by guard_custom_enabled.
     */
    public function up(): void
    {
        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->dropColumn('guard_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->boolean('guard_enabled')->default(false);
        });
    }
};
