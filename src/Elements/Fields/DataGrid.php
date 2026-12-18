<?php
namespace TypeRocket\Elements\Fields;

use TypeRocket\Core\Config;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Html\Html;
use TypeRocket\Http\DataGridCsvDownload;
use TypeRocket\Utility\DataGridCsv;
use TypeRocket\Utility\DataGridCsvContext;
use TypeRocket\Utility\DataGridValues;
use TypeRocket\Utility\Money;

/**
 * Editable grid with optional private CSV storage and saved revisions.
 */
class DataGrid extends Field
{
    protected function init()
    {
        $this->setType('data_grid');
        $this->setCast('array');
    }

    /**
     * Set the starting values in the first row of a new grid.
     *
     * Pass a heading string or an array with title, type, and optional currency.
     * Supported types are text, number, and money. Money defaults to USD.
     *
     * @return $this
     */
    public function setColumns(array $columns)
    {
        return $this->setSetting('columns', $columns);
    }

    /**
     * Display the first row as column headers.
     *
     * @return $this
     */
    public function setHeaderRow(bool $enabled = true)
    {
        return $this->setSetting('header_row', $enabled);
    }

    /**
     * Display the first column as row headers.
     *
     * @return $this
     */
    public function setHeaderColumn(bool $enabled = true)
    {
        return $this->setSetting('header_column', $enabled);
    }

    /**
     * Make the header row read-only and keep it at the top of the grid.
     *
     * @return $this
     */
    public function setHeaderRowLocked(bool $locked = true)
    {
        return $this->setSetting('header_row_locked', $locked);
    }

    /**
     * Keep the configured header row read-only and in the first position.
     *
     * @return $this
     */
    public function setHeaderRowReadOnly(bool $readOnly = true)
    {
        return $this->setSetting('header_row_read_only', $readOnly);
    }

    /**
     * Keep the configured header column read-only and in the first position.
     *
     * @return $this
     */
    public function setHeaderColumnReadOnly(bool $readOnly = true)
    {
        return $this->setSetting('header_column_read_only', $readOnly);
    }

    /** @return $this */
    public function setAllowAddRows(bool $enabled = true)
    {
        return $this->setSetting('allow_add_rows', $enabled);
    }

    /** @return $this */
    public function setAllowAddColumns(bool $enabled = true)
    {
        return $this->setSetting('allow_add_columns', $enabled);
    }

    /**
     * Keep the existing number and positions of rows and columns.
     *
     * @return $this
     */
    public function setStructureLocked(bool $locked = true)
    {
        return $this->setSetting('structure_locked', $locked);
    }

    /** @return $this */
    public function setAllowRemoveRows(bool $enabled = true)
    {
        return $this->setSetting('allow_remove_rows', $enabled);
    }

    /** @return $this */
    public function setAllowRemoveColumns(bool $enabled = true)
    {
        return $this->setSetting('allow_remove_columns', $enabled);
    }

    /** @return $this */
    public function setShowRowIndex(bool $show = true)
    {
        return $this->setSetting('show_row_index', $show);
    }

    /** @return $this */
    public function setShowColumnIndex(bool $show = true)
    {
        return $this->setSetting('show_column_index', $show);
    }

    /**
     * Offer a Wrap text button above the grid.
     *
     * @return $this
     */
    public function setWrapTextEnabled(bool $enabled = true)
    {
        return $this->setSetting('wrap_text_enabled', $enabled);
    }

    /**
     * Enable the private CSV editor for this field.
     *
     * A registered WordPress context binds automatically. Use setCsvContext() when the
     * application provides its own record context and save hook.
     *
     * @param string|null $filename Readable filename label. Null derives a label from the record and field.
     * @param int|null $revisions Number of previous versions to keep. Null uses the config default and zero disables revisions.
     * @return $this
     */
    public function storeAsCsv(?string $filename = null, ?int $revisions = null): static
    {
        return $this->setSetting('csv_storage', ['filename' => $filename, 'revisions' => $revisions]);
    }

    /**
     * Offer CSV or TSV import while keeping the field's storage configuration.
     *
     * Imports are enabled by default for file-backed grids and opt-in for metadata grids.
     *
     * @param bool $enabled Whether an editable grid offers the import dialog.
     * @return $this
     */
    public function setCsvImportEnabled(bool $enabled = true): static
    {
        return $this->setSetting('csv_import_enabled', $enabled);
    }

    /**
     * Override the site's row and column limits for CSV storage and imports.
     *
     * The editor displays at least two rows, including the first displayed row.
     *
     * @param int|null $rows Maximum displayed rows. Null uses the site default.
     * @param int|null $columns Maximum columns. Null uses the site default.
     * @return $this
     */
    public function setCsvLimits(?int $rows = null, ?int $columns = null): static
    {
        return $this->setSetting('csv_limits', compact('rows', 'columns'));
    }

    /**
     * Bind the grid to an application-registered context and its owning record.
     *
     * @param string $context Name registered with DataGridCsv::registerContext().
     * @param string|int $record Stable record key used by the context resolver.
     * @return $this
     */
    public function setCsvContext(string $context, string|int $record): static
    {
        return $this->setSetting('csv_context', [$context, $record]);
    }

