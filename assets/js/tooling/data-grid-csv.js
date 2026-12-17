const { __, sprintf } = wp.i18n;

/**
 * @typedef {object} GridFileLimits
 * @property {number} bytes Maximum bytes per file or JSON grid value.
 * @property {number} rows Maximum displayed rows, including the first row.
 * @property {number} columns Maximum columns in any row.
 */

/**
 * @typedef {object} GridFileSnapshot
 * @property {string[]} columns Values in the first row of the grid.
 * @property {string[][]} rows Values in the remaining rows.
 * @property {string[]} [column_types] Saved type for each column when the grid is typed.
 */

/**
 * @callback PrepareGridFile
 * @param {unknown} value Candidate grid values from an import or saved revision.
 * @param {boolean} [fromRevision] Whether to restore saved column types.
 * @returns {{snapshot: GridFileSnapshot}|{error: string}} Validated grid values or a message for the editor.
 */

/**
 * @callback ApplyGridFile
 * @param {GridFileSnapshot} snapshot Validated grid values for the editor.
 * @returns {string|null} A message if the edit fails, or null on success.
 */

/**
 * Read per-grid size limits from the field markup, with defaults for missing attributes.
 *
 * @param {HTMLElement} grid Grid with CSV import limits.
 * @returns {GridFileLimits} Limits used by the editor and import dialog.
 */
export function gridFileLimits(grid) {
    const limits = grid.dataset;
    return {
        bytes: Number(limits.trGridCsvMaxBytes) || 2 * 1024 * 1024,
        rows: Number(limits.trGridCsvMaxRows) || 50,
        columns: Number(limits.trGridCsvMaxColumns) || 20,
    };
}

/**
 * Parse delimited text into rows of single-line cells. Preserve empty cells and unescape doubled quotes.
 *
 * @param {string} text File contents decoded as UTF-8.
 * @param {string} delimiter Comma or tab used to separate cells.
 * @param {GridFileLimits} limits Row and column limits for parsed data.
 * @returns {string[][]} Rows in file order, including the first row.
 * @throws {Error} When the text is empty, quoting is invalid, a cell spans lines, or dimensions exceed the limits.
 */
export function parseGridFile(text, delimiter, limits) {
    const rows = [[]];
    let value = '';
    let quoted = false;
    let closedQuote = false;
    text = text.replace(/^\uFEFF/, '');
    if (!text) {
        throw new Error(__('The file is empty.', 'typerocket-domain'));
    }

    /**
     * Append the current cell to its row and reset the parser state for the next cell.
     *
     * @returns {void}
     * @throws {Error} When the row already has the maximum number of columns.
     */
    function saveCell() {
        const row = rows[rows.length - 1];
        if (row.length >= limits.columns) {
            throw new Error(sprintf(__('The file has more than %d columns.', 'typerocket-domain'), limits.columns));
        }
        row.push(value);
        value = '';
        closedQuote = false;
    }

    for (let index = 0; index < text.length; index++) {
        const character = text[index];
        if (quoted) {
            if (character === '\r' || character === '\n') {
                throw new Error(__('The grid supports single-line cells. Remove the line breaks within cells and try again.', 'typerocket-domain'));
            }
            if (character !== '"') {
                value += character;
            } else if (text[index + 1] === '"') {
                value += '"';
                index++;
            } else {
                quoted = false;
                closedQuote = true;
            }
        } else if (character === delimiter) {
            saveCell();
        } else if (character === '\r' || character === '\n') {
            saveCell();
            if (character === '\r' && text[index + 1] === '\n') {
                index++;
            }
            if (index + 1 === text.length) {
                return rows;
            }
            if (rows.length >= limits.rows) {
                throw new Error(sprintf(__('The file has more than %d rows.', 'typerocket-domain'), limits.rows));
            }
            rows.push([]);
        } else if (character === '"' && !value && !closedQuote) {
            quoted = true;
        } else if (character === '"' || closedQuote) {
            throw new Error(__('The file has an invalid quoted cell. Check the file and separator.', 'typerocket-domain'));
        } else {
            value += character;
        }
    }

    if (quoted) {
        throw new Error(__('The file has an unclosed quoted cell.', 'typerocket-domain'));
    }
    saveCell();
    return rows;
}

/**
 * Parse with the selected delimiter. Automatic mode tries the file extension first and checks the alternate delimiter for multi-column data.
 *
 * @param {string} text File contents decoded as UTF-8.
 * @param {string} separator Comma, tab, or the automatic selection value.
 * @param {string} filename Name of the selected file.
 * @param {GridFileLimits} limits Row and column limits for parsed data.
 * @returns {string[][]} Rows parsed with the selected or detected delimiter.
 * @throws {Error} When the selected or preferred delimiter cannot parse the file within the limits.
 */
