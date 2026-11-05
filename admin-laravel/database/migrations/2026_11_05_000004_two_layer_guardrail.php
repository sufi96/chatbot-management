<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The guardrail in two layers.
     *
     * The admin guardrail now runs on every bot, so guard_enabled is no longer
     * read; it stays until a later clean-up drops it. What a super admin lets
     * one bot skip is guard_exemptions: {category: {by, by_name, at}}.
     *
     * A bot's own rules are the add-on: guard_custom_enabled switches them on,
     * guard_topics are its input rules (unchanged), and guard_output_rules are
     * what it must never say, with guard_output_refusal sent in place of an
     * answer that broke one. withheld_content keeps that answer for the
     * operator.
     *
     * A bot that blocked topics before keeps blocking them: its add-on starts
     * switched on. Profanity is a new category; an install that saved its own
     * choice of categories has it added, since a stored choice hides the
     * default.
     */
    public function up(): void
    {
        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->json('guard_exemptions')->nullable();
            $table->boolean('guard_custom_enabled')->default(false);
            $table->text('guard_output_rules')->nullable();
            $table->text('guard_output_refusal')->nullable();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->text('withheld_content')->nullable();
        });

        DB::table('bot_profiles')->whereNotNull('guard_topics')->get(['id', 'guard_topics'])
            ->filter(fn ($bot) => trim((string) $bot->guard_topics) !== '')
            ->each(fn ($bot) => DB::table('bot_profiles')->where('id', $bot->id)->update(['guard_custom_enabled' => true]));

        $stored = DB::table('app_settings')->where('key', 'guard_categories')->first();
        if ($stored) {
            $chosen = array_values(array_filter(array_map('trim', explode(',', (string) $stored->value))));
            if (!in_array('profanity', $chosen, true)) {
                $chosen[] = 'profanity';
                DB::table('app_settings')->where('key', 'guard_categories')->update(['value' => implode(',', $chosen)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('withheld_content');
        });

        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->dropColumn(['guard_exemptions', 'guard_custom_enabled', 'guard_output_rules', 'guard_output_refusal']);
        });
    }
};
