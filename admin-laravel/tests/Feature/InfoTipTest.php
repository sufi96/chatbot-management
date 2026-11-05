<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class InfoTipTest extends TestCase
{
    public function test_it_renders_a_focusable_popover_button(): void
    {
        $html = Blade::render('<x-info-tip text="Costs a model call per message." />');
        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringContainsString('tabindex="0"', $html);
        $this->assertStringContainsString('data-bs-toggle="popover"', $html);
        $this->assertStringContainsString('data-bs-trigger="hover focus"', $html);
        $this->assertStringContainsString('data-bs-content="Costs a model call per message."', $html);
        $this->assertStringContainsString('aria-label="More about this"', $html);
        $this->assertStringContainsString('bi-info-circle', $html);
    }

    public function test_markup_in_the_text_is_escaped(): void
    {
        $html = Blade::render('<x-info-tip :text="$t" />', ['t' => "<b>x</b> & 'y'"]);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt; &amp;', $html);
    }

    public function test_a_label_can_be_named(): void
    {
        $html = Blade::render('<x-info-tip text="t" label="About answer sources" />');
        $this->assertStringContainsString('aria-label="About answer sources"', $html);
    }
}