    /**
     * Read the current value, loading the parsed matrix from disk for a saved CSV grid.
     *
     * @param bool $cast_skip_null Preserve null when reading an array-backed value.
     * @return mixed The field value, including any column types available for a saved CSV.
     * @throws ModelException If the application context is missing or denies access.
     * @throws \RuntimeException If the configured CSV storage or file cannot be read.
     */
    public function getValue($cast_skip_null = false)
    {
        $csv = $this->getSetting('csv_storage');
        if (!is_array($csv)) {
            return parent::getValue($cast_skip_null);
        }

        return $this->getCsvState($csv)['grid'];
    }

    /**
     * Render the grid and its enabled controls.
     *
     * CSV grids submit a signed claim and compact payload under a separate form prefix.
     * If a saved CSV is unavailable for editing, render the storage notice.
     *
     * @return string Field markup, or an empty string when the field is hidden.
     */
    public function getString()
    {
        if(!$this->canDisplay()) {
            return '';
        }

        $csv = $this->getSetting('csv_storage');
        $csvState = null;
        if (is_array($csv)) {
            try {
                $csvState = $this->getCsvState($csv);
                [$columns, $rows, $types] = $this->formatGrid($csvState['grid'], min(2, $csvState['limits']['columns']));
                foreach ([$columns, ...$rows] as $row) {
                    foreach ($row as $cell) {
                        if (is_string($cell) && strpbrk($cell, "\r\n") !== false) {
                            throw new ModelException(__('The CSV contains multiline cells. Download it to review the original values.', 'typerocket-domain'));
                        }
                    }
                }
            } catch (ModelException|\RuntimeException $error) {
                return $this->csvError($error, $csv);
            }
        } else {
            [$columns, $rows, $types] = $this->getGrid();
        }
        $name = $this->getNameAttributeString();
        $attributes = $this->getAttributes();
        $inputAttributes = array_filter(
            array_intersect_key($attributes, ['disabled' => true, 'readonly' => true]),
            static fn($value) => $value !== null && $value !== false
        );
        $locked = !empty($inputAttributes);
        $disabled = isset($inputAttributes['disabled']);
        $typed = $types !== null;
        $validateOnSave = !$csvState && !$disabled && Config::get('fields.data_grid.validate_on_save', false);
        $currencies = Money::make()->currencies();
        unset($attributes['disabled'], $attributes['readonly']);

        $headerRow = $this->getSetting('header_row', true);
        $headerColumn = $this->getSetting('header_column', false);
        $headerRowLocked = $headerRow && $this->getSetting('header_row_locked', false);
        $headerRowReadOnly = $headerRow && ($headerRowLocked || $this->getSetting('header_row_read_only', false));
        $headerColumnReadOnly = $headerColumn && $this->getSetting('header_column_read_only', false);
        $rowHeadings = $headerColumnReadOnly
            ? [$columns[0], ...array_map(static fn(array $row) => $row[0] ?? '', $rows)]
            : null;
        $structureLocked = $this->getSetting('structure_locked', false);
        $allowAddRows = !$structureLocked && $this->getSetting('allow_add_rows', true);
        $allowAddColumns = !$structureLocked && $this->getSetting('allow_add_columns', true);
        $allowRemoveRows = !$structureLocked && $this->getSetting('allow_remove_rows', true);
        $allowRemoveColumns = !$structureLocked && $this->getSetting('allow_remove_columns', true);
        $showRowIndex = $this->getSetting('show_row_index', true);
        $showColumnIndex = $this->getSetting('show_column_index', true);
        $constraints = $validateOnSave ? DataGridValues::signConstraints(
            $headerRow,
            $headerRowReadOnly ? $columns : null,
            $allowAddRows ? null : count($rows),
            $allowAddColumns ? null : count($columns),
            $rowHeadings,
            $allowRemoveRows ? null : count($rows),
            $allowRemoveColumns ? null : count($columns),
            $structureLocked
        ) : null;
        $csvControls = $csvInputs = [];
        $canImport = !$locked && $this->getSetting('csv_import_enabled', $csvState !== null);
        if ($csvState || $canImport) {
            $overrides = $this->getSetting('csv_limits');
            $limits = $csvState['limits'] ?? DataGridCsv::limits($overrides['rows'] ?? null, $overrides['columns'] ?? null);
            $attributes += [
                'data-tr-grid-csv-max-bytes' => $limits['bytes'],
                'data-tr-grid-csv-max-rows' => $limits['rows'],
                'data-tr-grid-csv-max-columns' => $limits['columns'],
            ];
        }
        if ($csvState) {
            try {
                [$csvAttributes, $csvControls, $csvInputs] = $this->csvControls($csv, $csvState, [
                    'headerRow' => $headerRow,
                    'headings' => $headerRowReadOnly ? $columns : null,
                    'rowHeadings' => $rowHeadings,
                    'rowLimit' => $allowAddRows ? null : count($rows),
                    'columnLimit' => $allowAddColumns ? null : count($columns),
                    'rowMinimum' => $allowRemoveRows ? null : count($rows),
                    'columnMinimum' => $allowRemoveColumns ? null : count($columns),
                    'structureLocked' => $structureLocked,
                    'editable' => !$locked,
                    'initialHeadings' => $headerRow && !$csvState['file'] && empty($csvState['reference']['columns']) ? $columns : null,
                ], $locked, $disabled);
                $attributes += $csvAttributes;
            } catch (ModelException|\RuntimeException $error) {
                return $this->csvError($error, $csv);
            }
        }
        if ($canImport || isset($attributes['data-tr-grid-csv-revisions'])) {
            wp_enqueue_script('jquery-ui-dialog');
            wp_enqueue_style('wp-jquery-ui-dialog');
        }
        if ($canImport) {
            array_unshift($csvControls, $this->csvButton('import', __('Import CSV', 'typerocket-domain'), 'upload'));
        }
        /* translators: %s is the column letter, such as A or AA. */
        $headingLabel = __('Column %s heading', 'typerocket-domain');
        /* translators: %1$d is the row number, %2$s is the column letter. */
        $valueLabel = __('Row %1$d, column %2$s', 'typerocket-domain');
        /* translators: %s is the column letter, such as A or AA. */
        $columnActionsLabel = __('Column %s actions', 'typerocket-domain');
        /* translators: %d is the row number. */
        $rowActionsLabel = __('Row %d actions', 'typerocket-domain');
        $attributes['class'] = trim('tr-data-grid ' . ($attributes['class'] ?? ''));
        $attributes['data-tr-grid-heading-label'] = $headingLabel;
        $attributes['data-tr-grid-value-label'] = $valueLabel;
        $attributes['data-tr-grid-column-actions-label'] = $columnActionsLabel;
        $attributes['data-tr-grid-row-actions-label'] = $rowActionsLabel;
        $attributes['data-tr-grid-currencies'] = wp_json_encode($currencies);
        if($typed) {
            $attributes['data-tr-grid-typed'] = 'true';
        }
        if($validateOnSave) {
            $attributes['data-tr-grid-validate-on-save'] = 'true';
        }
        if($headerRow) {
            $attributes['data-tr-grid-header-row'] = 'true';
        }
        if($headerColumn) {
            $attributes['data-tr-grid-header-column'] = 'true';
        }
        if($headerRowLocked) {
            $attributes['data-tr-grid-lock-header-row'] = 'true';
        }
        if($headerRowReadOnly) {
            $attributes['data-tr-grid-read-only-header-row'] = 'true';
        }
        if($headerColumnReadOnly) {
            $attributes['data-tr-grid-read-only-header-column'] = 'true';
        }
        if(!$allowAddRows) {
            $attributes['data-tr-grid-allow-add-rows'] = 'false';
        }
        if(!$allowAddColumns) {
            $attributes['data-tr-grid-allow-add-columns'] = 'false';
        }
        if(!$allowRemoveRows) {
            $attributes['data-tr-grid-allow-remove-rows'] = 'false';
        }
        if(!$allowRemoveColumns) {
            $attributes['data-tr-grid-allow-remove-columns'] = 'false';
        }
        if(!$showRowIndex) {
            $attributes['data-tr-grid-show-row-index'] = 'false';
        }
        if(!$showColumnIndex) {
            $attributes['data-tr-grid-show-column-index'] = 'false';
        }
        if($structureLocked) {
            $attributes['data-tr-grid-structure-locked'] = 'true';
        }
        if($locked) {
            $attributes['data-tr-grid-locked'] = 'true';
        }

        $lastColumn = count($columns) - 1;
        $firstMovableColumn = $headerColumnReadOnly ? 1 : 0;
        $moveLeft = __('Move column left', 'typerocket-domain');
        $moveRight = __('Move column right', 'typerocket-domain');
        $insertLeft = __('Insert column left', 'typerocket-domain');
        $insertRight = __('Insert column right', 'typerocket-domain');
        $removeColumn = __('Remove column', 'typerocket-domain');
        $insertAbove = __('Insert row above', 'typerocket-domain');
        $insertBelow = __('Insert row below', 'typerocket-domain');
        $duplicate = __('Duplicate', 'typerocket-domain');
        $rtl = is_rtl();
        $headings = Html::tr(['class' => 'tr-data-grid-coordinates']);
        $headings->nest(Html::th(['class' => 'tr-data-grid-row-action-heading', 'scope' => 'col'],
            Html::span(['class' => 'tr-sr-only'], esc_html__('Row actions', 'typerocket-domain'))
        ));
        $letters = [];
        foreach(array_keys($columns) as $index) {
            $letter = $letters[] = $this->columnLetter($index);
            $pinned = $index < $firstMovableColumn;
            $atStart = $index <= $firstMovableColumn;
            $atEnd = $index === $lastColumn;
            $movable = !$structureLocked && !$pinned && $lastColumn > $firstMovableColumn;
            $actions = $this->actions($letter, sprintf($columnActionsLabel, $letter), $locked || !$showColumnIndex, $movable, [
                $this->menuSection([
                    $this->action('column-left', $moveLeft, $locked || !$movable || ($rtl ? $atEnd : $atStart), 'arrow-left-alt2'),
                    $this->action('column-right', $moveRight, $locked || !$movable || ($rtl ? $atStart : $atEnd), 'arrow-right-alt2'),
                ]),
                $this->menuSection([
                    $this->action('insert-column-before', $rtl ? $insertRight : $insertLeft, $locked || $pinned || !$allowAddColumns, 'plus-alt2'),
                    $this->action('insert-column-after', $rtl ? $insertLeft : $insertRight, $locked || !$allowAddColumns, 'plus-alt2'),
                    $this->action('duplicate-column', $duplicate, $locked || $pinned || !$allowAddColumns, 'admin-page'),
                ]),
                $this->columnTypeControl(
                    $typed && !$disabled && !$csvState ? $name . '[column_types][]' : null,
                    $types[$index] ?? 'text',
                    $currencies,
                    $disabled
                ),
                $this->menuSection([
                    $this->action('remove-column', $removeColumn, $locked || $pinned || !$allowRemoveColumns || $lastColumn === 0, 'no-alt'),
                ], true),
            ]);
            $headings->nest(Html::th([
                'class' => 'tr-data-grid-column',
                'scope' => 'col',
                'aria-label' => $letter,
            ], [$actions, $this->divider('column', $rtl ? $insertLeft : $insertRight, $locked || !$showColumnIndex || !$allowAddColumns || $index === $lastColumn)]));
        }
        $rows = [$columns, ...$rows];
        $lastRow = count($rows) - 1;
        $firstMovableRow = $headerRowReadOnly ? 1 : 0;
        $moveUp = __('Move row up', 'typerocket-domain');
        $moveDown = __('Move row down', 'typerocket-domain');
        $removeRow = __('Remove row', 'typerocket-domain');
        $body = Html::tbody();
        foreach($rows as $rowIndex => $values) {
            $row = Html::tr(['class' => 'tr-data-grid-row']);
            $number = $rowIndex + 1;
            $pinned = $rowIndex < $firstMovableRow;
            $movable = !$structureLocked && !$pinned && $lastRow > $firstMovableRow;
            $canRemove = $allowRemoveRows && !$pinned && $lastRow > 1;
            $menuDisabled = $locked || !$showRowIndex || (!$allowAddRows && !$movable && !$canRemove);
            $row->nest(Html::th(['class' => 'tr-data-grid-row-actions', 'scope' => 'row', 'aria-label' => (string) $number], [
                $this->actions((string) $number, sprintf($rowActionsLabel, $number), $menuDisabled, $movable, [
                    $this->menuSection([
                        $this->action('row-up', $moveUp, $locked || !$movable || $rowIndex <= $firstMovableRow, 'arrow-up-alt2'),
                        $this->action('row-down', $moveDown, $locked || !$movable || $rowIndex === $lastRow, 'arrow-down-alt2'),
                    ]),
                    $this->menuSection([
                        $this->action('insert-row-before', $insertAbove, $locked || $pinned || !$allowAddRows, 'plus-alt2'),
                        $this->action('insert-row-after', $insertBelow, $locked || !$allowAddRows, 'plus-alt2'),
                        $this->action('duplicate-row', $duplicate, $locked || $pinned || !$allowAddRows || ($headerColumnReadOnly && $lastColumn === 0), 'admin-page'),
                    ]),
                    $this->menuSection([
                        $this->action('remove-row', $removeRow, $locked || !$canRemove, 'no-alt'),
                    ], true),
                ]),
                $this->divider('row', $insertBelow, $locked || !$showRowIndex || !$allowAddRows || $rowIndex === $lastRow),
            ]));
            $rowName = $rowIndex === 0 ? $name . '[columns][]' : $name . '[rows][' . ($rowIndex - 1) . '][]';
            if ($csvState) {
                $rowName = '';
            }
            $isColumnHeader = $headerRow && $rowIndex === 0;
            foreach($letters as $columnIndex => $letter) {
                $readOnly = !$disabled && ($locked || $pinned || ($headerColumnReadOnly && $columnIndex === 0));
                $value = $values[$columnIndex] ?? '';
                $class = $rowIndex === 0 ? 'tr-data-grid-value tr-data-grid-heading' : 'tr-data-grid-value';
                $label = $isColumnHeader ? sprintf($headingLabel, $letter) : sprintf($valueLabel, $number, $letter);
                $staticValue = '';
                if($readOnly) {
                    // Preserve the value the original single-line control submitted alongside the visible label.
                    $value = is_scalar($value) ? str_replace(["\r", "\n"], '', (string) $value) : '';
                    $input = Html::input('hidden', $rowName, str_replace('&', '&amp;', $value), ['class' => $class]);
                    $staticValue = Html::span(
                        ['class' => 'tr-data-grid-read-only-value'],
                        htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    );
                } else {
                    $input = $this->textInput($rowName, $value, $class, $label, $inputAttributes);
                }
                $cellAttributes = ['class' => 'tr-data-grid-cell'];
                if($isColumnHeader) {
                    $cellAttributes['role'] = 'columnheader';
                } elseif($headerColumn && $columnIndex === 0) {
                    $cellAttributes['role'] = 'rowheader';
                }
                $row->nest(Html::td($cellAttributes, [
                    $input,
                    Html::span([
                        'class' => 'tr-data-grid-money-display',
                        'aria-hidden' => 'true',
                        'hidden' => 'hidden',
                    ]),
                    Html::span(['class' => 'tr-sr-only tr-data-grid-cell-error', 'hidden' => 'hidden']),
                    $staticValue,
                ]));
            }
            $body->nest($row);
        }

        $hasHistory = !$locked && !$structureLocked && ($allowAddRows || $allowAddColumns || $showRowIndex || $showColumnIndex);
        $addControls = [
            'rows' => $this->action('add-row', __('Add row', 'typerocket-domain'), $locked || !$allowAddRows),
            'columns' => $this->action('add-column', __('Add column', 'typerocket-domain'), $locked || !$allowAddColumns),
        ];
        if($csvState) {
            foreach($addControls as $axis => $button) {
                $addControls[$axis] = Html::div(['class' => 'tr-data-grid-add'], [
                    $button,
                    Html::span(['class' => 'tr-data-grid-usage', 'data-tr-grid-usage' => $axis]),
                ]);
            }
        }

        $table = Html::table(['class' => 'widefat', 'aria-label' => $this->getLabel()], [Html::thead($headings), $body]);
        $toolbar = Html::div(['class' => 'tr-data-grid-toolbar'], [
            ...array_values($addControls),
            Html::div(['class' => 'tr-data-grid-feedback tr-sr-only'],
                Html::div(['class' => 'tr-data-grid-status', 'role' => 'status', 'aria-atomic' => 'true'])),
        ]);

        $schema = [
            'type' => 'hidden',
            'class' => 'tr-data-grid-schema',
            'value' => $headerRow ? 'header' : 'data',
        ];
        if($typed && $validateOnSave) {
            $schema['name'] = $name . '[' . DataGridValues::MARKER . ']';
        }
        $constraintsInput = $constraints !== null
            ? Html::input('hidden', $name . '[' . DataGridValues::CONSTRAINTS . ']', $constraints)
            : '';

        $actions = [];
        if($this->getSetting('wrap_text_enabled', true)) {
            $actions[] = Html::button([
                'class' => 'button button-compact tr-field-button',
                'type' => 'button',
                'data-tr-grid-wrap-toggle' => 'true',
                'aria-pressed' => 'false',
            ], [$this->icon('editor-break'), esc_html__('Wrap text', 'typerocket-domain')]);
        }

        $history = '';
        if($hasHistory) {
            wp_enqueue_script('jquery-ui-dialog');
            wp_enqueue_style('wp-jquery-ui-dialog');
            $actions[] = Html::div([
                'class' => 'button-group',
                'role' => 'group',
                'aria-label' => __('Undo and redo', 'typerocket-domain'),
            ], [
                $this->historyButton('undo', __('Undo grid change', 'typerocket-domain')),
                $this->historyButton('redo', __('Redo grid change', 'typerocket-domain')),
            ]);
            $actions[] = Html::button([
                'class' => 'button button-compact tr-field-button tr-data-grid-history-open',
                'type' => 'button',
                'data-tr-grid-history-open' => 'true',
                'aria-label' => __('History', 'typerocket-domain'),
                'aria-haspopup' => 'dialog',
                'title' => __('Grid history', 'typerocket-domain'),
                'hidden' => 'hidden',
            ], $this->icon('backup'));
            $history = Html::div([
                'class' => 'tr-data-grid-history',
                'data-tr-grid-history-title' => __('Grid history', 'typerocket-domain'),
                'hidden' => 'hidden',
            ], [
                Html::p(['class' => 'tr-data-grid-history-help'], esc_html__('Each point represents the row and column layout after that action. Existing cells keep their current values. Restored rows and columns bring back the values they held when removed.', 'typerocket-domain')),
                Html::ol(['class' => 'tr-data-grid-history-list']),
                Html::div(['class' => 'tr-data-grid-history-confirmation', 'hidden' => 'hidden'], [
                    Html::p([], esc_html__('Restore this point?', 'typerocket-domain')),
                    Html::p(['class' => 'tr-data-grid-history-impact', 'data-tr-grid-history-impact' => 'true']),
                    Html::div(['class' => 'tr-data-grid-history-confirmation-actions'], [
                        Html::button(['class' => 'button button-compact tr-field-button', 'type' => 'button', 'data-tr-grid-history-cancel' => 'true'], esc_html__('Cancel', 'typerocket-domain')),
                        Html::button(['class' => 'button button-compact tr-field-button button-primary', 'type' => 'button', 'data-tr-grid-history-confirm' => 'true'], esc_html__('Confirm', 'typerocket-domain')),
                    ]),
                    Html::div(['class' => 'tr-data-grid-history-error', 'role' => 'status', 'aria-atomic' => 'true']),
                ]),
            ]);
        }

        $actions = [...$actions, ...$csvControls];
        $actionBar = $actions ? Html::div([
            'class' => 'tr-data-grid-action-bar',
            'role' => 'group',
            'aria-label' => __('Grid actions', 'typerocket-domain'),
            'hidden' => 'hidden',
        ], $actions) : '';

        return (string) Html::div($attributes, [
            $actionBar,
            Html::div(['class' => 'tr-data-grid-scroll'], $table),
            Html::el('input', $schema),
            $constraintsInput,
            ...$csvInputs,
            $toolbar,
            Html::div(['class' => 'tr-data-grid-error-summary', 'aria-live' => 'polite', 'aria-atomic' => 'true']),
            $history,
        ]);
    }

