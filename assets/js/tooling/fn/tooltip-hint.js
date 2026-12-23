// Also used by the on-demand media dialog. Keep this module free of global field handlers.
export function bindTooltipHint(trigger, hint, dialog) {
    // Opening and closing the dialog is native. Only the delayed hint needs JS.
    if (!hint?.showPopover || trigger.closest('.tr-repeater-group-template')) return;
    let timer;
    const hide = () => {
        clearTimeout(timer);
        if (hint.matches(':popover-open')) hint.hidePopover();
    };
    const show = () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            if (trigger.getClientRects().length && !dialog.matches(':popover-open') && !hint.matches(':popover-open')) {
                hint.showPopover({ source: trigger });
            }
        }, 300);
    };
    trigger.addEventListener('mouseenter', show);
    trigger.addEventListener('focus', show);
    trigger.addEventListener('mouseleave', hide);
    trigger.addEventListener('blur', hide);
    trigger.addEventListener('click', hide);
}
