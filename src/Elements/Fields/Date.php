<?php
namespace TypeRocket\Elements\Fields;

use TypeRocket\Elements\Traits\DefaultSetting;
use TypeRocket\Elements\Traits\RequiredTrait;
use TypeRocket\Html\Html;

/**
 * Class Date
 *
 * Safari Browser does not support HTML5 date
 *
 * @package TypeRocket\Elements\Fields
 */
class Date extends Field implements ScriptField
{
    use DefaultSetting, RequiredTrait;

    public function clearable(bool $enabled = true): static
    {
        return $this->setSetting('clearable', $enabled);
    }

    protected $labelTag = 'label';

    /**
     * Run on construction
     */
    protected function init()
    {
        $this->setType( 'date' );
    }

    /**
     * Get the scripts
     */
    public function enqueueScripts() {
        wp_enqueue_script( 'jquery-ui-datepicker', ['jquery'], false, true );
    }

    /**
     * Covert Date to HTML string
     */
    public function getString()
    {
        if(!$this->canDisplay()) { return ''; }

        $this->setupInputId();
        $this->setAttribute('data-tr-field', $this->getContextId());
        $name  = $this->getNameAttributeString();
        $this->removeAttribute( 'name' );
        $value = $this->setCast('string')->getValue(true);
        $default = $this->getDefault();
        $value = $this->getSetting('clearable') ? ($value ?? $default) : ($value ?: $default);
        $value = esc_attr( $this->sanitize($value, 'raw') );
        $this->attrClass('tr-date-picker');

        $input = (string) Html::input('text', $name, $value, $this->getAttributes());
        if (!$this->getSetting('clearable') || $this->getAttribute('disabled') || $this->getAttribute('readonly')) {
            return $input;
        }

        return '<div class="tr-text-input">' . $input
            . '<button type="button" class="button button-compact tr-field-action tr-date-clear" aria-label="'
            . esc_attr__('Clear date', 'typerocket-domain') . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div>';
    }

    /**
     * Set Format Year-Month-Day
     *
     * @return $this
     */
    public function setFormatYearMonthDay()
    {
        return $this->setFormat('yy-mm-dd');
    }

    /**
     * Set Format
     *
     * The format should correspond to the jQuery datepicker format.
     * @link http://api.jqueryui.com/datepicker/#option-dateFormat
     *
     * @param string $format
     * @return $this
     */
    public function setFormat($format)
    {
        $this->setAttribute('data-format', $format);

        return $this;
    }

}
