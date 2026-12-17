import { openGridHistory } from './data-grid-history-dialog.js';
import { gridFileLimits, openGridImport, openGridRevisions } from './data-grid-csv.js';

const { __, _n, sprintf } = wp.i18n;
const toggleSelector = '[data-tr-grid-toggle]';
const dragSelector = '[data-tr-grid-drag]';
const columnTypeSelector = '.tr-data-grid-column-type';
const filePayloadSelector = '.tr-data-grid-csv-value';
const editableCellSelector = '.tr-data-grid-value:not([type="hidden"]):not([readonly]):enabled';
const decimalPattern = /^[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)$/;
// Keep the same accepted surrounding whitespace as the PHP decimal validator.
const decimalWhitespace = /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g;
const zeroAmountPattern = /^[+-]?(?:0+(?:\.0+)?|\.0+)$/;
const currencyCatalogs = new WeakMap();
const moneyFormatters = new Map();
const controlIds = new WeakMap();
const resultTimers = new WeakMap();
const gridHistories = new WeakMap();
const historyIcons = { add: 'plus-alt2', duplicate: 'admin-page', remove: 'no-alt' };
const pendingErrorSummaries = new WeakSet();
const pendingFileGrids = new WeakSet();
let nextControlId = 0;

// Older implementations convert strings to floating point before formatting.
const exactCurrencyFormatting = typeof Intl !== 'undefined' &&
    new Intl.NumberFormat('en-US', { useGrouping: false }).format('9007199254740993') === '9007199254740993';

function gridElements(grid) {
    if (grid.closest('.tr-repeater-group-template')) {
        return null;
    }
    const rows = Array.from(grid.querySelectorAll('.tr-data-grid-row'));
    const cell = rows[0]?.querySelector('.tr-data-grid-value');
    const filePayload = grid.querySelector(filePayloadSelector);
    const field = filePayload
        ? filePayload.name.match(/^(.+)\[_tr_data_grid_payload\]$/)
        : cell?.name.match(/^(.+)(?:\[columns\]|\[rows\]\[\d+\])\[\]$/);

    // Repeater templates use data-tr-name until TypeRocket assigns a row name.
    if (!field) {
        return null;
    }

    const headerRow = grid.dataset.trGridHeaderRow === 'true';
    const headerColumn = grid.dataset.trGridHeaderColumn === 'true';
    const structureLocked = grid.dataset.trGridStructureLocked === 'true';
    const firstMovable = {
        rows: headerRow && (grid.dataset.trGridReadOnlyHeaderRow === 'true' || grid.dataset.trGridLockHeaderRow === 'true') ? 1 : 0,
        columns: headerColumn && grid.dataset.trGridReadOnlyHeaderColumn === 'true' ? 1 : 0,
    };

    return {
        columns: Array.from(grid.querySelectorAll('.tr-data-grid-column')),
        rows,
        name: field[1],
        filePayload,
        disabled: cell.disabled,
        locked: grid.dataset.trGridLocked === 'true' || cell.disabled,
        structureLocked,
        headerRow,
        headerColumn,
        firstMovable,
        allowAdd: {
            rows: !structureLocked && grid.dataset.trGridAllowAddRows !== 'false',
            columns: !structureLocked && grid.dataset.trGridAllowAddColumns !== 'false',
        },
        allowRemove: {
            rows: !structureLocked && grid.dataset.trGridAllowRemoveRows !== 'false',
            columns: !structureLocked && grid.dataset.trGridAllowRemoveColumns !== 'false',
        },
        showIndex: {
            rows: grid.dataset.trGridShowRowIndex !== 'false',
            columns: grid.dataset.trGridShowColumnIndex !== 'false',
        },
    };
}

function columnLetter(index) {
    let letters = '';
    for (let position = index + 1; position > 0; position = Math.floor((position - 1) / 26)) {
        letters = String.fromCharCode(65 + (position - 1) % 26) + letters;
    }
    return letters;
}

function updateButtons(container, locked, unavailable = {}) {
    for (const button of container.querySelectorAll('[data-tr-grid-action]')) {
        button.disabled = locked || !!unavailable[button.dataset.trGridAction];
    }
}

function identifyControl(element) {
    if (!controlIds.has(element)) {
        controlIds.set(element, 'tr-data-grid-ui-' + ++nextControlId);
    }
    element.id = controlIds.get(element);
    return element.id;
}

function updateControls(container, coordinate, label, disabled, movable, hasFollowingItem) {
    const handle = container.querySelector(dragSelector);
    const toggle = container.querySelector(toggleSelector);
    const panel = toggle.nextElementSibling;
    if (!controlIds.has(panel)) {
        // Repeater and grid insertion copy markup. Each new panel needs its own ID and closed state.
        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', identifyControl(panel));
    }
    panel.setAttribute('aria-label', label);
    panel.querySelector('.tr-data-grid-menu-title').textContent = label;
    handle.textContent = coordinate;
    handle.dataset.trGridMovable = String(!disabled && movable);
    toggle.closest('th').setAttribute('aria-label', coordinate);
    toggle.setAttribute('aria-label', label);
    toggle.title = label;
    toggle.disabled = disabled;
    container.querySelector('[data-tr-grid-insert]').hidden = disabled || !hasFollowingItem;
}

function updateCellRole(cell, role) {
    if (role) {
        cell.setAttribute('role', role);
    } else {
        cell.removeAttribute('role');
    }
}

function columnTypes(grid, elements) {
    const { columns, name, disabled, filePayload } = elements;
    const selectors = columns.map((column) => column.querySelector(columnTypeSelector));
    const types = selectors.map((select) => select.value);
    const schema = grid.querySelector('.tr-data-grid-schema');
    const submitTypes = !filePayload && !disabled && (grid.dataset.trGridTyped === 'true' || types.some((type) => type !== 'text'));
    const submitSchema = submitTypes && grid.dataset.trGridValidateOnSave === 'true';

    for (const select of selectors) {
        select.disabled = disabled;
        if (submitTypes) {
            select.name = name + '[column_types][]';
        } else {
            select.removeAttribute('name');
        }
    }
    schema.disabled = !submitSchema;
    if (submitSchema) {
        schema.name = name + '[_tr_data_grid]';
    } else {
        schema.removeAttribute('name');
    }
    return types;
}

function currencyPrecision(grid, currency) {
    if (!currencyCatalogs.has(grid)) {
        currencyCatalogs.set(grid, JSON.parse(grid.dataset.trGridCurrencies || '{}'));
    }
    return currencyCatalogs.get(grid)[currency];
}

function formatMoney(value, currency, digits) {
    if (exactCurrencyFormatting) {
        const locale = document.documentElement.lang || undefined;
        const key = JSON.stringify([locale, currency, digits]);
        try {
            if (!moneyFormatters.has(key)) {
                moneyFormatters.set(key, new Intl.NumberFormat(locale, {
                    style: 'currency',
                    currency,
                    minimumFractionDigits: digits,
                    maximumFractionDigits: digits,
                }));
            }
            return moneyFormatters.get(key).format(value);
        } catch {
            // Keep the original amount available if the browser cannot format the locale or currency.
        }
    }
    return currency + ' ' + value;
}

