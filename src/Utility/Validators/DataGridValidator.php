<?php
namespace TypeRocket\Utility\Validators;

use TypeRocket\Exceptions\ModelException;
use TypeRocket\Utility\DataGridValues;

class DataGridValidator extends ValidatorRule
{
    public const KEY = 'data_grid';

    /**
     * Apply server-provided constraints to a model or controller validation rule.
     *
     * @param array{
     *     headings?: list<string>, rowHeadings?: list<string>, rowLimit?: int, columnLimit?: int,
     *     rowMinimum?: int, columnMinimum?: int, headerRow?: bool, structureLocked?: bool
     * } $constraints
     *        Protected headings, dimension limits, first-row mode, and whether heading order is fixed.
     */
    public function __construct(private array $constraints = [])
    {
    }

    public function validate(): bool
    {
        $value = $this->args['value'];
        if(parent::isOptional() && ($value === null || $value === '')) {
            return true;
        }

        if(!is_array($value)) {
            $this->error = __('must be a data grid.', 'typerocket-domain');
            return false;
        }

        try {
            DataGridValues::normalize($value, ($this->args['option'] ?? 'header') !== 'data', $this->constraints);
            return true;
        } catch(ModelException $e) {
            /* translators: %s is the validation error for the data grid. */
            $this->error = sprintf(__('contains invalid grid data. %s', 'typerocket-domain'), $e->getMessage());
            return false;
        }
    }

    public function isOptional(): bool
    {
        // An optional grid may be omitted, but an array that is present must have a valid shape.
        return false;
    }
}