    protected function historyButton(string $action, string $label): Html
    {
        return Html::button([
            'class' => 'button button-compact tr-field-button',
            'type' => 'button',
            'data-tr-grid-history-action' => $action,
            'aria-label' => $label,
            'title' => $label,
            'disabled' => 'disabled',
        ], $this->icon($action));
    }

    protected function columnLetter(int $index): string
    {
        $letters = '';
        for($position = $index + 1; $position > 0; $position = intdiv($position - 1, 26)) {
            $letters = chr(65 + ($position - 1) % 26) . $letters;
        }

        return $letters;
    }

    /**
     * Prepare the field value and column types for rendering.
     *
     * @return array{list<mixed>, list<list<mixed>>, list<string>|null} First row, remaining rows, and optional column types.
     * @throws ModelException If a CSV grid lacks an authorized context.
     * @throws \RuntimeException If a CSV file cannot be read.
     */
    protected function getGrid(): array
    {
        $value = $this->getValue();
        return $this->formatGrid(is_array($value) ? $value : []);
    }

    /**
     * Format a saved grid for display while preserving cells from ragged rows.
     *
     * @param array $value Grid data from the model or CSV store, or an empty array for field defaults.
     * @param int $defaultColumnCount Number of blank columns when no starting headings are configured.
     * @return array{list<mixed>, list<list<mixed>>, list<string>|null} First row, remaining rows, and optional column types.
     */
    private function formatGrid(array $value, int $defaultColumnCount = 2): array
    {
        $columns = $value['columns'] ?? null;
        $rows = $value['rows'] ?? [];
        $types = is_array($value['column_types'] ?? null) ? array_values($value['column_types']) : null;

        if(!is_array($columns) || !$columns) {
            $defaults = $this->getSetting('columns');
            $defaults = is_array($defaults) && $defaults ? $defaults : array_fill(0, $defaultColumnCount, '');
            $columns = array_map(static fn($column) => is_array($column) ? ($column['title'] ?? '') : $column, array_values($defaults));
            if(!$rows && $types === null) {
                $defaultTypes = array_map(fn($column) => is_array($column) ? $this->columnType($column) : 'text', array_values($defaults));
                if(array_diff($defaultTypes, ['text'])) {
                    $types = $defaultTypes;
                }
            }
        }

        $columns = array_values($columns);
        $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        $columnCount = count($columns);

        // Keep cells from longer saved rows visible and leave missing cells blank.
        foreach($rows as $index => $row) {
            $rows[$index] = array_values($row);
            $columnCount = max($columnCount, count($row));
        }

        if($types !== null) {
            $types = array_map($this->columnType(...), array_pad(array_slice($types, 0, $columnCount), $columnCount, 'text'));
        }

        return [array_pad($columns, $columnCount, ''), $rows ?: [[]], $types];
    }