function parseFileWithSeparator(text, separator, filename, limits) {
    if (separator !== 'auto') {
        return parseGridFile(text, separator, limits);
    }
    const preferred = /\.tsv$/i.test(filename) ? '\t' : ',';
    let preferredRows;
    let preferredError;
    try {
        preferredRows = parseGridFile(text, preferred, limits);
        if (preferredRows.some((row) => row.length > 1)) {
            return preferredRows;
        }
    } catch (error) {
        preferredError = error;
    }
    try {
        const alternate = parseGridFile(text, preferred === ',' ? '\t' : ',', limits);
        if (alternate.some((row) => row.length > 1)) {
            return alternate;
        }
    } catch {
        // Use the expected format's result when there is no clear alternate separator.
    }
    if (preferredError) {
        throw preferredError;
    }
    return preferredRows;
}

/**
 * Create a dialog element and insert its content as plain text.
 *
 * @template {keyof HTMLElementTagNameMap} Tag
 * @param {Tag} tag HTML tag name.
 * @param {string} [text] Text content.
 * @param {string} [className] Space-separated CSS class names.
 * @returns {HTMLElementTagNameMap[Tag]} The new element.
 */
function node(tag, text = '', className = '') {
    const element = document.createElement(tag);
    element.textContent = text;
    if (className) {
        element.className = className;
    }
    return element;
}

/**
 * Render the full dimensions and a preview of at most five rows and six columns.
 *
 * @param {HTMLElement} container Dialog element that holds the preview.
 * @param {GridFileSnapshot} snapshot Grid values to preview.
 * @param {boolean} header Whether the first row contains column headings.
 * @param {string} [label] Visible label for the import preview.
 * @returns {void}
 */
function previewTable(container, snapshot, header, label = '') {
    const rows = [snapshot.columns, ...snapshot.rows];
    const summary = node('p', sprintf(
        /* translators: %1$d is the number of rows, %2$d the number of columns. */
        __('%1$d rows, %2$d columns', 'typerocket-domain'),
        rows.length,
        snapshot.columns.length,
    ));
    const scroll = node('div', '', 'tr-data-grid-csv-preview-scroll');
    const table = node('table', '', 'widefat tr-data-grid-csv-preview-table');
    if (label) {
        summary.className = 'tr-data-grid-csv-preview-heading';
        summary.prepend(node('strong', label), ' ');
        scroll.tabIndex = 0;
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('aria-label', label);
    }
    for (const [rowIndex, row] of rows.slice(0, 5).entries()) {
        const line = table.insertRow();
        for (const value of row.slice(0, 6)) {
            const cell = node(header && rowIndex === 0 ? 'th' : 'td', value);
            if (cell.tagName === 'TH') {
                cell.scope = 'col';
            }
            line.append(cell);
        }
    }
    scroll.append(table);
    container.replaceChildren(summary, scroll);
    if (rows.length > 5 || snapshot.columns.length > 6) {
        container.append(node('p', __('Preview shows the first five rows and six columns.', 'typerocket-domain')));
    }
}

/**
 * Open a WordPress dialog with an initially disabled apply button and restore focus on close.
 *
 * @param {HTMLElement} trigger Control that opened the dialog.
 * @param {string} title Dialog title.
 * @param {HTMLElement} panel Dialog content.
 * @param {string} applyLabel Label of the apply button.
 * @param {() => boolean} apply Handler that returns true when the dialog can close.
 * @param {() => void} open Handler to run when the dialog opens.
 * @param {() => void} close Cleanup handler to run before the dialog is removed.
 * @param {number} [width] Preferred width in pixels.
 * @returns {HTMLButtonElement|null} Apply button, or null when the WordPress dialog is unavailable.
 */
function openDialog(trigger, title, panel, applyLabel, apply, open, close, width = 540) {
    const $ = window.jQuery;
    if (!$.fn.dialog) {
        return null;
    }
    document.body.append(panel);
    const dialog = $(panel);
    dialog.dialog({
        title,
        closeText: __('Close', 'typerocket-domain'),
        width: Math.min(width, window.innerWidth - 32),
        minWidth: 0,
        modal: true,
        draggable: false,
        resizable: false,
        buttons: [
            {
                text: __('Cancel', 'typerocket-domain'),
                class: 'button button-compact tr-field-button',
                click() {
                    dialog.dialog('close');
                },
            },
            {
                text: applyLabel,
                class: 'button button-compact tr-field-button button-primary tr-data-grid-csv-apply',
                disabled: true,
                click() {
                    if (apply()) {
                        dialog.dialog('close');
                    }
                },
            },
        ],
        open,
        close() {
            close();
            dialog.dialog('destroy');
            panel.remove();
            trigger.focus();
        },
    });
    return dialog.dialog('widget')[0].querySelector('.tr-data-grid-csv-apply');
}

