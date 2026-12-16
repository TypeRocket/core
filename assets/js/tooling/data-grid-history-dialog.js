const { __ } = wp.i18n;

export function openGridHistory(grid, trigger, jump, describeJump) {
    const $ = window.jQuery;
    const panel = grid.querySelector('.tr-data-grid-history');
    if (!panel || !$.fn.dialog) {
        return;
    }

    const dialog = $(panel);
    const help = dialog.children('.tr-data-grid-history-help').uniqueId();
    const confirmation = panel.querySelector('.tr-data-grid-history-confirmation');
    const impact = panel.querySelector('[data-tr-grid-history-impact]');
    const cancel = panel.querySelector('[data-tr-grid-history-cancel]');
    const feedback = panel.querySelector('.tr-data-grid-history-error');
    let selection = null;

    function clearConfirmation() {
        selection?.setAttribute('aria-expanded', 'false');
        selection?.closest('.tr-data-grid-history-entry').classList.remove('tr-data-grid-history-selected');
        confirmation.hidden = true;
        impact.textContent = '';
        feedback.textContent = '';
        // Keep the hidden confirmation outside the list so Repeater can rebuild cloned history entries.
        panel.append(confirmation);
    }

    function cancelConfirmation() {
        clearConfirmation();
        selection?.focus();
        selection = null;
    }

    function handleKeyDown(event) {
        if (event.key === 'Escape' && selection) {
            event.preventDefault();
            event.stopPropagation();
            cancelConfirmation();
        }
    }

    function handleClick(event) {
        const entry = event.target.closest('[data-tr-grid-history-target]');
        if (entry && !entry.disabled) {
            clearConfirmation();
            selection = entry;
            entry.setAttribute('aria-expanded', 'true');
            const point = entry.closest('.tr-data-grid-history-entry');
            point.classList.add('tr-data-grid-history-selected');
            point.append(confirmation);
            impact.textContent = describeJump(grid, entry.dataset.trGridHistoryTarget);
            confirmation.hidden = false;
            cancel.focus();
        } else if (event.target.closest('[data-tr-grid-history-cancel]')) {
            cancelConfirmation();
        } else if (selection && event.target.closest('[data-tr-grid-history-confirm]')) {
            const error = jump(grid, selection.dataset.trGridHistoryTarget);
            if (error) {
                feedback.textContent = error;
            } else {
                dialog.dialog('close');
            }
        }
    }

    clearConfirmation();
    trigger.focus();
    panel.hidden = false;
    panel.addEventListener('click', handleClick);
    panel.addEventListener('keydown', handleKeyDown);
    dialog.dialog({
        title: panel.dataset.trGridHistoryTitle,
        closeText: __('Close', 'typerocket-domain'),
        width: Math.min(440, window.innerWidth - 32),
        minWidth: 0,
        modal: true,
        draggable: false,
        resizable: false,
        open() {
            dialog.dialog('widget').attr('aria-describedby', help.attr('id'))[0].focus({ preventScroll: true });
            panel.querySelector('[aria-current="step"]')?.closest('li')?.scrollIntoView({ block: 'nearest' });
        },
        close() {
            panel.removeEventListener('click', handleClick);
            panel.removeEventListener('keydown', handleKeyDown);
            clearConfirmation();
            dialog.dialog('destroy');
            help.removeUniqueId();
            panel.hidden = true;
            trigger.focus();
        },
    });
}