    /**
     * Resolve the field's explicit context or its registered WordPress binding.
     *
     * @param string $path Full dot-delimited field path, including Repeater keys.
     * @return array{string, string|int}|null Context name and record ID if available.
     */
    private function getCsvBinding(string $path): ?array
    {
        return $this->getSetting('csv_context') ?: DataGridCsvContext::binding($this->getForm()?->getModel(), $path);
    }

    /**
     * Resolve the saved locator and current file version for this field placement.
     *
     * @param array{filename?: string|null, revisions?: int|null} $settings CSV storage settings.
     * @return array{context: string, record: string|int, path: string, reference: array, file: mixed,
     *     grid: array, version: string|null, hash?: string, csvRows: int|null, csvColumns: int|null,
     *     limits: array{bytes: int, rows: int, columns: int}}
     * @throws ModelException If the application context is missing or denies access.
     * @throws \RuntimeException If the private file cannot be read as grid data.
     */
    private function getCsvState(array $settings): array
    {
        $path = $this->getDots();
        $binding = $this->getCsvBinding($path);
        if (!$binding) {
            throw new ModelException(__('Set an application CSV context for this Data Grid.', 'typerocket-domain'));
        }

        [$context, $record] = $binding;
        $reference = DataGridCsv::reference($context, $record, $path);
        $reference = is_array($reference) ? $reference : [];
        $file = $reference[DataGridCsv::LOCATOR] ?? null;
        $overrides = $this->getSetting('csv_limits');
        $csvRows = $overrides['rows'] ?? null;
        $csvColumns = $overrides['columns'] ?? null;
        $limits = DataGridCsv::limits($csvRows, $csvColumns);
        $state = ['grid' => $reference, 'version' => null];
        if (is_string($file)) {
            $state = DataGridCsv::store($settings['revisions'] ?? null, $csvRows, $csvColumns)->load($file);
        }

        return $state + compact('context', 'record', 'path', 'reference', 'file', 'csvRows', 'csvColumns', 'limits');
    }

