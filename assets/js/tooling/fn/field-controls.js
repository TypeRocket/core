import { tr_hash } from './tr-helpers.js';

const $ = window.jQuery;

// WordPress binds the original toggletips once on page load. A clone copies
// their IDs but neither the native event listeners nor this WeakSet entry.
const knownTips = new WeakSet();

function prepareTooltip(tip, initial) {
    if (knownTips.has(tip)) return;
    knownTips.add(tip);
    if (initial) return;

    const trigger = tip.querySelector('.wp-tooltip__toggle');
    const hint = tip.querySelector('.wp-tooltip__hint');
    const dialog = tip.querySelector('[popover="auto"]');
    if (!trigger || !dialog) return;

    const id = 'tr-tooltip-' + tr_hash();
    const original = dialog.id;
    tip.querySelectorAll('[id]').forEach(node => {
        node.id = node.id.replace(original, id);
    });
    tip.querySelectorAll('[popovertarget]').forEach(button => button.setAttribute('popovertarget', id));

    // Opening and closing the dialog is native. Only the delayed hint needs JS.
    if (!hint?.showPopover || tip.closest('.tr-repeater-group-template')) return;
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

function updateToggle(toggle) {
    const boxes = $(toggle).next('.tr-checkboxes').find('input[type=checkbox]:enabled');
    const checked = boxes.filter(':checked').length;
    const input = toggle.querySelector('input');
    input.disabled = boxes.length === 0;
    input.checked = checked > 0 && checked === boxes.length;
    input.indeterminate = checked > 0 && checked < boxes.length;
}

function resize(textarea) {
    if (!textarea.clientWidth) return;
    textarea.style.height = 'auto';
    const borders = textarea.offsetHeight - textarea.clientHeight;
    textarea.style.height = (textarea.scrollHeight + borders) + 'px';
}

const nativeSizing = CSS.supports('field-sizing', 'content');

export function fieldControls(root) {
    $(root).find('.tr-field-tooltip').each(function() {
        prepareTooltip(this, root[0] === document);
    });
    $(root).find('.tr-checkboxes-toggle').each(function() {
        if (!this.closest('.tr-repeater-group-template')) updateToggle(this);
    });
    $(root).find('.tr-password-toggle').each(function() {
        if (this.closest('.tr-repeater-group-template') || $.data(this, 'trPasswordReady')) return;
        $.data(this, 'trPasswordReady', true);
        // Hide a cloned password without resetting an existing user's open control.
        if (this.getAttribute('aria-pressed') === 'true') setVisibility(this, false);
    });
    if (!nativeSizing) {
        $(root).find('textarea.tr-textarea-auto[name]').each(function() {
            requestAnimationFrame(() => resize(this));
        });
    }
}

function setVisibility(button, visible) {
    button.parentElement.querySelector('input').type = visible ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(visible));
    $(button).children('.dashicons').toggleClass('dashicons-hidden', visible).toggleClass('dashicons-visibility', !visible);
}

$(document).on('click', '.tr-password-toggle', function() {
    setVisibility(this, this.getAttribute('aria-pressed') !== 'true');
});

$(document).on('click', '.tr-date-clear', function() {
    const input = $(this).siblings('input.tr-date-picker');
    if (input.is(':disabled, [readonly]')) return;
    if (input.hasClass('hasDatepicker')) input.datepicker('setDate', null);
    input.val('').trigger('input').trigger('change');
});

$(document).on('change', '.tr-checkboxes-toggle input', function() {
    const checked = this.checked;
    $(this).parent().next('.tr-checkboxes').find('input[type=checkbox]:enabled')
        .filter(function() { return this.checked !== checked; })
        .prop('checked', checked).trigger('change');
});

$(document).on('change', '.tr-checkboxes input[type=checkbox]', function() {
    const toggle = $(this).closest('.tr-checkboxes').prev('.tr-checkboxes-toggle')[0];
    if (toggle) updateToggle(toggle);
});

$(document).on('change', '.tr-data-full > li > label > input[type=radio]', function() {
    const other = this.closest('ul').querySelector('.tr-radio-other');
    if (!other) return;
    const input = other.querySelector('.tr-radio-other-value');
    input.disabled = !other.contains(this);
    if (!input.disabled) input.focus();
});

$(document).on('input', '.tr-radio-other-value', function() {
    $(this).siblings('label').find('input').val(this.value).trigger('change');
});

if (!nativeSizing) {
    $(document).on('input', 'textarea.tr-textarea-auto', function() { resize(this); });
}