/**
 * Update the apply button through the dialog widget so its DOM and widget state agree.
 *
 * @param {HTMLButtonElement} button Apply control for an open dialog.
 * @param {boolean} disabled Whether the current selection can be applied.
 * @returns {void}
 */
function setApplyDisabled(button, disabled) {
    window.jQuery(button).button('option', 'disabled', disabled);
}

/**
 * Open the local CSV or TSV import dialog. Applying the preview replaces the editor values for the next form save.
 *
 * @param {HTMLElement} grid Grid receiving the import.
 * @param {HTMLElement} trigger Control that opened the dialog.
 * @param {PrepareGridFile} prepare Callback that validates candidate values before preview.
 * @param {ApplyGridFile} apply Callback that applies validated values to the grid.
 * @returns {void}
 */
export function openGridImport(grid, trigger, prepare, apply) {
    const panel = node('div', '', 'tr-data-grid-csv-dialog tr-data-grid-csv-import');
    const instructions = node('p', __('Preview a UTF-8 CSV or TSV file before replacing the grid. Save the form to keep the change.', 'typerocket-domain'), 'tr-data-grid-csv-instructions');
    const fileLabel = node('label', '', 'tr-data-grid-csv-picker');
    const fileIcon = node('span', '', 'dashicons dashicons-media-spreadsheet');
    fileIcon.setAttribute('aria-hidden', 'true');
    const fileControl = node('span', '', 'tr-data-grid-csv-file');
    const file = node('input');
    file.type = 'file';
    file.name = 'grid-file';
    file.accept = '.csv,.tsv,text/csv,text/tab-separated-values';
    fileControl.append(node('span', __('Spreadsheet file', 'typerocket-domain')), file);
    fileLabel.append(fileIcon, fileControl);
    const separatorLabel = node('label', '', 'tr-data-grid-csv-separator');
    const separator = node('select');
    separator.name = 'grid-separator';
    separator.add(new Option(__('Automatic', 'typerocket-domain'), 'auto'));
    separator.add(new Option(__('Comma (CSV)', 'typerocket-domain'), ','));
    separator.add(new Option(__('Tab (TSV)', 'typerocket-domain'), '\t'));
    separatorLabel.append(node('span', __('Separator', 'typerocket-domain')), separator);
    const feedback = node('p', '', 'tr-data-grid-csv-feedback');
    feedback.setAttribute('role', 'status');
    const preview = node('div', '', 'tr-data-grid-csv-preview');
    panel.append(instructions, fileLabel, separatorLabel, feedback, preview);

    /**
     * Announce the current import status and give errors a visible treatment.
     *
     * @param {string} message Status text to announce.
     * @param {boolean} [error] Whether the message describes an error.
     * @returns {void}
     */
    function showFeedback(message, error = false) {
        feedback.toggleAttribute('data-error', error);
        feedback.textContent = message;
    }

    const limits = gridFileLimits(grid);
    let pending = 0;
    let staged = null;
    const button = openDialog(
        trigger,
        __('Import CSV or TSV', 'typerocket-domain'),
        panel,
        __('Replace grid', 'typerocket-domain'),
        () => {
            const error = staged && apply(staged);
            showFeedback(error || '', !!error);
            return !!staged && !error;
        },
        () => {
            const $ = window.jQuery;
            $(panel).dialog('widget').attr('aria-describedby', $(instructions).uniqueId().attr('id'));
            file.focus();
        },
        () => { pending++; },
        640,
    );
    if (!button) {
        return;
    }

    /**
     * Read the current file selection and discard results superseded by another selection or closing the dialog.
     *
     * @returns {Promise<void>}
     */
    async function updatePreview() {
        const request = ++pending;
        const selected = file.files[0];
        staged = null;
        setApplyDisabled(button, true);
        showFeedback('');
        preview.replaceChildren();
        if (!selected) {
            return;
        }
        if (!/\.(csv|tsv)$/i.test(selected.name)) {
            showFeedback(__('Choose a file with a .csv or .tsv extension.', 'typerocket-domain'), true);
            return;
        }
        if (selected.size > limits.bytes) {
            showFeedback(sprintf(__('The file exceeds the %d-byte limit.', 'typerocket-domain'), limits.bytes), true);
            return;
        }
        showFeedback(__('Reading file…', 'typerocket-domain'));
        try {
            const bytes = await selected.arrayBuffer();
            if (request !== pending) {
                return;
            }
            let text;
            try {
                text = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
            } catch {
                throw new Error(__('Save the file with UTF-8 encoding and try again.', 'typerocket-domain'));
            }
            const rows = parseFileWithSeparator(text, separator.value, selected.name, limits);
            const result = prepare({ columns: rows[0], rows: rows.slice(1) });
            if (result.error) {
                throw new Error(result.error);
            }
            staged = result.snapshot;
            setApplyDisabled(button, false);
            showFeedback(__('File ready to import.', 'typerocket-domain'));
            previewTable(preview, staged, grid.dataset.trGridHeaderRow === 'true', __('Preview', 'typerocket-domain'));
        } catch (error) {
            if (request === pending) {
                showFeedback(error.message || __('The file could not be read.', 'typerocket-domain'), true);
            }
        }
    }

    file.addEventListener('change', updatePreview);
    separator.addEventListener('change', updatePreview);
}