    /**
     * Build CSV editor attributes, toolbar controls, and hidden form inputs.
     *
     * @param array{filename?: string|null, revisions?: int|null} $settings CSV storage settings.
     * @param array $state Saved reference, file version, and field context from getCsvState().
     * @param array<string, mixed> $constraints Form restrictions to sign into the save claim.
     * @param bool $locked Whether the editor allows changes to this grid.
     * @param bool $disabled Whether to disable the hidden submission inputs.
     * @return array{array<string, int|string|false>, list<Html>, list<Html>} Attributes, toolbar controls, and hidden inputs.
     * @throws ModelException If the context cannot issue a valid save or read grant.
     * @throws \RuntimeException If saved revisions cannot be read from private storage.
     */
    private function csvControls(array $settings, array $state, array $constraints, bool $locked, bool $disabled): array
    {
        $revisions = $settings['revisions'] ?? null;
        $filename = $settings['filename'] ?? null;
        $csvRows = $state['csvRows'];
        $csvColumns = $state['csvColumns'];
        $claim = DataGridCsv::issue($state['context'], $state['record'], $state['path'], $state['reference'],
            $state['version'], $filename, $revisions, $constraints + compact('csvRows', 'csvColumns'));
        $attributes = ['data-tr-grid-csv' => 'true'];
        $name = DataGridCsv::PREFIX . $this->getBrackets();
        $inputAttributes = $disabled ? ['disabled' => 'disabled'] : [];
        $inputs = [
            Html::input('hidden', $name . '[' . DataGridCsv::CLAIM . ']', $claim,
                ['class' => 'tr-data-grid-csv-claim'] + $inputAttributes),
            Html::input('hidden', $name . '[' . DataGridCsv::PAYLOAD . ']', '',
                ['class' => 'tr-data-grid-csv-value'] + $inputAttributes),
        ];
        if (DataGridCsvContext::binding($this->getForm()?->getModel(), $state['path'])
            === [$state['context'], (string) $state['record']]) {
            $root = explode('.', $state['path'], 2)[0];
            $marker = $this->getPrefix() . '[' . $root . '][' . DataGridCsv::LOCATOR . ']';
            $inputs[] = Html::input('hidden', $marker, '', $inputAttributes);
        }
        $controls = [];
        if (is_string($state['file']) && has_action('admin_post_' . DataGridCsvDownload::ACTION)) {
            $grant = DataGridCsv::issueRead($state['context'], $state['record'], $state['path'], $state['file'],
                $revisions, $csvRows, $csvColumns);
            $controls[] = Html::a([$this->icon('download'), esc_html__('Download CSV', 'typerocket-domain')], DataGridCsvDownload::url($grant), [
                'class' => 'button button-compact tr-field-button',
                'data-tr-grid-csv-download' => 'true',
            ]);
            if (!$locked) {
                $saved = DataGridCsv::store($revisions, $csvRows, $csvColumns)->revisions($state['file']);
                if ($saved) {
                    $attributes['data-tr-grid-csv-revisions'] = wp_json_encode(array_map(static fn (array $revision): array => [
                        'date' => $revision['created_at'],
                        'url' => DataGridCsvDownload::url($grant, $revision['id'], true),
                    ], $saved));
                    $controls[] = $this->csvButton('revisions', __('Revisions', 'typerocket-domain'), 'clock');
                }
            }
        }

        return [$attributes, $controls, $inputs];
    }

