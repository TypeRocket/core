<?php
namespace TypeRocket\Utility;

use ReflectionReference;
use TypeRocket\Exceptions\ModelException;

class DataGridValues
{
    public const MARKER = '_tr_data_grid';
    public const CONSTRAINTS = '_tr_data_grid_constraints';

    /**
     * Carry the limits and headings from the time the PHP form was rendered to form validation.
     * The claim is transport metadata and never enters the stored grid value.
     */
    public static function signConstraints(
        bool $headerRow,
        ?array $headings,
        ?int $rowLimit,
        ?int $columnLimit,
        ?array $rowHeadings = null,
        ?int $rowMinimum = null,
        ?int $columnMinimum = null,
        bool $structureLocked = false
    ): ?string
    {
        if(!$structureLocked && $headings === null && $rowHeadings === null && $rowLimit === null && $columnLimit === null &&
            $rowMinimum === null && $columnMinimum === null) {
            return null;
        }

        // Text inputs strip line endings from their values before submitting.
        $inputValue = static fn($value) => is_scalar($value) ? str_replace(["\r", "\n"], '', (string) $value) : '';
        $headings = $headings === null ? null : array_map($inputValue, $headings);
        $rowHeadings = $rowHeadings === null ? null : array_map($inputValue, $rowHeadings);
        $payload = base64_encode(wp_json_encode(compact(
            'headerRow', 'headings', 'rowHeadings', 'rowLimit', 'columnLimit', 'rowMinimum', 'columnMinimum', 'structureLocked'
        )));

        return $payload . '.' . hash_hmac('sha256', $payload, wp_salt('nonce'));
    }

    /**
     * Validate marked form submissions before the model writes them, including Repeater entries.
     */
    public static function provisionFields(mixed $fields): mixed
    {
        if(!is_array($fields)) {
            return $fields;
        }

        foreach($fields as $key => $value) {
            // Submitted fields have no PHP references. Keep programmatic arrays and cycles intact.
            if(!is_array($value) || ReflectionReference::fromArrayElement($fields, $key) !== null) {
                continue;
            }

            $hasMarker = array_key_exists(self::MARKER, $value);
            if(!$hasMarker && !array_key_exists(self::CONSTRAINTS, $value)) {
                $fields[$key] = self::provisionFields($value);
                continue;
            }

            $mode = $value[self::MARKER] ?? null;
            if($hasMarker && (!in_array($mode, ['header', 'data'], true) || !array_key_exists('column_types', $value))) {
                throw new ModelException(__('The data grid submission is incomplete.', 'typerocket-domain'));
            }

            $fields[$key] = self::normalize($value, $mode === null ? null : $mode === 'header');
        }

        return $fields;
    }

    /**
     * Validate grid cells and return values in the model's storage format.
     */
    public static function normalize(array $value, ?bool $headerRow = null, array $trustedConstraints = []): array
    {
        $submitted = array_key_exists(self::CONSTRAINTS, $value) ? self::readConstraints($value[self::CONSTRAINTS]) : [];
        $constraints = array_replace($submitted, $trustedConstraints);
        $headerRow = $constraints['headerRow'] ?? $headerRow ?? true;
        $columns = $value['columns'] ?? null;
        $rows = $value['rows'] ?? null;
        $typed = array_key_exists('column_types', $value);
        $types = $typed ? $value['column_types'] : [];

        if(!is_array($columns) || !$columns || !array_is_list($columns) || !is_array($rows) || !array_is_list($rows)) {
            throw new ModelException(__('A data grid needs a first row and a list of rows.', 'typerocket-domain'));
        }

        if(!is_array($types) || !array_is_list($types) || ($typed && count($types) !== count($columns))) {
            throw new ModelException(__('The data grid needs a type for each column.', 'typerocket-domain'));
        }

        // Untyped legacy grids can be ragged, so check the width of both headings and body rows.
        $rowLimit = $constraints['rowLimit'] ?? null;
        $columnLimit = $constraints['columnLimit'] ?? null;
        $rowMinimum = $constraints['rowMinimum'] ?? null;
        $columnMinimum = $constraints['columnMinimum'] ?? null;
        if($rowLimit !== null && count($rows) > $rowLimit) {
            throw new ModelException(__('Rows cannot be added to this data grid.', 'typerocket-domain'));
        }
        if($columnLimit !== null && count($columns) > $columnLimit) {
            throw new ModelException(__('Columns cannot be added to this data grid.', 'typerocket-domain'));
        }
        if($rowMinimum !== null && count($rows) < $rowMinimum) {
            throw new ModelException(__('Rows cannot be removed from this data grid.', 'typerocket-domain'));
        }
        if($columnMinimum !== null && count($columns) < $columnMinimum) {
            throw new ModelException(__('Columns cannot be removed from this data grid.', 'typerocket-domain'));
        }

        $money = null;
        $currencies = [];
        foreach($types as $index => $type) {
            if($type === 'text' || $type === 'number') {
                continue;
            }

            if(is_string($type) && str_starts_with($type, 'money:')) {
                if(!$money) {
                    $money = Money::make();
                    $currencies = $money->currencies();
                }
                if(isset($currencies[substr($type, 6)])) {
                    continue;
                }
            }

            /* translators: %d is a data grid column number. */
            throw new ModelException(sprintf(__('Grid column %d has an unsupported type or currency.', 'typerocket-domain'), $index + 1));
        }

        $readOnlyColumn = isset($constraints['rowHeadings']) ? [$columns[0]] : null;
        $keepCorner = isset($constraints['headings'], $constraints['rowHeadings']);
        $keepOrder = $constraints['structureLocked'] ?? false;
        $cellTypes = $types;
        if($readOnlyColumn !== null) {
            unset($cellTypes[0]);
        }
        $columns = self::normalizeRow($columns, $headerRow ? [] : $cellTypes, 1, $money);
        if(isset($constraints['headings'])) {
            self::validateHeadings(
                $columns,
                $constraints['headings'],
                $columnLimit === null,
                $keepCorner,
                $keepOrder,
                __('The header row is locked for this data grid.', 'typerocket-domain')
            );
        }
        foreach($rows as $index => $row) {
            if(!is_array($row) || !array_is_list($row) || ($typed && count($row) !== count($columns))) {
                /* translators: %d is a data grid row number. */
                throw new ModelException(sprintf(__('Grid row %d does not match the grid columns.', 'typerocket-domain'), $index + 2));
            }
            if($columnLimit !== null && count($row) > $columnLimit) {
                throw new ModelException(__('Columns cannot be added to this data grid.', 'typerocket-domain'));
            }
            if($columnMinimum !== null && count($row) < $columnMinimum) {
                throw new ModelException(__('Columns cannot be removed from this data grid.', 'typerocket-domain'));
            }
            $rows[$index] = self::normalizeRow($row, $cellTypes, $index + 2, $money);
            if($readOnlyColumn !== null) {
                $readOnlyColumn[] = $row[0] ?? '';
            }
        }
        if($readOnlyColumn !== null) {
            self::validateHeadings(
                $readOnlyColumn,
                $constraints['rowHeadings'],
                $rowLimit === null,
                $keepCorner,
                $keepOrder,
                __('The header column is read-only for this data grid.', 'typerocket-domain')
            );
        }

        $normalized = compact('columns', 'rows');
        if($typed) {
            $normalized['column_types'] = $types;
        }

        return $normalized;
    }

