<?php

namespace Tests\Feature;

use App\Models\BotProfile;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\System;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExplainabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $root;

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_1', 'name' => 'Shop', 'allowed_origins' => '*']);
        BotProfile::create(['id' => 'bot_1', 'system_id' => 'sys_1', 'name' => 'Desk']);
        ChatConversation::create(['id' => 'conv_1', 'bot_id' => 'bot_1', 'session_id' => 's1']);
        ChatMessage::create(['id' => 'q1', 'conversation_id' => 'conv_1', 'sender' => 'user', 'content' => 'Warranty?']);
        ChatMessage::create(['id' => 'a1', 'conversation_id' => 'conv_1', 'sender' => 'assistant',
            'content' => 'Two years [1].', 'source_kind' => 'documents', 'grounded' => false,
            'citations' => json_encode([['n' => 1, 'title' => 'Handbook']]), 'confidence' => 'low',
            'evidence' => ['query' => 'warranty', 'confidence' => ['level' => 'low', 'reasons' => ['a claim its sources do not back']],
                'passages' => [['n' => 1, 'title' => 'Handbook', 'score' => 0.8, 'score_kind' => 'rerank', 'text' => 'Two years.']]]]);

        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'global_role' => 'user']);
        $this->admin->systems()->attach('sys_1', ['role' => 'system_admin']);
        $this->root = User::create(['name' => 'Root', 'email' => 'root@example.test', 'password' => 'password', 'global_role' => 'super_admin']);
    }

    public function test_the_page_and_its_link_are_for_super_admins_only(): void
    {
        $this->actingAs($this->admin)->get(route('admin.explainability'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee(route('admin.explainability'));

        $this->actingAs($this->root)->get(route('dashboard'))->assertSee(route('admin.explainability'));
    }

    public function test_the_page_counts_confidence_and_lists_the_doubtful_answers(): void
    {
        $response = $this->actingAs($this->root)->get(route('admin.explainability'))->assertOk()
            ->assertSee('a claim its sources do not back');

        $this->assertSame(1, $response->viewData('totals')['low']);
        $this->assertSame(1, $response->viewData('totals')['unsupported']);
        $this->assertSame(1, $response->viewData('rows')->first()['cited']);
    }

    public function test_the_transcript_carries_the_evidence_and_who_may_measure(): void
    {
        $data = $this->actingAs($this->admin)->getJson(route('logs.transcript', 'conv_1'))->assertOk()->json();
        $answer = collect($data['messages'])->firstWhere('id', 'a1');

        $this->assertFalse($data['can_measure']);
        $this->assertSame('Two years.', $answer['evidence']['passages'][0]['text']);
        $this->assertTrue($this->actingAs($this->root)->getJson(route('logs.transcript', 'conv_1'))->json('can_measure'));
    }

    public function test_measuring_influence_asks_the_engine_and_is_for_super_admins(): void
    {
        Http::fake(['*/api/v1/explain/messages/a1/influence' => Http::response(['reliance' => 0.4, 'passages' => [['n' => 1, 'share' => 1.0]]])]);

        $this->actingAs($this->admin)->postJson(route('logs.influence', 'a1'))->assertForbidden();
        $this->actingAs($this->root)->postJson(route('logs.influence', 'a1'))
            ->assertOk()->assertJsonPath('attribution.passages.0.share', 1);
        $this->actingAs($this->root)->postJson(route('logs.influence', 'q1'))->assertNotFound();
    }
}
