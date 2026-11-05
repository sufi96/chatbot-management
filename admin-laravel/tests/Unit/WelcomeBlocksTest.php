<?php

namespace Tests\Unit;

use App\Support\WelcomeBlocks;
use PHPUnit\Framework\TestCase;

/**
 * What a welcome screen may hold, whatever the editor or a crafted save sent.
 */
class WelcomeBlocksTest extends TestCase
{
    public function test_keys_come_from_labels_and_stay_unique(): void
    {
        $this->assertSame('full_name', WelcomeBlocks::key('Full name!', []));
        $this->assertSame('full_name_2', WelcomeBlocks::key('Full name', ['full_name']));
        $this->assertSame('full_name_3', WelcomeBlocks::key('Full name', ['full_name', 'full_name_2']));
        $this->assertSame('no_ic', WelcomeBlocks::key('No. IC', []));
        $this->assertSame('field', WelcomeBlocks::key('!!!', []));
        $this->assertSame(40, strlen(WelcomeBlocks::key(str_repeat('a', 80), [])));
    }

    public function test_two_fields_with_one_label_get_two_keys(): void
    {
        $clean = WelcomeBlocks::clean([
            ['type' => 'field', 'label' => 'Nama'],
            ['type' => 'field', 'label' => 'Nama'],
        ]);
        $this->assertSame(['nama', 'nama_2'], array_column($clean, 'key'));
    }

    public function test_unknown_types_and_unsafe_images_are_dropped(): void
    {
        $clean = WelcomeBlocks::clean([
            ['type' => 'video', 'url' => 'https://x/v.mp4'],
            ['type' => 'image', 'url' => 'javascript:alert(1)'],
            ['type' => 'image', 'url' => 'data:image/png;base64,AAAA'],
            ['type' => 'image', 'url' => 'https://example.test/poster.png', 'alt' => 'Poster'],
            ['type' => 'image', 'url' => '/storage/bots/welcome/a.png'],
            'not a block',
        ]);
        $this->assertSame([
            ['type' => 'image', 'url' => 'https://example.test/poster.png', 'alt' => 'Poster'],
            ['type' => 'image', 'url' => '/storage/bots/welcome/a.png', 'alt' => ''],
        ], $clean);
    }

    public function test_a_storage_path_is_saved_against_the_portal(): void
    {
        $clean = WelcomeBlocks::clean([
            ['type' => 'image', 'url' => '/storage/bots/welcome/a.png'],
            ['type' => 'image', 'url' => 'https://cdn.test/b.png'],
        ], 'https://portal.test/');
        $this->assertSame(['https://portal.test/storage/bots/welcome/a.png', 'https://cdn.test/b.png'],
            array_column($clean, 'url'));
    }

    public function test_limits_hold(): void
    {
        $many = array_fill(0, 25, ['type' => 'text', 'text' => 'Hi']);
        $this->assertCount(20, WelcomeBlocks::clean($many));

        $fields = [];
        foreach (range(1, 12) as $n) {
            $fields[] = ['type' => 'field', 'label' => "Field {$n}"];
        }
        $this->assertCount(10, WelcomeBlocks::clean($fields));

        $long = WelcomeBlocks::clean([['type' => 'text', 'text' => str_repeat('x', 2500)]]);
        $this->assertSame(2000, mb_strlen($long[0]['text']));
    }

    public function test_tags_are_stripped(): void
    {
        $clean = WelcomeBlocks::clean([['type' => 'text', 'text' => '<script>x</script>Hi <b>there</b>']]);
        $this->assertSame('xHi there', $clean[0]['text']);
    }

    public function test_a_choice_needs_options(): void
    {
        $this->assertSame([], WelcomeBlocks::clean([['type' => 'field', 'label' => 'Pick', 'input' => 'choice', 'options' => []]]));

        $clean = WelcomeBlocks::clean([['type' => 'field', 'label' => 'Pick', 'input' => 'choice', 'options' => ['A', 'A', ' B ', '']]]);
        $this->assertSame(['A', 'B'], $clean[0]['options']);
    }

    public function test_a_field_without_a_label_is_dropped(): void
    {
        $this->assertSame([], WelcomeBlocks::clean([['type' => 'field', 'label' => '  ']]));
    }

    public function test_a_field_is_written_out_in_full(): void
    {
        $clean = WelcomeBlocks::clean([['type' => 'field', 'label' => 'Emel', 'input' => 'email', 'required' => '1',
            'placeholder' => 'you@example.com', 'key' => 'ignored']]);
        $this->assertSame([[
            'type' => 'field', 'key' => 'emel', 'label' => 'Emel', 'input' => 'email',
            'required' => true, 'placeholder' => 'you@example.com',
        ]], $clean);
    }

    public function test_an_unknown_input_becomes_short_text(): void
    {
        $clean = WelcomeBlocks::clean([['type' => 'field', 'label' => 'X', 'input' => 'file']]);
        $this->assertSame('short_text', $clean[0]['input']);
    }

    public function test_a_notice_has_a_default_agree_label(): void
    {
        $clean = WelcomeBlocks::clean([['type' => 'notice', 'text' => 'Recorded.', 'must_agree' => true]]);
        $this->assertSame([['type' => 'notice', 'text' => 'Recorded.', 'must_agree' => true,
            'agree_label' => 'I have read and agree']], $clean);
    }

    public function test_a_page_break_carries_nothing(): void
    {
        $this->assertSame([['type' => 'page_break']], WelcomeBlocks::clean([['type' => 'page_break', 'text' => 'x']]));
    }
}
