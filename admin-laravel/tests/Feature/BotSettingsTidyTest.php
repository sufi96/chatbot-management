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

    public function test_brain_help_is_calm(): void
    {
        $this->assertCalmHelp($this->brainTab('brain'));
    }

    public function test_answer_sources_and_search_with_are_segmented(): void
    {
        $html = $this->brainTab('brain');
        $this->assertMatchesRegularExpression('/class="segmented"[^>]*aria-label="Answer sources"/', $html);
        $this->assertMatchesRegularExpression('/class="segmented"[^>]*aria-label="Search with"/', $html);
        foreach (['combine_sources_on', 'combine_sources_off', 'web_search_mode_platform', 'web_search_mode_duckduckgo', 'web_search_mode_own'] as $id) {
            $this->assertStringContainsString('for="' . $id . '" class="segmented-opt"', $html);
        }
    }

    public function test_the_order_list_is_hidden_while_combined(): void
    {
        BotProfile::whereKey('bot_1')->update(['combine_sources' => true]);
        $this->assertMatchesRegularExpression('/id="sourceOrderList"[^>]*class="[^"]*d-none/', $this->brainTab('brain'));
        BotProfile::whereKey('bot_1')->update(['combine_sources' => false]);
        $this->assertDoesNotMatchRegularExpression('/id="sourceOrderList"[^>]*class="[^"]*d-none/', $this->brainTab('brain'));
    }

    public function test_connectors_files_and_safety_help_is_calm(): void
    {
        BotProfile::whereKey('bot_1')->update(['agentic_enabled' => true]);
        foreach (['connectors', 'files', 'safety'] as $tab) {
            $this->assertCalmHelp($this->brainTab($tab));
        }
    }

    public function test_appearance_help_is_calm(): void
    {
        $html = $this->actingAs($this->editor)->get(route('bots.edit', 'bot_1'))->assertOk()->getContent();
        $this->assertCalmHelp($html);
    }
}
