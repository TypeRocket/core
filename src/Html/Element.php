<?php
namespace TypeRocket\Html;

use TypeRocket\Elements\Dashicons;

class Element
{
    /**
     * Create new headline
     *
     * @param string $title
     * @param string $icon
     * @param array $attributes
     * @param string $tag
     *
     * @return Tag
     */
    public static function title($title, $icon = null, array $attributes = [], $tag = 'h3')
    {
        if($icon) {
            $icon = Dashicons::getIconHtml($icon);
        }

        $tag = new Tag($tag, array_merge(['class' => 'tr-headline'], $attributes));
        $tag->nest([
            $icon ? "<span class='icon'>{$icon}</span>" : null,
            "<span class='text'>" . esc_html($title) . '</span>'
        ]);

        return $tag;
    }

    /**
     * Accessible Close Button
     *
     * @param array $attributes
     * @param string $text close button symbol
     *
     * @return Tag
     */
    public static function controlButton(array $attributes = [], $text = '×') {
        $static = ['type' => 'button'];
        $tag = new Tag( 'button', array_merge(['aria-label' => __('Close', 'typerocket-domain')], $attributes, $static) );

        $tag->nest("<span aria-hidden=\"true\">{$text}</span>");

        return $tag;
    }

    /**
     * Create a field action with a visible label and a decorative Dashicon.
     *
     * @param string $label Visible button text.
     * @param string $icon Dashicon name.
     * @param array $attributes Button attributes.
     * @return Tag
     */
    public static function fieldControlButton(string $label, string $icon, array $attributes = []): Tag
    {
        $attributes = array_merge(['value' => $label], $attributes, ['type' => 'button']);

        return new Tag('button', $attributes, [
            Html::span(['class' => 'tr-field-button-icon ' . Dashicons::getIconClasses($icon), 'aria-hidden' => 'true']),
            Html::span(['class' => 'tr-field-button-label'], esc_html($label)),
        ]);
    }

    /** Local view controls have accessible radio behavior without submitting the active view. */
    public static function fieldViewButtons(string $groupLabel, array $options, string $selected, callable $graphic, bool $showLabels = false): string
    {
        $html = '<div class="tr-button-group" role="radiogroup" aria-label="' . esc_attr($groupLabel) . '">';
        foreach ($options as $label => $value) {
            $icon = $graphic($value);
            $active = $value === $selected;
            $html .= '<span class="tr-button-option" title="' . esc_attr($label) . '">'
                . '<button type="button" role="radio" class="button button-compact" value="' . esc_attr($value)
                . '" aria-label="' . esc_attr($label) . '" aria-checked="' . ($active ? 'true' : 'false')
                . '" tabindex="' . ($active ? '0' : '-1') . '">'
                . $icon . (!$icon || $showLabels ? esc_html($label) : '') . '</button></span>';
        }
        return $html . '</div>';
    }
}
