<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\System;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The admin guardrail on every bot, a bot's own rules beside it.
 */
class TwoLayerGuardrailSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_05_000004_two_layer_guardrail.php';

    protected function setUp(): void
    {
        parent::setUp();

        System::create(['id' => 'sys_test', 'name' => 'W', 'allowed_origins' => '*']);
    }

    public function test_the_columns_exist(): void
    {
        foreach (['guard_exemptions', 'guard_custom_enabled', 'guard_output_rules', 'guard_output_refusal'] as $column) {
            $this->assertTrue(Schema::hasColumn('bot_profiles', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('chat_messages', 'withheld_content'));
    }

    public function test_a_bot_with_topics_keeps_blocking_them(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();

        DB::table('bot_profiles')->insert(['id' => 'b1', 'system_id' => 'sys_test', 'name' => 'A', 'guard_topics' => 'pricing']);
        DB::table('bot_profiles')->insert(['id' => 'b2', 'system_id' => 'sys_test', 'name' => 'B', 'guard_topics' => null]);
        DB::table('bot_profiles')->insert(['id' => 'b3', 'system_id' => 'sys_test', 'name' => 'C', 'guard_topics' => "  \n "]);
        DB::table('app_settings')->insert(['key' => 'guard_categories', 'value' => 'violence,hate']);

        $migration->up();
        Cache::flush();

        $this->assertTrue((bool) DB::table('bot_profiles')->where('id', 'b1')->value('guard_custom_enabled'));
        $this->assertFalse((bool) DB::table('bot_profiles')->where('id', 'b2')->value('guard_custom_enabled'));
        $this->assertFalse((bool) DB::table('bot_profiles')->where('id', 'b3')->value('guard_custom_enabled'));
        $this->assertSame('violence,hate,profanity', AppSetting::get('guard_categories'));
    }

    public function test_an_install_that_switched_every_category_off_gets_profanity_alone(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        DB::table('app_settings')->insert(['key' => 'guard_categories', 'value' => '']);
        $migration->up();
        Cache::flush();

        $this->assertSame('profanity', AppSetting::get('guard_categories'));
    }

    public function test_profanity_is_on_by_default(): void
    {
        $this->assertContains('profanity', explode(',', AppSetting::get('guard_categories')));
    }
}
