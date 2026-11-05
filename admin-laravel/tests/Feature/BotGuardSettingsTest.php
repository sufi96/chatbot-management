<?php

namespace Tests\Feature;

use App\Models\BotProfile;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\System;
use App\Models\User;
use App\Support\SourceOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BotGuardSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
    }

    private function editor(): User
    {
        $user = User::create([
            'name' => 'Editor', 'email' => 'editor@example.test',
            'password' => 'password', 'global_role' => 'user',
        ]);
        $user->systems()->attach('sys_test', ['role' => 'editor']);

        return $user;
    }

    private function bot(array $overrides = []): BotProfile
    {
        return BotProfile::create(array_merge(
            ['id' => 'bot_1', 'system_id' => 'sys_test', 'name' => 'Helper'], $overrides));
    }

    private function brainPayload(array $overrides = []): array
    {
        return array_merge([
            'system_prompt' => 'Be helpful.', 'retrieval_mode' => 'hybrid',
            'retrieval_top_k' => 5, 'retrieval_candidates' => 30,
            'retrieval_min_score' => 0.02, 'retrieval_fallback' => 'say_unknown',
            'web_search_max_results' => 3, 'web_search_country' => null,
            'top_p' => 1.0, 'top_k_sampling' => null, 'presence_penalty' => 0,
            'frequency_penalty' => 0, 'thinking_level' => 'off',
            'db_max_rows' => 50, 'db_query_timeout' => 10,
            'source_order' => SourceOrder::DEFAULT,
        ], $overrides);
    }

    public function test_the_columns_exist(): void
    {
        $this->assertFalse(Schema::hasColumn('bot_profiles', 'guard_enabled'));
        $this->assertTrue(Schema::hasColumn('bot_profiles', 'guard_refusal'));
        $this->assertTrue(Schema::hasColumn('chat_messages', 'guard_flag'));
    }

    public function test_the_bot_guardrail_is_off_by_default(): void
    {
        $bot = $this->bot()->fresh();

        $this->assertFalse($bot->guard_custom_enabled);
        $this->assertNull($bot->guard_refusal);
        $this->assertNull($bot->guard_exemptions);
    }

    public function test_the_brain_page_offers_it(): void
    {
        $bot = $this->bot();

        $this->actingAs($this->editor())
            ->get(route('bots.settings', [$bot->id, 'safety']))
            ->assertOk()
            ->assertSee('Bot guardrail')
            ->assertSee('name="guard_refusal"', false);
    }

    private function superAdmin(): User
    {
        return User::create([
            'name' => 'Sufi', 'email' => 'super@example.test',
            'password' => 'password', 'global_role' => 'super_admin',
        ]);
    }

    private function saveSafety(User $user, array $fields)
    {
        return $this->actingAs($user)->put(route('bots.brain.update', 'bot_1'), ['section' => 'safety'] + $fields);
    }

    public function test_an_editor_saves_the_bot_guardrail(): void
    {
        $this->bot();

        $this->saveSafety($this->editor(), [
            'guard_custom_enabled' => '1', 'guard_topics' => 'expenses',
            'guard_refusal' => 'Maaf, saya tidak dapat membantu dengan itu.',
            'guard_output_rules' => 'salaries', 'guard_output_refusal' => 'Tak boleh kongsi.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $bot = BotProfile::find('bot_1');
        $this->assertTrue($bot->guard_custom_enabled);
        $this->assertSame('expenses', $bot->guard_topics);
        $this->assertSame('Maaf, saya tidak dapat membantu dengan itu.', $bot->guard_refusal);
        $this->assertSame('salaries', $bot->guard_output_rules);
        $this->assertSame('Tak boleh kongsi.', $bot->guard_output_refusal);
    }

    public function test_an_unticked_power_switch_turns_the_bot_guardrail_off(): void
    {
        $this->bot(['guard_custom_enabled' => true]);

        $this->saveSafety($this->editor(), [])->assertRedirect();

        $this->assertFalse(BotProfile::find('bot_1')->guard_custom_enabled);
    }

    public function test_another_tab_leaves_the_bot_guardrail_alone(): void
    {
        $this->bot(['guard_custom_enabled' => true]);

        $this->actingAs($this->editor())->put(route('bots.brain.update', 'bot_1'),
            ['section' => 'brain'] + $this->brainPayload())->assertRedirect();

        $this->assertTrue(BotProfile::find('bot_1')->guard_custom_enabled);
    }

    public function test_overlong_output_rules_and_refusal_are_refused(): void
    {
        $this->bot();

        $this->saveSafety($this->editor(), [
            'guard_output_rules' => str_repeat('x', 2001), 'guard_output_refusal' => str_repeat('x', 501),
        ])->assertSessionHasErrors(['guard_output_rules', 'guard_output_refusal']);
    }

    public function test_a_super_admin_grants_and_revokes_an_exemption(): void
    {
        $this->bot();
        $admin = $this->superAdmin();

        $this->saveSafety($admin, ['guard_exempt_present' => '1', 'guard_exempt' => ['violence']])
            ->assertSessionHasNoErrors();
        $exempt = BotProfile::find('bot_1')->guard_exemptions;
        $this->assertSame(['violence'], array_keys($exempt));
        $this->assertSame('Sufi', $exempt['violence']['by_name']);
        $this->assertSame($admin->id, $exempt['violence']['by']);
        $this->assertNotEmpty($exempt['violence']['at']);

        $this->saveSafety($admin, ['guard_exempt_present' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(BotProfile::find('bot_1')->guard_exemptions);
    }

    public function test_a_kept_exemption_keeps_who_granted_it(): void
    {
        $this->bot();
        BotProfile::find('bot_1')->forceFill(['guard_exemptions' => [
            'violence' => ['by' => 99, 'by_name' => 'Old', 'at' => '2026-11-01T00:00:00+00:00'],
        ]])->save();

        $this->saveSafety($this->superAdmin(), ['guard_exempt_present' => '1', 'guard_exempt' => ['violence', 'hate']]);

        $exempt = BotProfile::find('bot_1')->guard_exemptions;
        $this->assertSame('Old', $exempt['violence']['by_name']);
        $this->assertSame('Sufi', $exempt['hate']['by_name']);
    }

    public function test_an_editor_cannot_change_exemptions(): void
    {
        $this->bot();

        $this->saveSafety($this->editor(), ['guard_exempt_present' => '1', 'guard_exempt' => ['violence']])
            ->assertRedirect();

        $this->assertNull(BotProfile::find('bot_1')->guard_exemptions);
    }

    public function test_an_editor_cannot_clear_exemptions_either(): void
    {
        $this->bot();
        BotProfile::find('bot_1')->forceFill(['guard_exemptions' => ['violence' => ['by' => 1, 'by_name' => 'S', 'at' => 'x']]])->save();

        $this->saveSafety($this->editor(), ['guard_exempt_present' => '1'])->assertRedirect();

        $this->assertSame(['violence'], array_keys(BotProfile::find('bot_1')->guard_exemptions));
    }

    public function test_an_unknown_category_cannot_be_exempted(): void
    {
        $this->bot();

        $this->saveSafety($this->superAdmin(), ['guard_exempt_present' => '1', 'guard_exempt' => ['nope']])
            ->assertSessionHasErrors('guard_exempt.0');
    }

    public function test_an_overlong_refusal_is_refused(): void
    {
        $bot = $this->bot();

        $this->actingAs($this->editor())
            ->put(route('bots.brain.update', $bot->id),
                $this->brainPayload(['guard_refusal' => str_repeat('x', 501)]))
            ->assertSessionHasErrors('guard_refusal');
    }

    public function test_the_transcript_carries_the_flag(): void
    {
        $user = $this->editor();
        $this->bot();
        ChatConversation::create(['id' => 'conv_1', 'bot_id' => 'bot_1', 'session_id' => 's1', 'origin' => '']);
        ChatMessage::create([
            'id' => 'msg_1', 'conversation_id' => 'conv_1', 'sender' => 'user',
            'content' => 'something harmful', 'guard_flag' => 'Violent',
        ]);

        $this->actingAs($user)
            ->get(route('logs.transcript', 'conv_1'))
            ->assertOk()
            ->assertJsonPath('messages.0.guard_flag', 'Violent');
    }

    public function test_a_bot_adds_its_own_blocked_topics(): void
    {
        $bot = $this->bot();
        $editor = $this->editor();

        $this->actingAs($editor)
            ->get(route('bots.settings', [$bot->id, 'safety']))
            ->assertSee('name="guard_topics"', false);

        $this->actingAs($editor)
            ->put(route('bots.brain.update', $bot->id), $this->brainPayload([
                'guard_custom_enabled' => '1',
                'guard_topics' => "competitor pricing
legal advice",
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame("competitor pricing
legal advice", $bot->fresh()->guard_topics);
    }

    public function test_overlong_topics_are_refused(): void
    {
        $bot = $this->bot();

        $this->actingAs($this->editor())
            ->put(route('bots.brain.update', $bot->id),
                $this->brainPayload(['guard_topics' => str_repeat('x', 2001)]))
            ->assertSessionHasErrors('guard_topics');
    }

    private function safetyTab(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->get(route('bots.settings', ['bot_1', 'safety']))->assertOk();
    }

    public function test_safety_shows_the_two_layers(): void
    {
        $this->bot();

        $this->safetyTab($this->editor())
            ->assertSeeInOrder(['Admin guardrail', 'Bot guardrail', 'Check answers against their sources'])
            ->assertSee('name="guard_custom_enabled"', false)
            ->assertDontSee('name="guard_enabled"', false)
            ->assertSee('name="guard_topics"', false)
            ->assertSee('name="guard_output_rules"', false)
            ->assertSee('name="guard_output_refusal"', false)
            ->assertSee('Input rules')
            ->assertSee('Output rules')
            ->assertSee('answers arrive all at once');
    }

    public function test_an_editor_sees_the_admin_chips_read_only(): void
    {
        $this->bot();

        $this->safetyTab($this->editor())
            ->assertSee('Swearing and vulgar language')
            ->assertSee('Violence and weapons')
            ->assertDontSee('name="guard_exempt[]"', false)
            ->assertDontSee('name="guard_exempt_present"', false);
    }

    public function test_a_category_switched_off_for_the_platform_is_not_shown(): void
    {
        $this->bot();
        \App\Models\AppSetting::put('guard_categories', 'violence');

        $this->safetyTab($this->editor())
            ->assertSee('Violence and weapons')
            ->assertDontSee('Political topics');
    }

    public function test_a_super_admin_can_click_a_chip(): void
    {
        $this->bot();
        BotProfile::find('bot_1')->forceFill(['guard_exemptions' => [
            'violence' => ['by' => 1, 'by_name' => 'Sufi', 'at' => '2026-11-05T01:00:00+00:00'],
        ]])->save();

        $html = $this->safetyTab($this->superAdmin())
            ->assertSee('name="guard_exempt[]"', false)
            ->assertSee('name="guard_exempt_present"', false)
            ->assertSee('exempt · by Sufi')
            ->assertSee(route('admin.settings', 'guard'), false)
            ->getContent();

        $this->assertMatchesRegularExpression('/value="violence"[^>]*checked/', $html);
        $this->assertStringContainsString('is-exempt', $html);
    }

    public function test_the_console_assistant_shows_the_admin_guardrail_as_not_applied(): void
    {
        $this->bot();
        BotProfile::find('bot_1')->forceFill(['is_platform' => true])->save();

        $this->safetyTab($this->superAdmin())
            ->assertSee('not applied')
            ->assertSee('data-admin-guard-skipped', false)
            ->assertDontSee('name="guard_exempt[]"', false)
            ->assertDontSee('name="guard_exempt_present"', false);
    }

    public function test_an_editor_sees_an_exemption_too(): void
    {
        $this->bot();
        BotProfile::find('bot_1')->forceFill(['guard_exemptions' => [
            'violence' => ['by' => 1, 'by_name' => 'Sufi', 'at' => '2026-11-05T01:00:00+00:00'],
        ]])->save();

        $this->safetyTab($this->editor())->assertSee('exempt · by Sufi');
    }

    public function test_the_transcript_carries_a_withheld_answer(): void
    {
        $user = $this->editor();
        $this->bot();
        ChatConversation::create(['id' => 'conv_1', 'bot_id' => 'bot_1', 'session_id' => 's1', 'origin' => '']);
        ChatMessage::create([
            'id' => 'msg_1', 'conversation_id' => 'conv_1', 'sender' => 'assistant',
            'content' => 'Sorry, I cannot share that.', 'guard_flag' => 'bot_rule',
            'withheld_content' => 'Salaries are RM9000.',
        ]);

        $this->actingAs($user)
            ->get(route('logs.transcript', 'conv_1'))
            ->assertOk()
            ->assertJsonPath('messages.0.withheld_content', 'Salaries are RM9000.')
            ->assertJsonPath('messages.0.guard_flag', 'bot_rule');
    }

    public function test_the_conversations_page_names_the_bot_layer_and_shows_a_withheld_answer(): void
    {
        $this->actingAs($this->editor())
            ->get(route('logs.index'))
            ->assertOk()
            ->assertSee("Blocked by this bot's rules", false)
            ->assertSee('Bot rules could not be checked', false)
            ->assertSee('Withheld answer', false);
    }

    public function test_the_transcript_script_never_hides_its_body(): void
    {
        // A `var body` inside the message loop is hoisted over the transcript's
        // own body, and every transcript then fails to draw.
        $script = file_get_contents(resource_path('views/logs/_transcript.blade.php'));
        $loop = substr($script, strpos($script, 'data.messages.forEach'));
        $this->assertStringNotContainsString('var body', $loop);
    }
}
