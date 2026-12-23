<?php
namespace TypeRocket\Elements;

/** Shared artwork for image previews and the Pro color mode preset. */
class ColorModes
{
    public static function labels(): array
    {
        return [
            'light' => __('Light mode', 'typerocket-domain'),
            'dark' => __('Dark mode', 'typerocket-domain'),
        ];
    }

    public static function graphic(string $mode): string
    {
        static $icons = [];
        $icon = ['light' => 'sun', 'dark' => 'moon'][$mode] ?? null;
        if (!$icon) {
            return '';
        }

        return $icons[$icon] ??= '<span class="tr-button-graphic" aria-hidden="true">'
            . file_get_contents(__DIR__ . '/Icons/' . $icon . '.svg') . '</span>';
    }
}