function updateTypedCell(input, grid) {
    const type = input.dataset.trGridValueType || 'text';
    const currency = type.startsWith('money:') ? type.slice(6) : '';
    const value = input.value.replace(decimalWhitespace, '');
    const display = input.nextElementSibling;
    const feedback = display.nextElementSibling;
    const digits = currency ? currencyPrecision(grid, currency) : undefined;
    let error = '';

    if (type !== 'text' && value !== '') {
        if (currency && digits === undefined) {
            error = __('Choose a supported currency for this column.', 'typerocket-domain');
        } else if (!decimalPattern.test(value)) {
            error = __('Enter a number such as 12 or 12.5.', 'typerocket-domain');
        } else if (currency && (value.split('.')[1]?.length || 0) > digits) {
            /* translators: %1$s is a currency code, %2$d is its maximum number of decimal places. */
            error = sprintf(__('Enter a %1$s amount with at most %2$d decimal places.', 'typerocket-domain'), currency, digits);
        }
    }

    const hidden = input.type === 'hidden';
    const validate = !hidden && !input.readOnly && !input.disabled;
    input.setCustomValidity(validate ? error : '');
    if (validate && error) {
        feedback.textContent = error;
        feedback.hidden = false;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', identifyControl(feedback));
    } else {
        input.removeAttribute('aria-invalid');
        if (feedback.id && input.getAttribute('aria-describedby') === feedback.id) {
            input.removeAttribute('aria-describedby');
        }
        feedback.removeAttribute('id');
        feedback.hidden = true;
        feedback.textContent = '';
    }
    const formatted = currency && value && !error ? formatMoney(zeroAmountPattern.test(value) ? '0' : value, currency, digits) : '';
    display.hidden = hidden || !formatted;
    display.textContent = display.hidden ? '' : formatted;
    input.classList.toggle('tr-data-grid-money-formatted', !display.hidden);
    if (hidden) {
        const cell = input.parentElement;
        let staticValue = cell.querySelector('.tr-data-grid-read-only-value');
        if (!staticValue) {
            staticValue = document.createElement('span');
            staticValue.className = 'tr-data-grid-read-only-value';
            cell.append(staticValue);
        }
        staticValue.textContent = formatted || input.value;
    }
    const sizer = feedback.nextElementSibling;
    if (sizer?.classList.contains('tr-data-grid-wrap-sizer')) {
        sizer.firstElementChild.textContent = input.value;
        sizer.lastElementChild.textContent = display.textContent;
    }
}

function updateErrorSummary(grid) {
    if (pendingErrorSummaries.has(grid)) {
        return;
    }
    pendingErrorSummaries.add(grid);
    // Spreadsheet paste can trigger several cell input events in the same turn.
    queueMicrotask(() => {
        pendingErrorSummaries.delete(grid);
        const summary = grid.querySelector('.tr-data-grid-error-summary');
        const count = grid.querySelectorAll('.tr-data-grid-value[aria-invalid="true"]').length;
        /* translators: %d is the number of cells with validation errors. */
        const message = count ? sprintf(_n('%d cell has an error.', '%d cells have errors.', count, 'typerocket-domain'), count) : '';
        if (summary && summary.textContent !== message) {
            summary.textContent = message;
        }
    });
}

function replaceCellControl(control, type) {
    const cell = control.parentElement;
    const replacement = document.createElement(type === 'textarea' ? 'textarea' : 'input');
    for (const { name, value } of control.attributes) {
        if (name !== 'type' && name !== 'value' && name !== 'rows' && name !== 'readonly') {
            replacement.setAttribute(name, value);
        }
    }
    if (type === 'textarea') {
        replacement.rows = 1;
        // Size the cell to both its edit value and its formatted display, without adding form fields.
        const sizer = document.createElement('span');
        sizer.className = 'tr-data-grid-wrap-sizer';
        sizer.setAttribute('aria-hidden', 'true');
        sizer.append(document.createElement('span'), document.createElement('span'));
        cell.append(sizer);
    } else {
        replacement.type = type;
        cell.querySelector('.tr-data-grid-wrap-sizer')?.remove();
    }
    replacement.defaultValue = control.defaultValue.replace(/[\r\n]/g, '');
    replacement.value = control.value;
    control.replaceWith(replacement);
    return replacement;
}

function toggleWrap(grid, button) {
    const wrap = button.getAttribute('aria-pressed') === 'false';
    for (const control of grid.querySelectorAll('.tr-data-grid-value:not([type="hidden"])')) {
        replaceCellControl(control, wrap ? 'textarea' : 'text');
    }
    grid.classList.toggle('tr-data-grid-wrapped', wrap);
    button.setAttribute('aria-pressed', String(wrap));
    refreshGrid(grid);
}

/**
 * Show the current CSV dimensions and associate each count with its add button.
 * @param {HTMLElement} grid File-backed grid supplying the configured limits.
 * @param {HTMLElement} toolbar The add controls and their count labels.
 * @param {{rows: HTMLElement[], columns: HTMLElement[]}} elements Displayed rows and columns.
 */
function updateGridUsage(grid, toolbar, elements) {
    const limits = gridFileLimits(grid);
    for (const usage of toolbar.querySelectorAll('[data-tr-grid-usage]')) {
        const axis = usage.dataset.trGridUsage;
        const limit = limits[axis];
        /* translators: %1$d is the number of rows or columns used, %2$d is the limit. */
        const label = axis === 'rows'
            ? _n('%1$d of %2$d row', '%1$d of %2$d rows', limit, 'typerocket-domain')
            : _n('%1$d of %2$d column', '%1$d of %2$d columns', limit, 'typerocket-domain');
        const count = sprintf(label, elements[axis].length, limit);
        if (usage.textContent !== count) {
            usage.textContent = count;
        }
        if (!controlIds.has(usage)) {
            usage.parentElement.querySelector('[data-tr-grid-action]').setAttribute('aria-describedby', identifyControl(usage));
        }
    }
}

function refreshGrid(grid) {
    const elements = gridElements(grid);
    if (!elements) {
        return false;
    }

    const {
        columns, rows, name, filePayload, locked, structureLocked, headerRow, headerColumn, firstMovable, allowAdd, allowRemove, showIndex,
    } = elements;
    const types = columnTypes(grid, elements);
    const letters = columns.map((_, index) => columnLetter(index));
    const headingLabel = grid.dataset.trGridHeadingLabel;
    const valueLabel = grid.dataset.trGridValueLabel;
    const rtl = getComputedStyle(grid).direction === 'rtl';
    const editableType = grid.classList.contains('tr-data-grid-wrapped') ? 'textarea' : 'text';
    const toolbar = grid.querySelector('.tr-data-grid-toolbar');
    updateButtons(toolbar, locked, {
        'add-row': !allowAdd.rows,
        'add-column': !allowAdd.columns,
    });

    columns.forEach((column, index) => {
        const letter = letters[index];
        const pinned = index < firstMovable.columns;
        const atAxisStart = index <= firstMovable.columns;
        const atAxisEnd = index === columns.length - 1;
        const columnMenuDisabled = locked || !showIndex.columns;
        const movable = !structureLocked && !pinned && columns.length > firstMovable.columns + 1;
        updateControls(column, letter, sprintf(grid.dataset.trGridColumnActionsLabel, letter), columnMenuDisabled,
            movable, allowAdd.columns && !atAxisEnd);
        updateButtons(column, columnMenuDisabled || structureLocked, {
            'column-left': pinned || (rtl ? atAxisEnd : atAxisStart),
            'column-right': pinned || (rtl ? atAxisStart : atAxisEnd),
            'insert-column-before': pinned || !allowAdd.columns,
            'insert-column-after': !allowAdd.columns,
            'duplicate-column': pinned || !allowAdd.columns,
            'remove-column': pinned || !allowRemove.columns || columns.length === 1,
        });
    });

    rows.forEach((row, rowIndex) => {
        const number = rowIndex + 1;
        const first = rowIndex === 0;
        const isColumnHeader = headerRow && first;
        const pinned = rowIndex < firstMovable.rows;
        const movable = !structureLocked && !pinned && rows.length > firstMovable.rows + 1;
        // The first visible row uses the original columns key, even after moving rows.
        const rowName = first ? name + '[columns][]' : name + '[rows][' + (rowIndex - 1) + '][]';
        row.querySelectorAll('.tr-data-grid-value').forEach((control, columnIndex) => {
            const letter = letters[columnIndex];
            let label = isColumnHeader ? sprintf(headingLabel, letter) : sprintf(valueLabel, number, letter);
            const role = isColumnHeader ? 'columnheader' : (headerColumn && columnIndex === 0 ? 'rowheader' : null);
            const type = isColumnHeader || columnIndex < firstMovable.columns ? 'text' : types[columnIndex];
            const readOnly = !control.disabled && (locked || pinned || columnIndex < firstMovable.columns);
            const controlType = readOnly ? 'hidden' : editableType;
            const input = control.type === controlType ? control : replaceCellControl(control, controlType);
            if (type.startsWith('money:')) {
                /* translators: %1$s is the cell label, %2$s is the currency code. */
                label = sprintf(__('%1$s, %2$s amount', 'typerocket-domain'), label, type.slice(6));
            }
            if (filePayload) {
                input.removeAttribute('name');
            } else {
                input.name = rowName;
            }
            input.classList.toggle('tr-data-grid-heading', first);
            updateCellRole(input.parentElement, role);
            input.dataset.trGridValueType = type;
            if (readOnly) {
                input.removeAttribute('aria-label');
            } else {
                input.setAttribute('aria-label', label);
                input.parentElement.querySelector('.tr-data-grid-read-only-value')?.remove();
            }
            if (readOnly || type === 'text') {
                input.removeAttribute('inputmode');
            } else {
                input.inputMode = 'decimal';
            }
            updateTypedCell(input, grid);
        });
        const rowMenuDisabled = locked || !showIndex.rows || (!allowAdd.rows && !movable);
        updateControls(row, number, sprintf(grid.dataset.trGridRowActionsLabel, number), rowMenuDisabled,
            movable, allowAdd.rows && rowIndex < rows.length - 1);
        updateButtons(row, rowMenuDisabled, {
            'row-up': rowIndex <= firstMovable.rows,
            'row-down': pinned || rowIndex === rows.length - 1,
            'insert-row-before': pinned || !allowAdd.rows,
            'insert-row-after': !allowAdd.rows,
            'duplicate-row': pinned || !allowAdd.rows || firstMovable.columns === columns.length,
            'remove-row': pinned || !allowRemove.rows || rows.length <= 2,
        });
    });
    if (filePayload) {
        updateGridUsage(grid, toolbar, elements);
        filePayload.disabled = elements.disabled;
        syncFileGrid(grid, elements, types);
    }
    updateErrorSummary(grid);
    return true;
}