    private static function readConstraints(mixed $claim): array
    {
        [$payload, $signature] = array_pad(explode('.', is_string($claim) ? $claim : '', 2), 2, '');
        if($payload && hash_equals(hash_hmac('sha256', $payload, wp_salt('nonce')), $signature)) {
            $decoded = base64_decode($payload, true);
            $constraints = $decoded === false ? null : json_decode($decoded, true);
            if(is_array($constraints)) {
                return $constraints;
            }
        }

        throw new ModelException(__('The data grid submission has invalid constraints.', 'typerocket-domain'));
    }

    private static function validateHeadings(
        array $values,
        array $headings,
        bool $allowAdditions,
        bool $keepCorner,
        bool $keepOrder,
        string $message
    ): void
    {
        if($keepOrder) {
            if(array_map('strval', $values) !== array_map('strval', $headings)) {
                throw new ModelException($message);
            }

            return;
        }

        // When both axes are protected, their shared cell cannot move with either band.
        if($keepCorner && (string) array_shift($values) !== (string) array_shift($headings)) {
            throw new ModelException($message);
        }

        // Moving or removing an intersecting band carries its heading with it. New headings start blank.
        $available = array_count_values($headings);
        foreach($values as $heading) {
            if($allowAdditions && (string) $heading === '') {
                continue;
            }
            if(empty($available[$heading])) {
                throw new ModelException($message);
            }
            $available[$heading]--;
        }
    }

    private static function normalizeRow(array $row, array $types, int $number, ?Money $money): array
    {
        foreach($row as $index => $cell) {
            $column = $index + 1;
            if(!is_string($cell) && !is_int($cell)) {
                /* translators: %1$d is the row number, %2$d is the column number. */
                throw new ModelException(sprintf(__('Grid row %1$d, column %2$d must contain a single value.', 'typerocket-domain'), $number, $column));
            }

            $type = $types[$index] ?? 'text';
            if($type === 'text') {
                continue;
            }

            $decimal = trim((string) $cell);
            if($decimal === '') {
                $row[$index] = '';
                continue;
            }

            if($type === 'number') {
                if(!preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $decimal)) {
                    /* translators: %1$d is the row number, %2$d is the column number. */
                    throw new ModelException(sprintf(__('Grid row %1$d, column %2$d must contain a number.', 'typerocket-domain'), $number, $column));
                }
                $row[$index] = $decimal;
                continue;
            }

            $currency = substr($type, 6);
            $amount = $money->normalize($decimal, $currency);
            if($amount === null) {
                /* translators: %1$d is the row number, %2$d is the column number, %3$s is the currency code. */
                throw new ModelException(sprintf(__('Grid row %1$d, column %2$d must contain a valid %3$s amount.', 'typerocket-domain'), $number, $column, $currency));
            }
            $row[$index] = $amount;
        }

        return $row;
    }
}