    /**
     * Create a toolbar button that opens a CSV editor dialog.
     *
     * @param string $action Dialog action used by the browser event handler.
     * @param string $label Translated text shown on the button.
     * @param string $icon Dashicon name shown beside the label.
     * @return Html The action button.
     */
    private function csvButton(string $action, string $label, string $icon): Html
    {
        return Html::button([
            'type' => 'button',
            'class' => 'button button-compact tr-field-button',
            'aria-haspopup' => 'dialog',
            'data-tr-grid-csv-' . $action => 'true',
        ], [$this->icon($icon), esc_html($label)]);
    }

    /**
     * Render a storage error and preserve the saved locator during sibling field saves.
     *
     * A still-authorized editor can download the raw file when the app has registered the endpoint.
     *
     * @param \Exception $error The error encountered while loading or rendering CSV data.
     * @param array{filename?: string|null, revisions?: int|null} $settings CSV storage settings.
     * @return string Notice markup with a preservation claim and download link when available.
     */
    private function csvError(\Exception $error, array $settings): string
    {
        $notice = (string) Html::p(['class' => 'notice notice-error', 'role' => 'alert'], esc_html($error->getMessage()));
        $path = $this->getDots();
        $binding = $this->getCsvBinding($path);
        if (!$binding || str_contains($path, '{{')) {
            return $notice;
        }

        [$context, $record] = $binding;
        try {
            // A failed read must leave the locator in place if the editor saves a sibling field.
            $reference = DataGridCsv::reference($context, $record, $path);
            if (is_array($reference) && isset($reference[DataGridCsv::LOCATOR])) {
                $claim = DataGridCsv::issue($context, $record, $path, $reference, null, $settings['filename'] ?? null,
                    $settings['revisions'] ?? null, ['editable' => false]);
                $name = DataGridCsv::PREFIX . $this->getBrackets();
                $notice .= Html::input('hidden', $name . '[' . DataGridCsv::CLAIM . ']', $claim);
                if (has_action('admin_post_' . DataGridCsvDownload::ACTION)) {
                    $grant = DataGridCsv::issueRead($context, $record, $path, $reference[DataGridCsv::LOCATOR], $settings['revisions'] ?? null);
                    $notice .= Html::a(esc_html__('Download CSV', 'typerocket-domain'), DataGridCsvDownload::url($grant),
                        ['class' => 'button button-compact tr-field-button']);
                }
            }
        } catch (ModelException|\RuntimeException) {
            // The original notice describes the condition that made this field unavailable.
        }

        return $notice;
    }