/**
 * Serialize the current grid values into a single hidden form input for CSV storage.
 *
 * @param {HTMLElement} grid File-backed grid to serialize.
 * @param {ReturnType<typeof gridElements>} [elements] Current grid controls when already available.
 * @param {string[]|null} [types] Current column types when already available.
 * @returns {void}
 */
function syncFileGrid(grid, elements = gridElements(grid), types = null) {
    if (!elements?.filePayload || elements.disabled) {
        return;
    }
    const [columns, ...rows] = elements.rows.map((row) =>
        Array.from(row.querySelectorAll('.tr-data-grid-value'), (input) => input.value));
    const snapshot = { columns, rows };
    types ??= elements.columns.map((column) => column.querySelector(columnTypeSelector).value);
    if (grid.dataset.trGridTyped === 'true' || types.some((type) => type !== 'text')) {
        snapshot.column_types = types;
    }
    elements.filePayload.value = JSON.stringify(snapshot);
}

/**
 * Coalesce edits to one JSON serialization per grid in the next microtask.
 *
 * @param {HTMLElement} grid File-backed grid with edited values.
 * @returns {void}
 */
function queueFileGridSync(grid) {
    if (pendingFileGrids.has(grid)) {
        return;
    }
    pendingFileGrids.add(grid);
    queueMicrotask(() => {
        pendingFileGrids.delete(grid);
        syncFileGrid(grid);
    });
}

/**
 * Check the dimensions of an import, restored revision, or pending grid edit.
 *
 * @param {HTMLElement} grid Grid supplying the dimension limits.
 * @param {number} height Total displayed rows, including the first row.
 * @param {number} width Number of columns in the widest row.
 * @returns {boolean} Whether both dimension limits are met.
 */
function fitsFileGrid(grid, height, width) {
    const limits = gridFileLimits(grid);
    return width <= limits.columns && height <= limits.rows;
}

/**
 * Validate a candidate against the editor's size, header and layout rules and pad it to a rectangular grid.
 *
 * @param {HTMLElement} grid Grid receiving the values.
 * @param {unknown} value Parsed import or revision values.
 * @param {boolean} [useProvidedTypes] Whether to use the column types from a revision or staged preview.
 * @returns {{snapshot: import('./data-grid-csv.js').GridFileSnapshot}|{error: string}} Validated values or a message for the editor.
 */
function prepareFileGrid(grid, value, useProvidedTypes = false) {
    const elements = gridElements(grid);
    if (!elements || elements.locked) {
        return { error: __('This grid is read-only.', 'typerocket-domain') };
    }
    if (!Array.isArray(value?.columns) || !Array.isArray(value.rows) || !value.columns.length) {
        return { error: __('No grid values could be read.', 'typerocket-domain') };
    }
    const inputRows = [value.columns, ...value.rows];
    if (inputRows.some((row) => !Array.isArray(row) || row.some((cell) =>
        (typeof cell !== 'string' && !Number.isSafeInteger(cell)) || /[\r\n\0]/.test(String(cell))))) {
        return { error: __('The grid needs single-line text or number values in every cell.', 'typerocket-domain') };
    }
    const width = inputRows.reduce((max, row) => Math.max(max, row.length), 0);
    const height = Math.max(inputRows.length, 2);
    if (!fitsFileGrid(grid, height, width)) {
        return { error: __('The grid exceeds the configured size limits.', 'typerocket-domain') };
    }
    if ((width > elements.columns.length && !elements.allowAdd.columns) ||
        (width < elements.columns.length && !elements.allowRemove.columns) ||
        (height > elements.rows.length && !elements.allowAdd.rows) ||
        (height < elements.rows.length && !elements.allowRemove.rows)) {
        return { error: __('The file dimensions conflict with the grid’s row or column restrictions.', 'typerocket-domain') };
    }
    const currentCells = (row) => elements.rows[row]?.querySelectorAll('.tr-data-grid-value');
    for (let row = 0; row < height; row++) {
        const pinnedRow = row < elements.firstMovable.rows;
        if (!pinnedRow && !elements.firstMovable.columns) {
            continue;
        }
        const cells = currentCells(row);
        for (let column = 0; column < (pinnedRow ? width : 1); column++) {
            if (String(inputRows[row]?.[column] ?? '') !== (cells?.[column]?.value ?? '')) {
                return { error: __('The file contains different values in a read-only header.', 'typerocket-domain') };
            }
        }
    }
    const [columns, ...rows] = Array.from({ length: height }, (_, row) =>
        Array.from({ length: width }, (_, column) => String(inputRows[row]?.[column] ?? '')));
    const snapshot = { columns, rows };
    if (useProvidedTypes && Object.hasOwn(value, 'column_types')) {
        const typeControl = elements.columns[0].querySelector(columnTypeSelector);
        if (!Array.isArray(value.column_types) || value.column_types.length !== width ||
            value.column_types.some((type) => !Array.from(typeControl.options).some((option) => option.value === type))) {
            return { error: __('The revision uses an unsupported column type or currency.', 'typerocket-domain') };
        }
        snapshot.column_types = [...value.column_types];
    } else if (!useProvidedTypes && grid.dataset.trGridTyped === 'true') {
        snapshot.column_types = Array.from({ length: width }, (_, index) =>
            elements.columns[index]?.querySelector(columnTypeSelector).value ?? 'text');
    }
    if (elements.filePayload && new TextEncoder().encode(JSON.stringify(snapshot)).length > gridFileLimits(grid).bytes) {
        return { error: __('The grid exceeds the configured file size limit.', 'typerocket-domain') };
    }
    return { snapshot };
}

/**
 * Revalidate and replace all editor values, reset the grid history, and refresh the form controls.
 *
 * @param {HTMLElement} grid Grid to update.
 * @param {import('./data-grid-csv.js').GridFileSnapshot} snapshot Staged values from the dialog preview.
 * @param {string} message Announcement to show after applying the change.
 * @returns {string|null} A message if the change is invalid, or null on success.
 */
