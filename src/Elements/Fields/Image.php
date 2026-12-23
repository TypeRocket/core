<?php
namespace TypeRocket\Elements\Fields;

use TypeRocket\Elements\ColorModes;
use TypeRocket\Elements\Traits\ImageFeaturesTrait;
use TypeRocket\Html\Element;
use TypeRocket\Html\Html;
use TypeRocket\Utility\Data;
use TypeRocket\Utility\Str;

class Image extends Field implements ScriptField
{
    use ImageFeaturesTrait;

    /**
     * Run on construction
     */
    protected function init()
    {
        $this->setType( 'image' );
    }

    /**
     * Define debug function
     *
     * @return string
     */
    public function getDebugHelperFunctionModifier()
    {
        return ":img:full:";
    }

    /**
     * Get the scripts
     */
    public function enqueueScripts() {
        wp_enqueue_media();
    }

    /** Keep the original ID for light mode and name the additional attachment separately. */
    public function colorModes(bool $enabled = true, ?string $darkName = null): static
    {
        return $this->setSetting('color_modes', $enabled)->setSetting('dark_name', $darkName);
    }

    public function getString()
    {
        if (!$this->canDisplay()) { return ''; }

        if ( ! $this->getSetting( 'button' )) {
            $this->setSetting( 'button', __('Insert Image', 'typerocket-domain') );
        }

        if ( ! $this->getSetting( 'clear' )) {
            $this->setSetting( 'clear', __('Clear', 'typerocket-domain') );
        }

        $controls = '<div class="button-group">';
        $controls .= Element::fieldControlButton($this->getSetting('button'), 'format-image', [
            'class' => 'tr-image-picker-button button button-compact tr-field-button',
            'data-size' => $this->getSetting('size', 'thumbnail'),
        ]);
        $controls .= Element::fieldControlButton($this->getSetting('clear'), 'no-alt', [
            'class' => 'tr-image-picker-clear button button-compact tr-field-button',
        ]);
        $controls .= '</div>';

        $value = $this->getValue();
        $this->attrClass('image-picker');
        $this->removeAttribute('name');
        [$input, $preview] = $this->imageParts($value);
        if (!$this->getSetting('color_modes')) {
            return $input . $controls . $preview;
        }

        $dark = clone $this;
        $dark->setName($this->getSetting('dark_name') ?: $this->getName() . '_dark');
        $dark->setBackgroundDark();
        $dark->removeAttribute('id');
        // Missing dark metadata inherits a pre-existing image. Zero means explicitly cleared.
        $darkValue = $dark->getValue();
        [$darkInput, $darkPreview] = $dark->imageParts($darkValue ?? $value, true);

        $switch = Element::fieldViewButtons(__('Image color mode', 'typerocket-domain'),
            array_flip(ColorModes::labels()), 'light', ColorModes::graphic(...));
        $sync = Element::fieldControlButton(__('Sync all', 'typerocket-domain'), 'update', [
            'class' => 'tr-image-sync button button-compact tr-field-button',
            'title' => __('Use the current image for both modes', 'typerocket-domain'),
        ]);
        return '<div class="tr-image-modes"><div class="tr-image-toolbar">' . $controls
            . '<div class="tr-image-mode-controls">' . $switch . $sync . '</div></div>'
            . '<span class="tr-image-status tr-sr-only" role="status"></span>'
            . '<div class="tr-image-variant" data-mode="light">' . $input . $preview . '</div>'
            . '<div class="tr-image-variant" data-mode="dark" hidden>' . $darkInput . $darkPreview . '</div></div>';
    }

    private function imageParts($value, bool $dark = false): array
    {
        $name = $this->getNameAttributeString();
        $this->setAttribute('data-tr-field', $this->getContextId());
        if (is_array($value) && is_numeric($value['id'] ?? null)) {
            $value = $value['id'];
        }

        $value = Data::cast($value, 'int');
        $image = $edit = '';
        if ($value) {
            $image = wp_get_attachment_image( (int) $value, $this->getSetting('size', 'thumbnail') );
            $editLabel = __('Edit', 'typerocket-domain');
            $edit = Html::a( '', admin_url("post.php?post={$value}&action=edit"), [
                'class' => 'dashicons dashicons-edit tr-image-edit',
                'target' => '_blank',
                'title' => $editLabel,
                'aria-label' => $editLabel,
                'tabindex' => '0',
            ]);
        }

        if (empty( $image )) {
            $value = $dark ? 0 : '';
            $edit = '';
        }

        $classes = Str::classNames('tr-image-picker-placeholder tr-image-single', [
            'tr-dark-image-background' => $this->getSetting('background', 'light') == 'dark'
        ]);

        return [
            (string) Html::input('hidden', $name, $value, $this->getAttributes()),
            (string) Html::div(['class' => $classes], $image . $edit),
        ];
    }
}
