<?php

namespace Tests\Feature;

use App\Models\BotProfile;
use App\Models\System;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssertsCalmHelp;
use Tests\TestCase;

/**
 * The settings tabs read calm: help sits behind info tips, and only what
 * must be seen before acting stays on screen.
 */
class BotSettingsTidyTest extends TestCase
{
    use RefreshDatabase, AssertsCalmHelp;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
        BotProfile::create(['id' => 'bot_1', 'system_id' => 'sys_test', 'name' => 'Helper', 'model_name' => 'qwen3:8b']);

        $this->editor = User::create(['name' => 'Ed', 'email' => 'ed@example.test', 'password' => 'password', 'global_role' => 'user']);
        $this->editor->systems()->attach('sys_test', ['role' => 'editor']);
    }

    private function brainTab(string $section): string
    {
        return $this->actingAs($this->editor)->get(route('bots.settings', ['bot_1', $section]))->assertOk()->getContent();
    }

    public function test_behaviour_help_is_calm(): void
    {
        $html = $this->brainTab('behaviour');
        $this->assertCalmHelp($html);
        $this->assertGreaterThanOrEqual(5, substr_count($html, 'data-bs-toggle="popover"'));
    }
}
