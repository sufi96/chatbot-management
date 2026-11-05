<?php

namespace Tests\Concerns;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * The help budget on a bot's settings tabs: an explanation sits behind an
 * info tip, and what stays on screen is one short line per card. A warning
 * that costs money or cannot be undone, or a line of state, is marked
 * help-keep and may stand beside it; errors never count.
 */
trait AssertsCalmHelp
{
    protected int $helpLineChars = 120;

    protected function assertCalmHelp(string $html): void
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($dom);

        $has = fn (string $token) => "contains(concat(' ', normalize-space(@class), ' '), ' {$token} ')";
        $help = "//*[(self::p or self::div or self::small) and ({$has('form-text')} or ({$has('text-muted')} and {$has('small')}) "
            . "or ((self::p or self::div) and {$has('small')}))]";

        $perCard = [];
        $problems = [];
        foreach ($xpath->query($help) as $node) {
            /** @var DOMElement $node */
            // Only the outermost help node: a small inside a form-text is one line.
            if ($xpath->query("ancestor::*[{$has('form-text')} or ({$has('text-muted')} and {$has('small')})]", $node)->length) {
                continue;
            }
            // A dialog is already one click away; its help is not on the tab.
            if ($xpath->query("ancestor::*[{$has('modal')}]", $node)->length) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if ($text === '') {
                continue;
            }
            $card = $this->cardOf($node, $xpath, $has);
            if (mb_strlen($text) > $this->helpLineChars) {
                $problems[] = "Too long in \"{$card}\" (" . mb_strlen($text) . "): {$text}";
            }

            $exempt = $xpath->query("ancestor-or-self::*[{$has('invalid-feedback')} or {$has('alert')} or {$has('help-keep')}]", $node)->length > 0;
            if (!$exempt) {
                $perCard[$card][] = $text;
            }
        }

        foreach ($perCard as $card => $lines) {
            if (count($lines) > 1) {
                $problems[] = "Card \"{$card}\" shows " . count($lines) . " lines of help:\n  - " . implode("\n  - ", $lines);
            }
        }

        // A tip written with an entity is escaped again and shows "&quot;" as text.
        foreach (['&amp;quot;', '&amp;amp;', '&amp;#039;'] as $twice) {
            if (str_contains($html, $twice)) {
                $problems[] = "Escaped twice somewhere on the page: {$twice}";
            }
        }

        $this->assertSame([], $problems, "The help budget is broken:\n" . implode("\n", $problems));
    }

    private function cardOf(DOMElement $node, DOMXPath $xpath, callable $has): string
    {
        // A tab pane inside a card is a card of its own: only one shows at a time.
        $card = $xpath->query("ancestor::*[{$has('card')} or {$has('tab-pane')}][1]", $node)->item(0);
        if (!$card) {
            return '(outside a card)';
        }
        $header = $xpath->query(".//*[{$has('card-header')} or self::h5 or self::h6][1]", $card)->item(0);
        $name = $header ? trim(preg_replace('/\s+/u', ' ', $header->textContent)) : '';

        return ($name !== '' ? mb_substr($name, 0, 60) : 'card') . ' @' . $card->getNodePath();
    }
}
