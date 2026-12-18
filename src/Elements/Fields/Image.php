<?php
namespace TypeRocket\Elements\Fields;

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

    /**
     * Covert Image to HTML string
     */
    public function getString()
    {
        if(!$this->canDisplay()) { return ''; }

        $name = $this->getNameAttributeString();
        $this->attrClass( 'image-picker' );
        $value = $this->getValue();
        $this->setAttribute('data-tr-field', $this->getContextId());

        if(is_array($value) && is_numeric($value['id'] ?? null)) {
            $value = $value['id'];
        }

        $value = Data::cast($value, 'int');
        $image = $edit = '';

        $this->removeAttribute( 'name' );

        if ( ! $this->getSetting( 'button' )) {
            $this->setSetting( 'button', __('Insert Image', 'typerocket-domain') );
        }

        if ( ! $this->getSetting( 'clear' )) {
            $this->setSetting( 'clear', __('Clear', 'typerocket-domain') );
        }

        if ($value != "") {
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
            $value = $edit = '';
        }

        $classes = Str::classNames('tr-image-picker-placeholder', [
            'tr-dark-image-background' => $this->getSetting('background', 'light') == 'dark'
        ]);

        $html = (string) Html::input( 'hidden', $name, $value, $this->getAttributes() );
        $html .= '<div class="button-group">';
        $html .= Element::fieldControlButton($this->getSetting('button'), 'format-image', [
            'class' => 'tr-image-picker-button button button-compact tr-field-button',
            'data-size' => $this->getSetting('size', 'thumbnail'),
        ]);
        $html .= Element::fieldControlButton($this->getSetting('clear'), 'no-alt', [
            'class' => 'tr-image-picker-clear button button-compact tr-field-button',
        ]);
        $html .= '</div>';
        $html .= Html::div([
            'class' => $classes
        ], $image . $edit);

        return $html;
    }

}