/**
 * Open the saved revisions dialog. Applying a revision stages its values for the next form save.
 *
 * @param {HTMLElement} grid File-backed grid containing server-provided revision links.
 * @param {HTMLElement} trigger Control that opened the dialog.
 * @param {PrepareGridFile} prepare Callback that validates values and saved types before preview.
 * @param {ApplyGridFile} apply Callback that applies the selected revision to the grid.
 * @returns {void}
 */
export function openGridRevisions(grid, trigger, prepare, apply) {
    const panel = node('div', '', 'tr-data-grid-csv-dialog');
    const instructions = node('p', __('Choose a saved revision to preview its values. Save the form after applying it to keep the change.', 'typerocket-domain'));
    const list = node('ul', '', 'tr-data-grid-csv-revisions');
    const feedback = node('p', '', 'tr-data-grid-csv-feedback');
    feedback.setAttribute('role', 'status');
    const preview = node('div', '', 'tr-data-grid-csv-preview');
    panel.append(instructions, list, feedback, preview);

    let revisions;
    try {
        revisions = JSON.parse(grid.dataset.trGridCsvRevisions || '[]');
    } catch {
        revisions = [];
    }
    let pending;
    let staged = null;
    const button = openDialog(
        trigger,
        __('Saved revisions', 'typerocket-domain'),
        panel,
        __('Apply revision', 'typerocket-domain'),
        () => {
            const error = staged && apply(staged);
            feedback.textContent = error || '';
            return !!staged && !error;
        },
        () => { panel.tabIndex = -1; },
        () => pending?.abort(),
    );
    if (!button) {
        return;
    }

    /**
     * Load the selected same-origin revision and cancel any outstanding preview request.
     *
     * @param {{url: string}} revision Saved revision with an authorized preview URL.
     * @param {HTMLButtonElement} control Button representing the selected revision.
     * @returns {Promise<void>}
     */
    async function selectRevision(revision, control) {
        pending?.abort();
        const request = pending = new AbortController();
        staged = null;
        setApplyDisabled(button, true);
        feedback.textContent = __('Loading revision…', 'typerocket-domain');
        preview.replaceChildren();
        list.querySelectorAll('[aria-pressed]').forEach((item) => item.setAttribute('aria-pressed', String(item === control)));
        try {
            const url = new URL(revision.url, window.location.href);
            if (url.origin !== window.location.origin) {
                throw new Error();
            }
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok) {
                throw new Error();
            }
            const revisionValue = await response.json();
            if (request !== pending || request.signal.aborted) {
                return;
            }
            const result = prepare(revisionValue, true);
            if (result.error) {
                feedback.textContent = result.error;
                return;
            }
            staged = result.snapshot;
            setApplyDisabled(button, false);
            feedback.textContent = __('Revision ready to apply.', 'typerocket-domain');
            previewTable(preview, staged, grid.dataset.trGridHeaderRow === 'true');
        } catch {
            if (request === pending && !request.signal.aborted) {
                feedback.textContent = __('The revision could not be loaded.', 'typerocket-domain');
            }
        }
    }

    for (const revision of Array.isArray(revisions) ? revisions : []) {
        if (typeof revision?.url !== 'string') {
            continue;
        }
        const date = new Date(revision.date);
        const validDate = !Number.isNaN(date.valueOf());
        const label = revision.label || (validDate ? date.toLocaleString() : revision.date);
        const item = node('li');
        const control = node('button', '', 'button button-compact tr-field-button');
        const icon = node('span', '', 'dashicons dashicons-backup');
        const timestamp = node('time', label);
        if (validDate) {
            timestamp.dateTime = date.toISOString();
        }
        icon.setAttribute('aria-hidden', 'true');
        control.append(icon, timestamp);
        control.type = 'button';
        control.setAttribute('aria-pressed', 'false');
        control.addEventListener('click', () => selectRevision(revision, control));
        item.append(control);
        list.append(item);
    }
    if (!list.children.length) {
        feedback.textContent = __('There are no saved revisions yet.', 'typerocket-domain');
    }
    (list.querySelector('button') || panel).focus();
}
