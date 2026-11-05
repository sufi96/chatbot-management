<?php

namespace App\Support;

/**
 * The welcome screen's blocks as they may be saved, whatever was sent.
 *
 * The editor builds them in the browser, so anything here may have been
 * crafted: unknown types are dropped, every string is stripped of tags and
 * capped, an image must be a web or storage address, and a field's key is
 * worked out here from its label rather than trusted. The widget reads the
 * result as is (widget/welcome.js), and the engine reads field keys and
 * labels from it (api-engine/visitor.py).
 */
class WelcomeBlocks
{
    public const MAX_BLOCKS = 20;

    public const MAX_FIELDS = 10;

    public const TEXT_CHARS = 2000;

    public const LABEL_CHARS = 120;

    public const KEY_CHARS = 40;

    public const MAX_OPTIONS = 20;

    public const INPUTS = ['short_text', 'long_text', 'number', 'email', 'phone', 'date', 'choice'];

    public const DEFAULT_AGREE_LABEL = 'I have read and agree';

    /**
     * The blocks to save, in order. $origin is the portal's own address: an
     * image given as a /storage/ path is saved against it, since the widget
     * runs on other sites and draws only full web addresses.
     */
    public static function clean(array $blocks, string $origin = ''): array
    {
        $out = [];
        $keys = [];
        $fields = 0;

        foreach ($blocks as $block) {
            if (count($out) >= self::MAX_BLOCKS) {
                break;
            }
            if (!is_array($block)) {
                continue;
            }

            $type = $block['type'] ?? null;
            $clean = match ($type) {
                'image' => self::image($block, $origin),
                'text' => ['type' => 'text', 'text' => self::text($block['text'] ?? '', self::TEXT_CHARS)],
                'notice' => self::notice($block),
                'page_break' => ['type' => 'page_break'],
                'field' => $fields < self::MAX_FIELDS ? self::field($block, $keys) : null,
                default => null,
            };

            if ($clean === null) {
                continue;
            }
            if ($type === 'field') {
                $fields++;
                $keys[] = $clean['key'];
            }
            $out[] = $clean;
        }

        return $out;
    }

    /** A key from a label: lower case, [a-z0-9_], unique among those taken. */
    public static function key(string $label, array $taken): string
    {
        $base = trim(preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($label)), '_');
        $base = substr($base, 0, self::KEY_CHARS) ?: 'field';
        $base = rtrim($base, '_') ?: 'field';

        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $suffix = '_' . $n;
            $key = substr($base, 0, self::KEY_CHARS - strlen($suffix)) . $suffix;
        }

        return $key;
    }

    private static function text($value, int $max): string
    {
        return mb_substr(trim(strip_tags((string) (is_scalar($value) ? $value : ''))), 0, $max);
    }

    private static function image(array $block, string $origin = ''): ?array
    {
        $url = trim((string) (is_scalar($block['url'] ?? null) ? $block['url'] : ''));
        if (!preg_match('#^(https?://|/storage/)#i', $url) || strlen($url) > 500) {
            return null;
        }
        if ($origin !== '' && str_starts_with(strtolower($url), '/storage/')) {
            $url = rtrim($origin, '/') . $url;
        }

        return ['type' => 'image', 'url' => $url, 'alt' => self::text($block['alt'] ?? '', 200)];
    }

    private static function notice(array $block): array
    {
        return [
            'type' => 'notice',
            'text' => self::text($block['text'] ?? '', self::TEXT_CHARS),
            'must_agree' => filter_var($block['must_agree'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'agree_label' => self::text($block['agree_label'] ?? '', self::LABEL_CHARS) ?: self::DEFAULT_AGREE_LABEL,
        ];
    }

    private static function field(array $block, array $taken): ?array
    {
        $label = self::text($block['label'] ?? '', self::LABEL_CHARS);
        if ($label === '') {
            return null;
        }

        $input = in_array($block['input'] ?? null, self::INPUTS, true) ? $block['input'] : 'short_text';
        $field = [
            'type' => 'field',
            'key' => self::key($label, $taken),
            'label' => $label,
            'input' => $input,
            'required' => filter_var($block['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'placeholder' => self::text($block['placeholder'] ?? '', self::LABEL_CHARS),
        ];

        if ($input === 'choice') {
            $options = [];
            foreach ((array) ($block['options'] ?? []) as $option) {
                $option = self::text($option, self::LABEL_CHARS);
                if ($option !== '' && !in_array($option, $options, true) && count($options) < self::MAX_OPTIONS) {
                    $options[] = $option;
                }
            }
            if (!$options) {
                return null;
            }
            $field['options'] = $options;
        }

        return $field;
    }
}