function applyFileGrid(grid, snapshot, message) {
    const result = prepareFileGrid(grid, snapshot, true);
    if (result.error) {
        return result.error;
    }
    const { columns, rows } = result.snapshot;
    const elements = gridElements(grid);
    while (elements.columns.length > columns.length) {
        detachBand(elements, 'columns', elements.columns.length - 1);
    }
    while (elements.columns.length < columns.length) {
        addColumn(elements.columns, elements.rows);
    }
    while (elements.rows.length > rows.length + 1) {
        detachBand(elements, 'rows', elements.rows.length - 1);
    }
    while (elements.rows.length < rows.length + 1) {
        addRow(elements);
    }
    for (const [index, column] of elements.columns.entries()) {
        column.querySelector(columnTypeSelector).value = result.snapshot.column_types?.[index] ?? 'text';
    }
    const inputRows = [columns, ...rows];
    for (const [rowIndex, row] of elements.rows.entries()) {
        row.querySelectorAll('.tr-data-grid-value').forEach((input, column) => {
            input.value = inputRows[rowIndex][column];
        });
    }
    if (result.snapshot.column_types) {
        grid.dataset.trGridTyped = 'true';
    } else {
        delete grid.dataset.trGridTyped;
    }
    refreshGrid(grid);
    initializeGridHistory(grid);
    clearGridResult(grid);
    announceGridChange(grid, message, true);
    const control = elements.filePayload ?? grid.querySelector(editableCellSelector);
    control?.dispatchEvent(new Event('change', { bubbles: true }));
    return null;
}

function blankClone(element) {
    const clone = element.cloneNode(true);
    clone.querySelectorAll('.tr-data-grid-value').forEach((input) => {
        input.defaultValue = '';
        input.value = '';
    });
    return clone;
}

function addRow({ rows, firstMovable }, index = rows.length) {
    const row = blankClone(rows[firstMovable.rows]);
    rows[0].parentElement.insertBefore(row, rows[index] ?? null);
    rows.splice(index, 0, row);
}

function addColumn(columns, rows, index = columns.length) {
    const column = blankClone(columns[0]);
    column.querySelector(columnTypeSelector).value = 'text';
    columns[0].parentElement.insertBefore(column, columns[index] ?? null);
    columns.splice(index, 0, column);
    for (const row of rows) {
        const cells = row.querySelectorAll('.tr-data-grid-cell');
        row.insertBefore(blankClone(cells[0]), cells[index] ?? null);
    }
}

function announceGridChange(grid, message, visible = false) {
    const status = grid.querySelector('.tr-data-grid-status');
    // Keep the live region available while routine feedback stays out of the toolbar layout.
    status.parentElement.classList.toggle('tr-sr-only', !visible);
    status.textContent = message;
}

function gridBand({ columns, rows }, axis, index) {
    // Each body row starts with its numbered header.
    return axis === 'rows' ? [rows[index]] : [columns[index], ...rows.map((row) => row.cells[index + 1])];
}

function detachBand(elements, axis, index) {
    const band = gridBand(elements, axis, index);
    band.forEach((node) => node.remove());
    elements[axis].splice(index, 1);
    return band;
}

function restoreBand(elements, axis, index, band) {
    const items = elements[axis];
    items[0].parentElement.insertBefore(band[0], items[index] ?? null);
    items.splice(index, 0, band[0]);
    if (axis === 'columns') {
        elements.rows.forEach((row, rowIndex) => {
            row.insertBefore(band[rowIndex + 1], row.cells[index + 1] ?? null);
        });
    }
}

function clearGridResult(grid) {
    clearTimeout(resultTimers.get(grid));
    resultTimers.delete(grid);
    for (const element of grid.querySelectorAll('.tr-data-grid-result-row, .tr-data-grid-result-column')) {
        element.classList.remove('tr-data-grid-result-row', 'tr-data-grid-result-column');
    }
}

function showGridResult(grid, elements, positions, message, visible = false) {
    clearGridResult(grid);
    for (const [axis, index] of positions) {
        const marker = axis === 'rows' ? 'tr-data-grid-result-row' : 'tr-data-grid-result-column';
        for (const element of gridBand(elements, axis, index)) {
            element.classList.add(marker);
        }
    }
    resultTimers.set(grid, setTimeout(() => clearGridResult(grid), 1800));
    announceGridChange(grid, message, visible);
}

function addedGridItems(axis, first, last = first) {
    if (axis === 'columns') {
        return first === last
            /* translators: %s is the added column letter. */
            ? sprintf(__('Column %s added.', 'typerocket-domain'), columnLetter(first))
            /* translators: %1$s and %2$s are the first and last added column letters. */
            : sprintf(__('Columns %1$s through %2$s added.', 'typerocket-domain'), columnLetter(first), columnLetter(last));
    }
    return first === last
        /* translators: %d is the added row number. */
        ? sprintf(__('Row %d added.', 'typerocket-domain'), first + 1)
        /* translators: %1$d and %2$d are the first and last added row numbers. */
        : sprintf(__('Rows %1$d through %2$d added.', 'typerocket-domain'), first + 1, last + 1);
}

function updateHistoryPointButton(button, current) {
    button.disabled = current;
    button.parentElement?.classList.toggle('tr-data-grid-history-current', current);
    if (current) {
        button.setAttribute('aria-current', 'step');
        button.removeAttribute('aria-label');
        button.textContent = __('Current point', 'typerocket-domain');
    } else {
        button.removeAttribute('aria-current');
        const label = button.dataset.trGridHistoryTarget === 'initial'
            ? __('Restore initial state', 'typerocket-domain')
            /* translators: %s is the selected grid history entry. */
            : sprintf(__('Restore the point after %s', 'typerocket-domain'), button.dataset.trGridHistoryLabel);
        button.setAttribute('aria-label', label);
        button.textContent = __('Restore point', 'typerocket-domain');
    }
}

function updateHistoryControls(history) {
    const { undoButton, redoButton, openButton, undo, redo, entries } = history;
    undoButton.disabled = undo.length === 0;
    redoButton.disabled = redo.length === 0;
    openButton.hidden = entries.size === 1;
    const current = (undo[undo.length - 1] ?? entries.get('initial')).button;
    if (history.currentButton !== current) {
        if (history.currentButton) {
            updateHistoryPointButton(history.currentButton, false);
        }
        updateHistoryPointButton(current, true);
        history.currentButton = current;
    }
}

function appendHistoryPoint(history, id, message, parent, changes) {
    const item = document.createElement('li');
    const row = document.createElement('div');
    const description = document.createElement('span');
    const icon = document.createElement('span');
    const label = document.createElement('span');
    const time = document.createElement('time');
    const button = document.createElement('button');
    const recordedAt = new Date();

    item.className = 'tr-data-grid-history-entry';
    row.className = 'tr-data-grid-history-entry-row';
    description.className = 'tr-data-grid-history-entry-label';
    const change = changes[0];
    icon.className = 'dashicons dashicons-' + (change?.icon ?? historyIcons[change?.action] ?? 'backup');
    icon.setAttribute('aria-hidden', 'true');
    label.className = 'tr-data-grid-history-label';
    label.textContent = message;
    time.className = 'tr-data-grid-history-time';
    time.dateTime = recordedAt.toISOString();
    time.textContent = recordedAt.toLocaleString(document.documentElement.lang || undefined, {
        dateStyle: 'medium',
        timeStyle: 'medium',
    });
    row.title = time.textContent;

    button.className = 'button button-compact tr-field-button tr-data-grid-history-restore';
    button.type = 'button';
    button.dataset.trGridHistoryTarget = id;
    button.dataset.trGridHistoryLabel = message;
    button.setAttribute('aria-describedby', identifyControl(time));
    updateHistoryPointButton(button, false);
    description.append(icon, label);
    row.append(description, time, button);
    item.append(row);
    history.list.append(item);
    const entry = { changes, message, parent, button, label };
    history.entries.set(id, entry);
    return entry;
}

function initializeGridHistory(grid) {
    const undoButton = grid.querySelector('[data-tr-grid-history-action="undo"]');
    const redoButton = grid.querySelector('[data-tr-grid-history-action="redo"]');
    const openButton = grid.querySelector('[data-tr-grid-history-open]');
    const list = grid.querySelector('.tr-data-grid-history-list');
    if (!undoButton || !redoButton || !openButton || !list) {
        return;
    }
    list.replaceChildren();
    const history = { undoButton, redoButton, openButton, list, undo: [], redo: [], entries: new Map() };
    appendHistoryPoint(history, 'initial', __('Initial state', 'typerocket-domain'), null, []);
    gridHistories.set(grid, history);
    updateHistoryControls(history);
}

function recordGridChange(grid, changes, message) {
    const history = gridHistories.get(grid);
    if (!history) {
        return;
    }
    const parent = history.undo[history.undo.length - 1] ?? history.entries.get('initial');
    const entry = appendHistoryPoint(history, String(history.entries.size), message, parent, changes);
    history.undo.push(entry);
    history.redo.length = 0;
    updateHistoryControls(history);
}