    protected function columnType(mixed $definition): string
    {
        $type = is_array($definition) ? ($definition['type'] ?? 'text') : $definition;
        if($type === 'number') {
            return 'number';
        }
        if($type === 'money') {
            $currency = is_array($definition) ? ($definition['currency'] ?? 'USD') : 'USD';
            $type = is_string($currency) ? 'money:' . strtoupper($currency) : '';
        }

        return is_string($type) && preg_match('/^money:[A-Z]{3}$/D', $type) ? $type : 'text';
    }

    protected function columnTypeControl(?string $name, string $type, array $currencies, bool $disabled): Html
    {
        $attributes = ['class' => 'tr-data-grid-column-type'];
        if($name !== null) {
            $attributes['name'] = $name;
        }
        if($disabled) {
            $attributes['disabled'] = 'disabled';
        }

        $option = static function (string $value, string $label) use ($type): Html {
            $attributes = ['value' => $value];
            if($value === $type) {
                $attributes['selected'] = 'selected';
            }
            return Html::option($attributes, esc_html($label));
        };

        $moneyOptions = Html::optgroup(['label' => __('Money', 'typerocket-domain')]);
        foreach(array_keys($currencies) as $code) {
            $moneyOptions->nest($option('money:' . $code, $code));
        }
        if(str_starts_with($type, 'money:') && !isset($currencies[substr($type, 6)])) {
            /* translators: %s is the unavailable currency code. */
            $moneyOptions->nest($option($type, sprintf(__('%s (unavailable)', 'typerocket-domain'), substr($type, 6))));
        }

        return Html::label(['class' => 'tr-data-grid-type-control'], [
            Html::span([], esc_html__('Column type', 'typerocket-domain')),
            Html::select($attributes, [
                $option('text', __('Text', 'typerocket-domain')),
                $option('number', __('Number', 'typerocket-domain')),
                $moneyOptions,
            ]),
        ]);
    }

