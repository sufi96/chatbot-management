<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The welcome screen: what a visitor sees before a chat starts.
     *
     * - bot_profiles.welcome_blocks: an ordered list of blocks (image, text,
     *   notice, field, page_break), cleaned on save by App\Support\WelcomeBlocks.
     * - welcome_layout: 'single' (one page) or 'pages' (split at page breaks).
     * - widget_character_url: a full-height picture beside the open chat.
     * - chat_conversations.visitor_details: what the visitor gave, stored by
     *   the engine with the first message. See api-engine/visitor.py.
     */
    public function up(): void
    {
        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->boolean('welcome_enabled')->default(false);
            $table->string('welcome_layout', 10)->default('single');
            $table->string('welcome_start_label', 60)->nullable();
            $table->json('welcome_blocks')->nullable();
            $table->string('widget_character_url', 500)->nullable();
        });

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->json('visitor_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn('visitor_details');
        });

        Schema::table('bot_profiles', function (Blueprint $table) {
            $table->dropColumn(['welcome_enabled', 'welcome_layout', 'welcome_start_label', 'welcome_blocks',
                'widget_character_url']);
        });
    }
};
