<?php

namespace Tests\Feature;

use App\Models\BotProfile;
use App\Models\System;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The welcome screen a bot can show before a chat starts, and the character
 * picture beside the open chat.
 */
class WelcomeScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
        BotProfile::create(['id' => 'bot_1', 'system_id' => 'sys_test', 'name' => 'Helper', 'model_name' => 'qwen3:8b']);

        $this->editor = User::create(['name' => 'Ed', 'email' => 'ed@example.test', 'password' => 'password', 'global_role' => 'user']);
        $this->editor->systems()->attach('sys_test', ['role' => 'editor']);
    }

    public function test_the_columns_exist(): void
    {
        foreach (['welcome_enabled', 'welcome_layout', 'welcome_start_label', 'welcome_blocks', 'widget_character_url'] as $column) {
            $this->assertTrue(Schema::hasColumn('bot_profiles', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('chat_conversations', 'visitor_details'));
    }

    public function test_a_new_bot_has_no_welcome_screen(): void
    {
        $bot = BotProfile::find('bot_1');
        $this->assertFalse($bot->welcome_enabled);
        $this->assertSame('single', $bot->welcome_layout);
    }
}