function additionUndoBlocker(hasValues, hasCustomType) {
    if (hasValues) {
        return __('Clear the added cells before undoing this grid change.', 'typerocket-domain');
    }
    if (hasCustomType) {
        return __('Reset the added column type to Text before undoing this grid change.', 'typerocket-domain');
    }
    return '';
}

function hasCustomColumnType(column) {
    return column.querySelector(columnTypeSelector).value !== 'text';
}

function occupiedCells(band) {
    return Array.from(band.querySelectorAll('.tr-data-grid-value'), (control) => control.value !== '');
}

function bandUndoBlocker(elements, { axis, index, count }) {
    for (let offset = 0; offset < count; offset++) {
        const band = gridBand(elements, axis, index + offset);
        const blocker = additionUndoBlocker(band.some((node) => occupiedCells(node).includes(true)),
            axis === 'columns' && hasCustomColumnType(band[0]));
        if (blocker) {
            return blocker;
        }
    }
    return '';
}

function moveListItem(items, from, to) {
    items.splice(to, 0, items.splice(from, 1)[0]);
}

function jumpUndoBlocker(elements, entries) {
    const changes = entries.flatMap((entry) => entry.changes.slice().reverse());
    if (!changes.some((change) => change.action === 'add')) {
        return '';
    }
    // Simulate with occupancy flags, leaving all live cells and detached bands alone until the jump is safe.
    const rows = elements.rows.map(occupiedCells);
    const types = elements.columns.map(hasCustomColumnType);
    for (const { axis, action, index, count, band, from, to } of changes) {
        const isRow = axis === 'rows';
        if (action === 'move') {
            if (isRow) {
                moveListItem(rows, to, from);
            } else {
                moveListItem(types, to, from);
                rows.forEach((row) => moveListItem(row, to, from));
            }
        } else if (action === 'remove') {
            if (isRow) {
                rows.splice(index, 0, occupiedCells(band[0]));
            } else {
                types.splice(index, 0, hasCustomColumnType(band[0]));
                rows.forEach((row, rowIndex) => row.splice(index, 0, occupiedCells(band[rowIndex + 1])[0]));
            }
        } else if (isRow) {
            const blocker = action === 'add'
                ? additionUndoBlocker(rows.slice(index, index + count).some((row) => row.includes(true)), false)
                : '';
            if (blocker) {
                return blocker;
            }
            rows.splice(index, count);
        } else {
            const end = index + count;
            const blocker = action === 'add'
                ? additionUndoBlocker(rows.some((row) => row.slice(index, end).includes(true)), types.slice(index, end).includes(true))
                : '';
            if (blocker) {
                return blocker;
            }
            types.splice(index, count);
            rows.forEach((row) => row.splice(index, count));
        }
    }
    return '';
}

function replayGridChange(elements, change, undo, positions) {
    const { action, axis, index, count } = change;
    if (action === 'move') {
        const from = undo ? change.to : change.from;
        const to = undo ? change.from : change.to;
        moveBand(elements, axis, from, to);
        positions.push([axis, to]);
        return;
    }
    if (action === 'remove' || action === 'duplicate') {
        // Keep the live controls only while detached, including edits made after restoring a band.
        const restoring = action === 'remove' ? undo : !undo;
        if (restoring) {
            restoreBand(elements, axis, index, change.band);
            change.band = null;
            positions.push([axis, index]);
        } else {
            change.band = detachBand(elements, axis, index);
        }
        return;
    }
    for (let offset = 0; offset < count; offset++) {
        const destination = index + offset;
        if (undo) {
            detachBand(elements, axis, index);
        } else {
            if (axis === 'rows') {
                addRow(elements, destination);
            } else {
                addColumn(elements.columns, elements.rows, destination);
            }
            positions.push([axis, destination]);
        }
    }
}

function applyHistoryPoint(elements, entry, undo) {
    const changes = undo ? entry.changes.slice().reverse() : entry.changes;
    const positions = [];
    for (const change of changes) {
        replayGridChange(elements, change, undo, positions);
    }
    entry.label.textContent = undo
        /* translators: %s is the original grid change description. */
        ? sprintf(__('“%s” was undone.', 'typerocket-domain'), entry.message)
        : entry.message;
    return positions;
}

function planGridHistoryJump(history, target) {
    const entry = history?.entries.get(target);
    if (!entry) {
        return null;
    }

    // Rewind to the shared ancestor, then replay the chosen branch.
    const path = [];
    for (let point = entry; point.parent; point = point.parent) {
        path.push(point);
    }
    path.reverse();
    const current = history.undo;
    let shared = 0;
    while (shared < path.length && current[shared] === path[shared]) {
        shared++;
    }
    return { entry, path, backward: current.slice(shared).reverse(), forward: path.slice(shared) };
}

function describeGridHistoryJump(grid, target) {
    const plan = planGridHistoryJump(gridHistories.get(grid), target);
    if (!plan) {
        return '';
    }
    const undoCount = plan.backward.length;
    const replayCount = plan.forward.length;
    const impact = [];
    if (undoCount) {
        /* translators: %d is the number of later grid changes that will be undone. */
        impact.push(sprintf(_n('Undo %d later change.', 'Undo %d later changes.', undoCount, 'typerocket-domain'), undoCount));
    }
    if (replayCount) {
        /* translators: %d is the number of grid changes that will be replayed. */
        impact.push(sprintf(_n('Replay %d change.', 'Replay %d changes.', replayCount, 'typerocket-domain'), replayCount));
    }
    return impact.join(' ');
}

function jumpGridHistory(grid, target) {
    const history = gridHistories.get(grid);
    const plan = planGridHistoryJump(history, target);
    const elements = gridElements(grid);
    if (!plan || !elements || elements.locked || elements.structureLocked) {
        return __('This point in the grid history is unavailable.', 'typerocket-domain');
    }
    const { entry, path, backward, forward } = plan;
    const blocker = jumpUndoBlocker(elements, backward);
    if (blocker) {
        return blocker;
    }
    for (const point of backward) {
        applyHistoryPoint(elements, point, true);
    }
    for (const point of forward) {
        applyHistoryPoint(elements, point, false);
    }
    // Keep the redo path when jumping within the selected branch. Other branches remain in the timeline.
    const branch = history.undo.concat(history.redo.slice().reverse());
    history.undo = path;
    history.redo = path.length === 0 || branch[path.length - 1] === entry
        ? branch.slice(path.length).reverse()
        : [];
    refreshGrid(grid);
    updateHistoryControls(history);
    clearGridResult(grid);
    const message = entry.parent
        /* translators: %s is the original grid change description. */
        ? sprintf(__('Returned to “%s”', 'typerocket-domain'), entry.message)
        : __('Returned to the initial grid structure.', 'typerocket-domain');
    announceGridChange(grid, message);
    return '';
}

function replayGridHistory(grid, button) {
    const history = gridHistories.get(grid);
    const elements = gridElements(grid);
    if (!history || !elements || elements.locked || elements.structureLocked) {
        return;
    }
    const undo = button.dataset.trGridHistoryAction === 'undo';
    const source = undo ? history.undo : history.redo;
    const target = undo ? history.redo : history.undo;
    const entry = source[source.length - 1];
    if (!entry) {
        return;
    }
    if (undo) {
        // Check the whole batch before changing either axis of a pasted grid expansion.
        for (const change of entry.changes) {
            const blocker = change.action === 'add' ? bandUndoBlocker(elements, change) : '';
            if (blocker) {
                announceGridChange(grid, blocker, true);
                return;
            }
        }
    }
    const positions = applyHistoryPoint(elements, entry, undo);
    target.push(source.pop());
    refreshGrid(grid);
    const hadFocus = document.activeElement === button;
    updateHistoryControls(history);
    if (hadFocus && button.disabled) {
        (undo ? history.redoButton : history.undoButton).focus();
    }
    const message = undo
        /* translators: %s is the original grid change description. */
        ? sprintf(__('Undid “%s”', 'typerocket-domain'), entry.message)
        /* translators: %s is the original grid change description. */
        : sprintf(__('Redid “%s”', 'typerocket-domain'), entry.message);
    if (positions.length) {
        showGridResult(grid, elements, positions, message);
    } else {
        clearGridResult(grid);
        announceGridChange(grid, message);
    }
}

