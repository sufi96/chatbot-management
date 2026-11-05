<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\BotProfile;
use App\Models\System;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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

        Storage::fake('public');
        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
        AiProvider::create(['id' => 'aip_1', 'system_id' => 'sys_test', 'name' => 'Local',
            'base_url' => 'http://localhost:11434/v1', 'api_key' => '']);
        BotProfile::create(['id' => 'bot_1', 'system_id' => 'sys_test', 'name' => 'Helper',
            'provider_id' => 'aip_1', 'model_name' => 'qwen3:8b']);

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

    private function save(array $overrides = [])
    {
        return $this->actingAs($this->editor)->withSession(['active_system_id' => 'sys_test'])
            ->put(route('bots.update', 'bot_1'), array_merge([
                'name' => 'Helper', 'widget_title' => 'Helper', 'widget_primary_color' => '#000000',
                'widget_position' => 'bottom-right',
            ], $overrides));
    }

    public function test_an_editor_saves_the_welcome_screen(): void
    {
        $this->save([
            'welcome_present' => '1', 'welcome_enabled' => '1', 'welcome_layout' => 'pages',
            'welcome_start_label' => 'Mula Sesi',
            'welcome_blocks_json' => json_encode([
                ['type' => 'text', 'text' => 'Selamat datang'],
                ['type' => 'field', 'label' => 'Nama', 'input' => 'short_text', 'required' => true],
            ]),
        ])->assertSessionHasNoErrors();

        $bot = BotProfile::find('bot_1');
        $this->assertTrue($bot->welcome_enabled);
        $this->assertSame('pages', $bot->welcome_layout);
        $this->assertSame('Mula Sesi', $bot->welcome_start_label);
        $this->assertSame('nama', $bot->welcome_blocks[1]['key']);
        $this->assertSame('Selamat datang', $bot->welcome_blocks[0]['text']);
    }

    public function test_a_storage_image_path_is_saved_as_a_full_address(): void
    {
        $this->save([
            'welcome_present' => '1', 'welcome_layout' => 'single',
            'welcome_blocks_json' => json_encode([['type' => 'image', 'url' => '/storage/bots/welcome/a.png']]),
        ])->assertSessionHasNoErrors();

        $this->assertSame(url('/storage/bots/welcome/a.png'), BotProfile::find('bot_1')->welcome_blocks[0]['url']);
        $this->assertStringStartsWith('http', BotProfile::find('bot_1')->welcome_blocks[0]['url']);
    }

    public function test_an_unticked_switch_turns_the_welcome_screen_off(): void
    {
        BotProfile::find('bot_1')->update(['welcome_enabled' => true]);

        $this->save(['welcome_present' => '1', 'welcome_layout' => 'single', 'welcome_blocks_json' => '[]'])
            ->assertSessionHasNoErrors();

        $this->assertFalse(BotProfile::find('bot_1')->welcome_enabled);
    }

    public function test_a_form_without_the_welcome_card_leaves_it_alone(): void
    {
        BotProfile::find('bot_1')->update(['welcome_enabled' => true, 'welcome_blocks' => [['type' => 'text', 'text' => 'Hi']]]);

        $this->save()->assertSessionHasNoErrors();

        $bot = BotProfile::find('bot_1');
        $this->assertTrue($bot->welcome_enabled);
        $this->assertSame('Hi', $bot->welcome_blocks[0]['text']);
    }

    public function test_bad_json_is_refused(): void
    {
        $this->save(['welcome_present' => '1', 'welcome_blocks_json' => '{'])
            ->assertSessionHasErrors('welcome_blocks_json');
    }

    public function test_an_unknown_layout_is_refused(): void
    {
        $this->save(['welcome_present' => '1', 'welcome_layout' => 'hero', 'welcome_blocks_json' => '[]'])
            ->assertSessionHasErrors('welcome_layout');
    }

    public function test_the_character_image_uploads_and_removes(): void
    {
        $this->save(['character_image' => UploadedFile::fake()->image('fifi.png', 200, 600)])->assertSessionHasNoErrors();
        $this->assertStringContainsString('bots/avatars', BotProfile::find('bot_1')->widget_character_url);

        $this->save(['remove_character_image' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(BotProfile::find('bot_1')->widget_character_url);
    }

    public function test_a_welcome_image_upload_returns_its_url(): void
    {
        $this->actingAs($this->editor)
            ->post(route('bots.welcome-image', 'bot_1'), ['image' => UploadedFile::fake()->image('poster.png', 400, 300)])
            ->assertOk()
            ->assertJsonPath('url', fn ($url) => str_contains($url, 'bots/welcome/'));
    }

    public function test_a_welcome_image_must_be_an_image(): void
    {
        $this->actingAs($this->editor)
            ->postJson(route('bots.welcome-image', 'bot_1'), ['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertStatus(422);
    }

    public function test_a_viewer_cannot_upload_a_welcome_image(): void
    {
        $viewer = User::create(['name' => 'V', 'email' => 'v@example.test', 'password' => 'password', 'global_role' => 'user']);
        $viewer->systems()->attach('sys_test', ['role' => 'viewer']);

        $this->actingAs($viewer)
            ->post(route('bots.welcome-image', 'bot_1'), ['image' => UploadedFile::fake()->image('poster.png')])
            ->assertForbidden();
    }

    public function test_the_appearance_tab_has_the_welcome_card(): void
    {
        BotProfile::find('bot_1')->update(['welcome_blocks' => [['type' => 'text', 'text' => 'Selamat datang ke kaunter']]]);

        $this->actingAs($this->editor)->withSession(['active_system_id' => 'sys_test'])
            ->get(route('bots.edit', 'bot_1'))
            ->assertOk()
            ->assertSee('Welcome screen')
            ->assertSee('name="welcome_blocks_json"', false)
            ->assertSee('name="welcome_present"', false)
            ->assertSee('name="welcome_enabled"', false)
            ->assertSee('aria-label="Layout"', false)
            ->assertSee('name="welcome_start_label"', false)
            ->assertSee('name="character_image"', false)
            ->assertSee('Selamat datang ke kaunter', false)
            ->assertSee(route('bots.welcome-image', 'bot_1'), false);
    }

    public function test_the_preview_opens_on_main_before_online_offline_and_embed(): void
    {
        $html = $this->actingAs($this->editor)->withSession(['active_system_id' => 'sys_test'])
            ->get(route('bots.edit', 'bot_1'))
            ->assertOk()
            ->assertSeeInOrder(['>Main</button>', '>Online</button>', '>Offline</button>', '>Embed</button>'], false)
            ->getContent();

        $this->assertMatchesRegularExpression('/class="nav-link active" id="previewMainTab"/', $html);
        $this->assertStringContainsString('class="tab-pane fade show active is-main" id="pane-preview"', $html);
        $this->assertSame(2, substr_count($html, 'pv-convo-only"'));
    }

    public function test_a_new_bot_form_has_no_welcome_card(): void
    {
        $this->actingAs($this->editor)->withSession(['active_system_id' => 'sys_test'])
            ->get(route('bots.create'))
            ->assertOk()
            ->assertDontSee('name="welcome_present"', false);
    }

    public function test_the_transcript_carries_the_visitors_details(): void
    {
        BotProfile::find('bot_1')->update(['welcome_blocks' => [
            ['type' => 'field', 'key' => 'name', 'label' => 'Nama', 'input' => 'short_text'],
            ['type' => 'notice', 'text' => 'Rakaman perbualan ini disimpan untuk tujuan kualiti dan latihan kakitangan kami di kaunter.', 'must_agree' => true],
        ]]);
        \App\Models\ChatConversation::create(['id' => 'conv_1', 'bot_id' => 'bot_1', 'session_id' => 's1', 'origin' => ''])
            ->forceFill(['visitor_details' => ['values' => ['name' => 'Aisyah', 'gone' => 'x'], 'agreed' => ['1' => '2026-11-05T01:00:00Z']]])
            ->save();

        $this->actingAs($this->editor)->get(route('logs.transcript', 'conv_1'))
            ->assertOk()
            ->assertJsonPath('visitor_details', [['label' => 'Nama', 'value' => 'Aisyah'], ['label' => 'gone', 'value' => 'x']])
            ->assertJsonPath('agreed.0.at', '2026-11-05T01:00:00Z')
            ->assertJsonPath('agreed.0.text', fn ($text) => mb_strlen($text) <= 80 && str_starts_with($text, 'Rakaman'));
    }

    public function test_a_conversation_without_details_has_empty_lists(): void
    {
        \App\Models\ChatConversation::create(['id' => 'conv_2', 'bot_id' => 'bot_1', 'session_id' => 's2', 'origin' => '']);

        $this->actingAs($this->editor)->get(route('logs.transcript', 'conv_2'))
            ->assertOk()
            ->assertJsonPath('visitor_details', [])
            ->assertJsonPath('agreed', []);
    }

    public function test_the_conversations_page_draws_the_panel(): void
    {
        $this->actingAs($this->editor)->withSession(['active_system_id' => 'sys_test'])
            ->get(route('logs.index'))
            ->assertOk()
            ->assertSee('Visitor details', false);
    }
}
