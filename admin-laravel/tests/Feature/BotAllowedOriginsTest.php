<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\BotProfile;
use App\Models\System;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sites allowed to load a bot belong to its workspace. A system admin
 * changes them from the bot's Embed tab; an editor only sees them.
 */
class BotAllowedOriginsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
        AiProvider::create([
            'id' => 'aip_1', 'system_id' => 'sys_test', 'name' => 'Laptop Ollama',
            'base_url' => 'http://localhost:11434/v1', 'api_key' => '',
        ]);
        BotProfile::create([
            'id' => 'bot_1', 'system_id' => 'sys_test', 'name' => 'Support',
            'provider_id' => 'aip_1', 'model_name' => 'llama3.2',
        ]);
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role), 'email' => "{$role}@example.test",
            'password' => 'password', 'global_role' => 'user',
        ]);
        $user->systems()->attach('sys_test', ['role' => $role]);

        return $user;
    }

    private function save(User $user, array $extra)
    {
        return $this->actingAs($user)
            ->withSession(['active_system_id' => 'sys_test'])
            ->put(route('bots.update', 'bot_1'), [
                'name' => 'Support', 'provider_id' => 'aip_1', 'model_name' => 'llama3.2',
                'temperature' => 0.7, 'max_tokens' => 1024,
                'widget_title' => 'Support', 'widget_primary_color' => '#000000',
                'widget_position' => 'bottom-right',
            ] + $extra);
    }

    public function test_a_system_admin_sees_the_field_and_an_editor_does_not(): void
    {
        $this->actingAs($this->user('system_admin'))
            ->withSession(['active_system_id' => 'sys_test'])
            ->get(route('bots.edit', 'bot_1'))
            ->assertOk()
            ->assertSee('name="allowed_origins"', false);

        $this->actingAs($this->user('editor'))
            ->withSession(['active_system_id' => 'sys_test'])
            ->get(route('bots.edit', 'bot_1'))
            ->assertOk()
            ->assertSee('Sites allowed to load it')
            ->assertDontSee('name="allowed_origins"', false);
    }

    public function test_a_system_admin_changes_the_workspace_sites(): void
    {
        $this->save($this->user('system_admin'), ['allowed_origins' => ' https://shop.example.com '])
            ->assertSessionHasNoErrors();

        $this->assertSame('https://shop.example.com', System::find('sys_test')->allowed_origins);
    }

    public function test_an_empty_list_means_any_site(): void
    {
        System::find('sys_test')->update(['allowed_origins' => 'https://a.test']);

        $this->save($this->user('system_admin'), ['allowed_origins' => ''])
            ->assertSessionHasNoErrors();

        $this->assertSame('*', System::find('sys_test')->allowed_origins);
    }

    public function test_an_editor_cannot_change_them(): void
    {
        $this->save($this->user('editor'), ['allowed_origins' => 'https://evil.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('*', System::find('sys_test')->allowed_origins);
    }
}