function copyBandValues(elements, axis, from, to) {
    const target = gridBand(elements, axis, to);
    gridBand(elements, axis, from).forEach((node, part) => {
        const copies = target[part].querySelectorAll('.tr-data-grid-value');
        node.querySelectorAll('.tr-data-grid-value').forEach((input, index) => {
            // New intersections with a protected header stay blank, just like an ordinary insertion.
            if (input.matches(editableCellSelector)) {
                copies[index].value = input.value;
            }
        });
    });
    if (axis === 'columns') {
        const { columns } = elements;
        const original = columns[from].querySelector(columnTypeSelector);
        const select = original.cloneNode(true);
        select.value = original.value;
        columns[to].querySelector(columnTypeSelector).replaceWith(select);
    }
}

function insertItem(grid, elements, axis, index, source = null) {
    const { columns, rows, firstMovable, allowAdd } = elements;
    if (!allowAdd[axis] || index < firstMovable[axis]) {
        return;
    }
    if (source !== null && (source < firstMovable[axis] || !elements[axis][source] ||
        (axis === 'rows' && firstMovable.columns === columns.length))) {
        return;
    }
    if (elements.filePayload && !fitsFileGrid(grid, rows.length + Number(axis === 'rows'), columns.length + Number(axis === 'columns'))) {
        announceGridChange(grid, __('The grid has reached its size limit.', 'typerocket-domain'), true);
        return;
    }
    let destination;
    if (axis === 'columns') {
        addColumn(columns, rows, index);
        destination = rows[firstMovable.rows].cells[index + 1];
    } else {
        addRow(elements, index);
        destination = rows[index];
    }
    if (source !== null) {
        copyBandValues(elements, axis, source, index);
    }
    refreshGrid(grid);
    const input = destination.querySelector(editableCellSelector);
    (input ?? elements[axis][index].querySelector(toggleSelector))?.focus();
    let message = addedGridItems(axis, index);
    if (source !== null) {
        message = axis === 'columns'
            /* translators: %1$s is the source column letter, %2$s is the duplicate's column letter. */
            ? sprintf(__('Column %1$s duplicated to column %2$s.', 'typerocket-domain'), columnLetter(source), columnLetter(index))
            /* translators: %1$d is the source row number, %2$d is the duplicate's row number. */
            : sprintf(__('Row %1$d duplicated to row %2$d.', 'typerocket-domain'), source + 1, index + 1);
    }
    recordGridChange(grid, [{ action: source === null ? 'add' : 'duplicate', axis, index, count: 1 }], message);
    showGridResult(grid, elements, [[axis, index]], message);
}

function move(element, target, from, to) {
    if (to < from) {
        target.before(element);
    } else {
        target.after(element);
    }
}

function moveBand(elements, axis, from, to) {
    const items = elements[axis];
    const item = items[from];
    move(item, items[to], from, to);
    if (axis === 'columns') {
        for (const row of elements.rows) {
            const cells = row.querySelectorAll('.tr-data-grid-cell');
            move(cells[from], cells[to], from, to);
        }
    }
    moveListItem(items, from, to);
}

function reorder(grid, elements, axis, from, to) {
    const items = elements[axis];
    const first = elements.firstMovable[axis];
    if (elements.structureLocked || from < first || to < first || from >= items.length || to >= items.length || from === to) {
        return;
    }
    moveBand(elements, axis, from, to);
    const message = axis === 'columns'
        /* translators: %1$s and %2$s are the old and new column letters. */
        ? sprintf(__('Column %1$s moved to column %2$s.', 'typerocket-domain'), columnLetter(from), columnLetter(to))
        /* translators: %1$d and %2$d are the old and new row numbers. */
        : sprintf(__('Row %1$d moved to row %2$d.', 'typerocket-domain'), from + 1, to + 1);
    let status = message;
    let direction = to > from ? 'down' : 'up';
    if (axis === 'columns') {
        const rtl = getComputedStyle(grid).direction === 'rtl';
        direction = (to > from) !== rtl ? 'right' : 'left';
        const heading = elements.headerRow
            ? elements.rows[0].cells[to + 1].querySelector('.tr-data-grid-value').value.trim()
            : '';
        if (heading) {
            /* translators: %1$s is the column heading, %2$s and %3$s are the old and new column letters. */
            status = sprintf(__('%1$s moved from column %2$s to column %3$s.', 'typerocket-domain'), heading, columnLetter(from), columnLetter(to));
        }
    }
    refreshGrid(grid);
    items[to].querySelector(toggleSelector).focus();
    recordGridChange(grid, [{ action: 'move', axis, from, to, icon: 'arrow-' + direction + '-alt2' }], message);
    showGridResult(grid, elements, [[axis, to]], status);
}

function removeItem(grid, elements, axis, index) {
    if (!elements.allowRemove[axis] || index < elements.firstMovable[axis]) {
        return;
    }
    const items = elements[axis];
    const band = detachBand(elements, axis, index);
    refreshGrid(grid);
    const neighbor = items[index] ?? items[index - 1];
    (neighbor.querySelector(toggleSelector + ':enabled') ?? neighbor.querySelector(editableCellSelector))?.focus();
    const status = axis === 'columns'
        /* translators: %s is the removed column letter. */
        ? sprintf(__('Column %s removed.', 'typerocket-domain'), columnLetter(index))
        /* translators: %d is the removed row number. */
        : sprintf(__('Row %d removed.', 'typerocket-domain'), index + 1);
    recordGridChange(grid, [{ action: 'remove', axis, index, band }], status);
    announceGridChange(grid, status);
}

function gridItem(element) {
    const heading = element.closest('.tr-data-grid-column');
    return heading ? ['columns', heading] : ['rows', element.closest('.tr-data-grid-row')];
}

function pastedRows(text) {
    // A final line break is often a clipboard terminator, not another row.
    const normalized = text.replace(/\r\n?/g, '\n').replace(/\n$/, '');
    if (!/[\t\n]/.test(normalized)) {
        return null;
    }

    const rows = [[]];
    // The prepended tab lets every match consume a delimiter, even for an empty first cell.
    for (const [, delimiter, quoted, plain] of ('\t' + normalized).matchAll(/(\t|\n)(?:"((?:[^"]|"")*)"|([^\t\n]*))(?=\t|\n|$)/g)) {
        if (delimiter === '\n') {
            rows.push([]);
        }
        const value = quoted === undefined ? plain : quoted.replace(/""/g, '"').replace(/\n/g, ' ');
        rows[rows.length - 1].push(value);
    }
    return rows;
}

