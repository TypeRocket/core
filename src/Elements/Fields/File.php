<?php
namespace TypeRocket\Elements\Fields;

use TypeRocket\Html\Element;
use TypeRocket\Html\Html;

class File extends Field implements ScriptField
{
    /**
     * Run on construction
     */
    protected function init()
    {
        $this->setType( 'file' );
    }

    /**
     * Get the scripts
     */
    public function enqueueScripts() {
        wp_enqueue_media();
        add_action('typerocket_bottom_assets', [self::class, 'enqueueFileIcons']);
    }

    /** Share the same filtered WordPress extension list with the Media Library picker. */
    public static function enqueueFileIcons(): void
    {
        wp_add_inline_script('typerocket-scripts', 'window.trFileIcons = ' . wp_json_encode(self::fileIcons(), JSON_HEX_TAG) . ';', 'before');
    }

    private static function fileIcons(): array
    {
        $icons = [
            'pdf' => 'pdf', 'webm' => 'media-video', 'svg' => 'format-image',
            'csv' => 'media-spreadsheet', 'tsv' => 'media-spreadsheet',
        ];
        $types = [
            'image' => 'format-image', 'video' => 'media-video', 'audio' => 'media-audio',
            'document' => 'media-document', 'archive' => 'media-archive', 'spreadsheet' => 'media-spreadsheet',
            'text' => 'media-text', 'code' => 'media-code', 'interactive' => 'media-interactive',
        ];
        foreach (wp_get_ext_types() as $type => $extensions) {
            foreach ($extensions as $extension) {
                $icons[$extension] ??= $types[$type] ?? 'media-default';
            }
        }
        return $icons;
    }

    /**
     * Covert File to HTML string
     */
    function getString()
    {
        if(!$this->canDisplay()) { return ''; }

        $name = $this->getNameAttributeString();
        $this->attrClass('file-picker');
        $value = $this->setCast('int')->getValue();
        $value = (int) $value !== 0 ? $value : null;
        $this->removeAttribute( 'name' );
        $this->setAttribute('data-tr-field', $this->getContextId());
        $generator = new Html();

        if ( ! $this->getSetting( 'button' )) {
            $this->setSetting( 'button', __('Insert File') );
        }

        if ( ! $this->getSetting( 'clear' )) {
            $this->setSetting( 'clear', __('Clear') );
        }

        $file = '';
        if ($value && ($url = wp_get_attachment_url($value))) {
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            $extension = strtolower(pathinfo(rawurldecode($path), PATHINFO_EXTENSION));
            $icon = self::fileIcons()[$extension] ?? 'media-default';
            $file = '<a target="_blank" rel="noopener" href="' . esc_url($url) . '">'
                . '<span class="dashicons dashicons-' . $icon . '" aria-hidden="true"></span>'
                . '<span>' . esc_html($url) . '</span></a>';
        }

        $html = $generator->input( 'hidden', $name, $value, $this->getAttributes() )->getString();
        $html .= '<div class="button-group">';
        $html .= Element::fieldControlButton($this->getSetting('button'), $this->getSetting('button_icon', 'media-default'), [
            'class' => 'tr-file-picker-button button button-compact tr-field-button',
            'data-type' => $this->getSetting( 'type', '' ), // https://codex.wordpress.org/Function_Reference/get_allowed_mime_types
        ]);
        $html .= Element::fieldControlButton($this->getSetting('clear'), 'no-alt', [
            'class' => 'tr-file-picker-clear button button-compact tr-field-button',
        ]);
        $html .= '</div>';
        $html .= $generator->div([
            'class' => 'tr-file-picker-placeholder'
        ], $file );

        return $html;
    }

    /**
     * Set Mime Type
     *
     * @param $type
     *
     * @return File
     */
    public function setMimeType($type)
    {
        return $this->setSetting('type', $type);
    }

}