    protected function textInput(string $name, mixed $value, string $class, string $label, array $attributes): Html
    {
        // Keep literal entity text intact when the input is read back from the DOM.
        $text = is_scalar($value) ? str_replace('&', '&amp;', (string) $value) : '';

        return Html::input('text', $name, $text, $attributes + [
            'class' => $class,
            'aria-label' => $label,
        ]);
    }

    protected function action(string $action, string $label, bool $disabled, ?string $icon = null): Html
    {
        $attributes = ['type' => 'button', 'data-tr-grid-action' => $action];
        if($disabled) {
            $attributes['disabled'] = 'disabled';
        }

        $attributes['class'] = $icon ? 'tr-data-grid-menu-action' : 'button button-compact tr-field-button';
        return Html::button($attributes, [
            $this->icon($icon ?? 'plus-alt2'),
            esc_html($label),
        ]);
    }

    protected function menuSection(array $actions, bool $destructive = false): Html
    {
        $class = 'tr-data-grid-menu-section' . ($destructive ? ' tr-data-grid-menu-remove' : '');

        return Html::div(['class' => $class], $actions);
    }

    protected function actions(string $coordinate, string $label, bool $disabled, bool $movable, array $buttons): Html
    {
        $attributes = [
            'type' => 'button',
            'class' => 'button-link tr-data-grid-handle',
            'data-tr-grid-toggle' => '',
            'aria-label' => $label,
            'aria-expanded' => 'false',
            'title' => $label,
        ];
        if($disabled) {
            $attributes['disabled'] = 'disabled';
        }

        return Html::div(['class' => 'tr-data-grid-actions'], [
            Html::span([
                'class' => 'tr-data-grid-drag-label',
                'data-tr-grid-drag' => '',
                'data-tr-grid-movable' => !$disabled && $movable ? 'true' : 'false',
                'aria-hidden' => 'true',
            ], $coordinate),
            Html::button($attributes, $this->icon('arrow-down-alt2')),
            Html::div([
                'class' => 'tr-data-grid-menu',
                'role' => 'group',
                'aria-label' => $label,
                'hidden' => 'hidden',
            ], [
                Html::div(['class' => 'tr-data-grid-menu-title', 'aria-hidden' => 'true'], esc_html($label)),
                Html::div(['class' => 'tr-data-grid-menu-commands'], $buttons),
            ]),
        ]);
    }

    protected function divider(string $axis, string $label, bool $hidden): Html
    {
        $attributes = [
            'type' => 'button',
            'class' => 'tr-data-grid-divider tr-data-grid-divider-' . $axis,
            'data-tr-grid-insert' => $axis,
            'tabindex' => '-1',
            'aria-label' => $label,
        ];
        if($hidden) {
            $attributes['hidden'] = 'hidden';
        }

        return Html::button($attributes, Html::span([
            'class' => 'tr-data-grid-insert-icon dashicons dashicons-plus-alt2',
            'aria-hidden' => 'true',
        ]));
    }

    protected function icon(string $name): Html
    {
        return Html::span(['class' => 'dashicons dashicons-' . $name, 'aria-hidden' => 'true']);
    }
}