jQuery(function($) {
    let menu;
    let drag;

    function positionMenu() {
        const { handle, panel } = menu;
        const anchor = handle.getBoundingClientRect();
        const scroller = handle.closest('.tr-data-grid-scroll').getBoundingClientRect();
        const rtl = getComputedStyle(handle).direction === 'rtl';
        const gutter = 8;
        const gap = 4;
        const viewportWidth = document.documentElement.clientWidth;
        const viewportHeight = document.documentElement.clientHeight;

        if (anchor.right <= Math.max(0, scroller.left) || anchor.left >= Math.min(viewportWidth, scroller.right) ||
            anchor.bottom <= 0 || anchor.top >= viewportHeight) {
            closeMenu();
            return false;
        }

        const roomBelow = viewportHeight - gutter - anchor.bottom - gap;
        const roomAbove = anchor.top - gap - gutter;
        const naturalHeight = panel.scrollHeight + panel.offsetHeight - panel.clientHeight;
        const below = naturalHeight <= roomBelow || roomBelow >= roomAbove;
        panel.style.maxHeight = Math.max(0, below ? roomBelow : roomAbove) + 'px';

        const width = panel.offsetWidth;
        const rightAligned = Boolean(handle.closest('.tr-data-grid-column')) !== rtl;
        const left = rightAligned ? anchor.right - width : anchor.left;
        const top = below ? anchor.bottom + gap : anchor.top - gap - panel.offsetHeight;
        panel.style.left = Math.max(gutter, Math.min(left, viewportWidth - width - gutter)) + 'px';
        panel.style.top = Math.max(gutter, top) + 'px';
        return true;
    }

    function closeMenu(restoreFocus = false) {
        if (!menu) {
            return;
        }
        const { handle, panel } = menu;
        menu = null;
        if (panel.isConnected) {
            panel.hidePopover?.();
        }
        panel.hidden = true;
        handle.setAttribute('aria-expanded', 'false');
        if (restoreFocus) {
            handle.focus();
        }
    }

    function openMenu(handle) {
        closeMenu();
        const panel = handle.nextElementSibling;
        menu = { handle, panel };
        panel.hidden = false;
        if (panel.showPopover) {
            panel.setAttribute('popover', 'manual');
            panel.showPopover();
        }
        handle.setAttribute('aria-expanded', 'true');
        if (positionMenu()) {
            (panel.querySelector('.tr-data-grid-menu-action:enabled') ?? panel.querySelector(columnTypeSelector + ':enabled'))?.focus();
        }
    }

    function setDropTarget(index) {
        const { axis, elements, from, dropBand } = drag;
        for (const element of dropBand) {
            element.classList.remove('tr-data-grid-drop-before', 'tr-data-grid-drop-after');
        }
        drag.dropBand = index >= 0 && index !== from ? gridBand(elements, axis, index) : [];
        const marker = index < from ? 'tr-data-grid-drop-before' : 'tr-data-grid-drop-after';
        for (const element of drag.dropBand) {
            element.classList.add(marker);
        }
        drag.to = index;
    }

    function updateDropTarget(x, y) {
        const { grid, axis, items, elements } = drag;
        const hit = document.elementFromPoint(x, y);
        const cell = hit?.closest('th, td');
        let index = -1;
        if (cell?.closest('.tr-data-grid') === grid) {
            index = axis === 'rows' ? items.indexOf(cell.parentElement) : cell.cellIndex - 1;
        }
        if (index < elements.firstMovable[axis]) {
            index = -1;
        }
        if (index !== drag.to) {
            setDropTarget(index);
        }
    }

    function scrollWhileDragging() {
        const { scroll, axis, x, y } = drag;
        const bounds = scroll.getBoundingClientRect();
        const edge = (point, start, end) => {
            if (point < start || point > end) {
                return 0;
            }
            return point < start + 24 ? -12 : (point > end - 24 ? 12 : 0);
        };
        // Keep offscreen rows and columns reachable from the same drag handle.
        if (axis === 'columns' && y >= bounds.top && y < bounds.bottom) {
            const step = edge(x, Math.max(bounds.left, 0), Math.min(bounds.right, window.innerWidth));
            if (step) {
                scroll.scrollBy(step, 0);
                updateDropTarget(x, y);
            }
        } else if (axis === 'rows' && x >= bounds.left && x < bounds.right) {
            const step = edge(y, 0, window.innerHeight);
            if ((step < 0 && bounds.top < -24) || (step > 0 && bounds.bottom > window.innerHeight + 24)) {
                window.scrollBy(0, step);
                updateDropTarget(x, y);
            }
        }
        drag.frame = requestAnimationFrame(scrollWhileDragging);
    }

    function endDrag(commit) {
        const { grid, handle, items, axis, pointerId, from, to, frame, sourceBand } = drag;
        setDropTarget(-1);
        drag = null;
        cancelAnimationFrame(frame);
        grid.classList.remove('tr-data-grid-dragging');
        for (const element of sourceBand) {
            element.classList.remove('tr-data-grid-drag-source');
        }
        if (handle.hasPointerCapture(pointerId)) {
            handle.releasePointerCapture(pointerId);
        }
        const current = gridElements(grid);
        if (commit && to >= 0 && from !== to && current && !current.locked &&
            current[axis][from] === items[from] && current[axis][to] === items[to]) {
            reorder(grid, current, axis, from, to);
        }
    }

    const initialized = new WeakSet();
    const initialize = (scope) => $(scope).find('.tr-data-grid').addBack('.tr-data-grid').each(function() {
        if (initialized.has(this) || this.closest('.tr-repeater-group-template')) {
            return;
        }
        // Repeater clones may copy a textarea's initial value instead of its edited value.
        for (const sizer of this.querySelectorAll('.tr-data-grid-wrap-sizer')) {
            sizer.parentElement.querySelector('.tr-data-grid-value').value = sizer.firstElementChild.textContent;
        }
        if (!refreshGrid(this)) {
            return;
        }
        initialized.add(this);
        const actionBar = this.querySelector('.tr-data-grid-action-bar');
        if (actionBar) {
            actionBar.hidden = false;
        }
        initializeGridHistory(this);
        // Repeater can copy a grid while a previous result is visible.
        clearGridResult(this);
        announceGridChange(this, '');
        // Repeater replaces field names and runs its callbacks before inserting the clone.
        if (!this.isConnected) {
            if (this.querySelector(filePayloadSelector)) {
                // The new row copies values, while its saved history belongs to the original row.
                this.removeAttribute('data-tr-grid-csv-revisions');
                for (const control of this.querySelectorAll('[data-tr-grid-csv-revisions], [data-tr-grid-csv-download]')) {
                    control.hidden = true;
                    control.removeAttribute('href');
                }
            }
            requestAnimationFrame(() => {
                if (this.isConnected) {
                    // Repeater also restores the live select values after calling initializer callbacks.
                    refreshGrid(this);
                }
            });
        }
    });
    initialize(document);
    TypeRocket.repeaterCallbacks.push(initialize);

    $(document).on('pointerdown', '.tr-data-grid ' + dragSelector + '[data-tr-grid-movable="true"]', function(event) {
        const grid = this.closest('.tr-data-grid');
        const elements = gridElements(grid);
        if (drag || !elements || elements.locked || elements.structureLocked || event.button !== 0 || !event.originalEvent.isPrimary) {
            return;
        }
        const [axis, item] = gridItem(this);
        const items = elements[axis];
        const { pointerId, clientX, clientY } = event;
        drag = {
            grid, handle: this, elements, items, axis, pointerId, from: items.indexOf(item), to: -1,
            x: clientX, y: clientY, scroll: grid.querySelector('.tr-data-grid-scroll'), frame: null,
            sourceBand: [], dropBand: [],
        };
        this.setPointerCapture(pointerId);
    });

    $(document).on('pointermove pointerup pointercancel lostpointercapture', function(event) {
        if (!drag || event.pointerId !== drag.pointerId) {
            return;
        }
        if (event.type !== 'pointermove') {
            const commit = event.type === 'pointerup' && drag.frame !== null;
            if (commit) {
                updateDropTarget(event.clientX, event.clientY);
            }
            endDrag(commit);
            return;
        }
        if (drag.frame === null) {
            const distance = Math.hypot(event.clientX - drag.x, event.clientY - drag.y);
            if (distance < 6) {
                return;
            }
            closeMenu();
            clearGridResult(drag.grid);
            announceGridChange(drag.grid, '');
            drag.grid.classList.add('tr-data-grid-dragging');
            drag.sourceBand = gridBand(drag.elements, drag.axis, drag.from);
            for (const element of drag.sourceBand) {
                element.classList.add('tr-data-grid-drag-source');
            }
            drag.frame = requestAnimationFrame(scrollWhileDragging);
        }
        drag.x = event.clientX;
        drag.y = event.clientY;
        updateDropTarget(drag.x, drag.y);
    });

    $(document).on('click', '.tr-data-grid ' + toggleSelector, function() {
        if (menu?.handle === this) {
            closeMenu(true);
        } else if (!this.disabled) {
            openMenu(this);
        }
    });

    $(document).on('pointerdown focusin', function(event) {
        if (menu && !menu.handle.parentElement.contains(event.target)) {
            closeMenu();
        }
    });
    $(document).on('keydown', function(event) {
        const { key, target } = event;
        if (key === 'Escape' && (menu || drag)) {
            event.preventDefault();
            if (drag) {
                endDrag(false);
            }
            closeMenu(true);
            return;
        }
        if (!(target instanceof Element) || event.altKey || event.ctrlKey || event.metaKey ||
            event.shiftKey || event.isDefaultPrevented()) {
            return;
        }
        if (key === 'ArrowDown' && target.matches('.tr-data-grid ' + toggleSelector + ':enabled')) {
            event.preventDefault();
            openMenu(target);
            return;
        }
        if (!menu || !menu.panel.contains(target) || !target.matches('.tr-data-grid-menu-action') ||
            !['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(key)) {
            return;
        }
        event.preventDefault();
        const commands = Array.from(menu.panel.querySelectorAll('.tr-data-grid-menu-action:enabled'));
        let index = commands.indexOf(target);
        if (key === 'Home' || key === 'End') {
            index = key === 'Home' ? 0 : commands.length - 1;
        } else {
            index += key === 'ArrowDown' ? 1 : -1;
        }
        commands[Math.max(0, Math.min(index, commands.length - 1))]?.focus();
    });
    window.addEventListener('scroll', (event) => {
        if (menu && event.target !== menu.panel) {
            positionMenu();
        }
    }, true);
    window.addEventListener('resize', () => {
        if (menu) {
            positionMenu();
        }
    });

    $(document).on('change', '.tr-data-grid ' + columnTypeSelector, function() {
        const grid = this.closest('.tr-data-grid');
        const elements = gridElements(grid);
        const option = this.selectedOptions[0];
        if (!elements || elements.locked || this.disabled || !option) {
            return;
        }
        grid.dataset.trGridTyped = 'true';
        refreshGrid(grid);
        const letter = this.closest('.tr-data-grid-column').querySelector(dragSelector).textContent;
        /* translators: %1$s is a column letter, %2$s is the new column type. */
        announceGridChange(grid, sprintf(__('Column %1$s type set to %2$s.', 'typerocket-domain'), letter, option.label));
    });

    $(document).on('input change', '.tr-data-grid-value', function() {
        const grid = this.closest('.tr-data-grid');
        if (this.matches(editableCellSelector) && initialized.has(grid)) {
            // Wrapping is visual. Cells still hold the same single-line values as text inputs.
            if (this instanceof HTMLTextAreaElement && /[\r\n]/.test(this.value)) {
                this.value = this.value.replace(/[\r\n]/g, '');
            }
            updateTypedCell(this, grid);
            updateErrorSummary(grid);
            if (grid.hasAttribute('data-tr-grid-csv')) {
                queueFileGridSync(grid);
            }
        }
    });

    $(document).on('click', '.tr-data-grid [data-tr-grid-wrap-toggle]', function() {
        toggleWrap(this.closest('.tr-data-grid'), this);
    });

    $(document).on('click', '.tr-data-grid [data-tr-grid-history-action]:enabled', function() {
        if (!drag) {
            closeMenu();
            replayGridHistory(this.closest('.tr-data-grid'), this);
        }
    });

    $(document).on('click', '.tr-data-grid [data-tr-grid-history-open]:enabled', function() {
        if (!drag) {
            closeMenu();
            openGridHistory(this.closest('.tr-data-grid'), this, jumpGridHistory, describeGridHistoryJump);
        }
    });

    $(document).on('click', '.tr-data-grid [data-tr-grid-csv-import]:enabled, .tr-data-grid [data-tr-grid-csv-revisions]:enabled', function() {
        const grid = this.closest('.tr-data-grid');
        const elements = gridElements(grid);
        const revision = this.hasAttribute('data-tr-grid-csv-revisions');
        if (drag || this.hidden || !elements || elements.locked || (revision && !elements.filePayload)) {
            return;
        }
        closeMenu();
        const open = revision ? openGridRevisions : openGridImport;
        const message = revision
            ? __('Revision applied. Save the form to keep the change.', 'typerocket-domain')
            : __('File imported. Save the form to keep the change.', 'typerocket-domain');
        open(grid, this, (value, fromRevision) => prepareFileGrid(grid, value, fromRevision),
            (snapshot) => applyFileGrid(grid, snapshot, message));
    });

    $(document).on('click', '.tr-data-grid [data-tr-grid-action], .tr-data-grid [data-tr-grid-insert]', function() {
        const grid = this.closest('.tr-data-grid');
        const elements = gridElements(grid);
        if (!elements || elements.locked || this.matches(':disabled, [hidden]')) {
            return;
        }

        const action = this.dataset.trGridAction;
        if (action === 'add-column' || action === 'add-row') {
            const axis = action === 'add-column' ? 'columns' : 'rows';
            insertItem(grid, elements, axis, elements[axis].length);
            return;
        }

        closeMenu();
        const [axis, item] = gridItem(this);
        const from = elements[axis].indexOf(item);
        if (this.hasAttribute('data-tr-grid-insert') || action.startsWith('insert-')) {
            insertItem(grid, elements, axis, action?.endsWith('-before') ? from : from + 1);
            return;
        }
        if (action.startsWith('duplicate-')) {
            insertItem(grid, elements, axis, from + 1, from);
            return;
        }
        if (action.startsWith('remove-')) {
            removeItem(grid, elements, axis, from);
            return;
        }
        const step = action === 'row-up' || action === 'column-left' ? -1 : 1;
        const rtl = axis === 'columns' && getComputedStyle(grid).direction === 'rtl';
        reorder(grid, elements, axis, from, from + (rtl ? -step : step));
    });

    document.addEventListener('submit', (event) => {
        for (const grid of event.target.querySelectorAll('.tr-data-grid[data-tr-grid-csv]')) {
            syncFileGrid(grid);
        }
    }, true);

    $(document).on('paste', '.tr-data-grid-value', function(event) {
        const grid = this.closest('.tr-data-grid');
        const elements = gridElements(grid);
        const text = event.originalEvent?.clipboardData?.getData('text/plain');
        if (!text || !elements || elements.locked || !this.matches(editableCellSelector)) {
            return;
        }

        const values = pastedRows(text);
        if (!values) {
            return;
        }

        event.preventDefault();
        const { columns, rows, allowAdd } = elements;
        const columnStart = columns.length;
        const rowStart = rows.length;
        const startingRow = this.closest('.tr-data-grid-row');
        const rowIndex = rows.indexOf(startingRow);
        const columnIndex = Array.from(startingRow.querySelectorAll('.tr-data-grid-value')).indexOf(this);
        const incomingRows = allowAdd.rows ? values : values.slice(0, rows.length - rowIndex);
        const width = incomingRows.reduce((maximum, row) => Math.max(maximum, row.length), 0);
        const nextWidth = allowAdd.columns ? Math.max(columns.length, columnIndex + width) : columns.length;
        const nextHeight = Math.max(rows.length, rowIndex + incomingRows.length);
        if (elements.filePayload && !fitsFileGrid(grid, nextHeight, nextWidth)) {
            announceGridChange(grid, __('The pasted range would exceed the grid’s size limits.', 'typerocket-domain'), true);
            return;
        }

        while (allowAdd.columns && columns.length < columnIndex + width) {
            addColumn(columns, rows);
        }
        while (rows.length < rowIndex + incomingRows.length) {
            addRow(elements);
        }
        refreshGrid(grid);

        const changed = [];
        incomingRows.forEach((row, y) => {
            const inputs = rows[rowIndex + y].querySelectorAll('.tr-data-grid-value');
            row.slice(0, inputs.length - columnIndex).forEach((value, x) => {
                const input = inputs[columnIndex + x];
                if (input.matches(editableCellSelector) && input.value !== value) {
                    input.value = value;
                    changed.push(input);
                }
            });
        });
        for (const input of changed) {
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }

        const positions = [];
        const messages = [];
        const changes = [];
        for (const [axis, start] of [['rows', rowStart], ['columns', columnStart]]) {
            const end = elements[axis].length;
            if (start < end) {
                // Columns grow before rows, although the announcement lists rows first.
                changes.unshift({ action: 'add', axis, index: start, count: end - start });
                for (let index = start; index < end; index++) {
                    positions.push([axis, index]);
                }
                messages.push(addedGridItems(axis, start, end - 1));
            }
        }
        if (changes.length) {
            recordGridChange(grid, changes, messages.join(' '));
        }
        const clipped = incomingRows.length < values.length || columnIndex + width > columns.length;
        if (clipped) {
            messages.push(__('Pasted cells outside the grid were skipped.', 'typerocket-domain'));
        }
        if (positions.length) {
            showGridResult(grid, elements, positions, messages.join(' '), clipped);
        } else if (clipped) {
            clearGridResult(grid);
            announceGridChange(grid, messages.join(' '), true);
        }
    });
});
