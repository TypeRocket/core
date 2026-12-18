<?php
namespace TypeRocket\Utility\Validators;

use TypeRocket\Utility\Money;

class MoneyValidator extends ValidatorRule
{
    public const KEY = 'money';

    public function validate(): bool
    {
        $value = $this->args['value'];
        if(parent::isOptional() && ($value === null || (is_string($value) && trim($value) === ''))) {
            return true;
        }

        if(Money::make()->normalize($value, $this->args['option'] ?? 'USD') !== null) {
            return true;
        }

        $this->error = __('must be a valid currency amount.', 'typerocket-domain');
        return false;
    }

    public function isOptional(): bool
    {
        // Optional arrays can appear empty to the generic rule. Money accepts only scalar amounts.
        return false;
    }
}
