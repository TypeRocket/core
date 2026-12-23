import { bindTooltipHint } from './tooling/fn/tooltip-hint.js';

const { __ } = wp.i18n;

function node(tag, attributes, ...children) {
    const element = document.createElement(tag);
    for (const [key, value] of Object.entries(attributes)) element.setAttribute(key, value);
    element.append(...children);
    return element;
}

function axes(point, id) {
    const controls = node('div', { class: 'tr-media-axes' });
    for (const axis of ['x', 'y']) {
        const input = node('input', {
            type: 'number', min: 0, max: 100, inputmode: 'numeric', class: 'with-before with-after',
            'aria-label': axis === 'x' ? __('Horizontal position (X), percent', 'typerocket-domain')
                : __('Vertical position (Y), percent', 'typerocket-domain'),
        });
        if (id) {
            input.name = 'attachments[' + id + '][tr_focal_point][' + axis + ']';
            input.value = point?.[axis] ?? 50;
            input.addEventListener('change', () => {
                input.value = input.value === '' ? 50 : Math.max(0, Math.min(100, Math.round(input.valueAsNumber)));
            });
        } else {
            input.required = true;
            input.autofocus = axis === 'x';
        }
        controls.append(node('label', { class: 'tr-text-input' },
            node('span', { class: 'before', 'aria-hidden': 'true' }, axis.toUpperCase()),
            input, node('span', { class: 'after', 'aria-hidden': 'true' }, '%')));
    }
    return controls;
}

let openPicker;
function focalField(id, url, point) {
    const label = __('Focal Point', 'typerocket-domain');
    const button = node('button', { type: 'button', class: 'button button-small', 'aria-haspopup': 'dialog' },
        __('Pick Focal Point', 'typerocket-domain'));
    const controls = node('div', { class: 'tr-media-focal', 'data-url': url }, axes(point, id), button);
    button.addEventListener('click', () => {
        openPicker ??= createPicker();
        openPicker(controls);
    });
    return node('div', { class: 'tr-media-setting', role: 'group', 'aria-label': label },
        node('span', { class: 'name' }, label), controls);
}

// Both WordPress media frames create this Backbone view for the selected
// attachment. Retain its form and save handler, including other plugins' fields.
const views = wp.media?.view;
if (views?.AttachmentCompat) {
    const Compat = views.AttachmentCompat;
    views.AttachmentCompat = Compat.extend({
        render() {
            Compat.prototype.render.apply(this, arguments);
            this.$el.children('.tr-media-setting').remove();
            const model = this.model;
            if (model.get('type') === 'image' && model.get('nonces')?.update) {
                const field = focalField(model.id, model.get('url'), model.get('trFocalPoint'));
                // Use Image can be clicked before WordPress finishes its AJAX save.
                field.addEventListener('change', () => {
                    const [x, y] = field.querySelectorAll('input');
                    model.set('trFocalPoint', { x: x.valueAsNumber, y: y.valueAsNumber }, { silent: true });
                });
                this.el.prepend(field);
            }
            return this;
        },
    });
}

const attachment = window.trMediaAttachment;
if (attachment) {
    // The media popups already use the small button for Copy URL.
    document.querySelector('.copy-attachment-url.edit-media')?.classList.add('button-small');
    document.querySelector('.wp_attachment_details #attachment_caption')?.closest('p')?.before(
        focalField(attachment.id, attachment.url, attachment.point)
    );
}

function instructions() {
    const help = node('p', { id: 'tr-media-focal-help' },
        __('Click or drag on the small image in the top left to choose what stays in view. Drag the right edge to preview the crop.', 'typerocket-domain'));
    const text = __('Your theme developer must add focal point support for this setting to affect your site. The same point applies to all screen sizes.', 'typerocket-domain');
    if (!HTMLElement.prototype.showPopover) {
        help.append(' ', text);
        return help;
    }

    const label = __('When does this focal point apply?', 'typerocket-domain');
    const id = 'tr-focal-tip';
    const tip = node('span', { class: 'wp-tooltip wp-is-toggletip tr-label-with-tooltip' },
        node('button', { type: 'button', class: 'wp-tooltip__toggle', popovertarget: id,
            'aria-label': label, 'aria-haspopup': 'dialog' },
            node('span', { class: 'dashicons dashicons-editor-help', 'aria-hidden': 'true' })),
        node('span', { class: 'wp-tooltip__bubble wp-tooltip__hint', popover: 'hint', 'aria-hidden': 'true' }, label),
        node('span', { id, class: 'wp-tooltip__bubble', popover: 'auto', role: 'dialog', 'aria-label': label, tabindex: -1, autofocus: '' },
            node('span', { class: 'wp-tooltip__text' }, text),
            node('button', { type: 'button', class: 'wp-tooltip__close', popovertarget: id, popovertargetaction: 'hide',
                'aria-label': __('Close help', 'typerocket-domain') },
                node('span', { class: 'dashicons dashicons-no-alt', 'aria-hidden': 'true' }))));
    bindTooltipHint(tip.querySelector('button'), tip.querySelector('.wp-tooltip__hint'), tip.querySelector('[popover="auto"]'));
    help.append('\u00a0', tip);
    return help;
}

// Build one dialog on first use. Draft changes never reach the attachment form.
function createPicker() {
    const close = node('button', {
        type: 'button', class: 'button-link tr-media-close', 'aria-label': __('Close', 'typerocket-domain'),
    }, node('span', { class: 'dashicons dashicons-no-alt', 'aria-hidden': 'true' }));
    const dialog = node('dialog', {
        class: 'tr-media-dialog', 'aria-labelledby': 'tr-media-focal-title', 'aria-describedby': 'tr-media-focal-help',
    }, node('form', { method: 'dialog' },
        node('header', {},
            node('h2', { id: 'tr-media-focal-title' }, __('Pick Focal Point', 'typerocket-domain')),
            close),
        instructions(),
        node('div', { class: 'tr-media-stage' },
            node('div', { class: 'tr-media-crop' },
                node('img', { class: 'tr-media-cover', alt: '' }),
                node('div', { class: 'tr-media-original' },
                    node('img', { draggable: 'false', alt: __('Original image', 'typerocket-domain') })),
                node('div', { class: 'tr-media-resize tr-focal-grip', tabindex: 0, role: 'slider', 'aria-label': __('Resize preview width', 'typerocket-domain') }),
                node('button', { type: 'button', class: 'tr-media-width tr-focal-readout',
                    'aria-label': __('Reset preview width', 'typerocket-domain'), title: __('Reset preview width', 'typerocket-domain') },
                    node('span', {}), node('span', { class: 'dashicons dashicons-image-rotate', 'aria-hidden': 'true' })))),
        node('footer', {}, axes(),
            node('div', { class: 'tr-media-actions' },
                node('button', { class: 'button tr-media-cancel', type: 'button' }, __('Cancel', 'typerocket-domain')),
                node('button', { class: 'button button-primary', type: 'submit' }, __('Apply', 'typerocket-domain'))))));

    const stage = dialog.querySelector('.tr-media-stage');
    const crop = dialog.querySelector('.tr-media-crop');
    const original = dialog.querySelector('.tr-media-original');
    const edge = dialog.querySelector('.tr-media-resize');
    const reset = dialog.querySelector('.tr-media-width');
    const [x, y] = dialog.querySelectorAll('input');
    let field;
    let width;
    const clamp = (value, min, max) => Math.max(min, Math.min(Math.round(value), max));

    function position() {
        if (!x.validity.valid || !y.validity.valid) return;
        crop.style.setProperty('--tr-x', x.valueAsNumber + '%');
        crop.style.setProperty('--tr-y', y.valueAsNumber + '%');
    }

    function resize() {
        const max = stage.clientWidth;
        const min = Math.min(max, original.offsetWidth + 128);
        const current = clamp(width ?? max, min, max);
        crop.style.width = current + 'px';
        edge.setAttribute('aria-valuemin', min);
        edge.setAttribute('aria-valuemax', max);
        edge.setAttribute('aria-valuenow', current);
        edge.setAttribute('aria-valuetext', current + ' px');
        reset.firstElementChild.textContent = current + 'px';
        reset.disabled = current === max;
        edge.hidden = min === max;
    }

    const observer = new ResizeObserver(resize);
    function open(selected) {
        field = selected;
        const inputs = field.querySelectorAll('input');
        x.value = inputs[0].value;
        y.value = inputs[1].value;
        position();
        width = null;
        for (const img of dialog.querySelectorAll('img')) img.src = field.dataset.url;
        document.body.append(dialog);
        dialog.showModal();
        resize();
        observer.observe(stage);
        observer.observe(original);
    }

    dialog.addEventListener('input', position);
    dialog.addEventListener('keydown', event => event.stopPropagation());
    close.addEventListener('click', () => dialog.close());
    dialog.querySelector('.tr-media-cancel').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        observer.disconnect();
        for (const img of dialog.querySelectorAll('img')) img.removeAttribute('src');
        field = null;
        dialog.remove();
    });
    dialog.addEventListener('submit', event => {
        event.preventDefault();
        const target = field;
        dialog.close();
        if (!target?.isConnected) return;
        const [left, top] = target.querySelectorAll('input');
        if (left.value === x.value && top.value === y.value) return;
        left.value = x.valueAsNumber;
        top.value = y.valueAsNumber;
        // One change saves both axes via WordPress AttachmentCompat. Edit Media
        // instead submits the same values with its regular Update button.
        left.dispatchEvent(new Event('change', { bubbles: true }));
    });

    function drag(element, update) {
        element.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0) return;
            element.setPointerCapture(event.pointerId);
            update(event);
        });
        element.addEventListener('pointermove', event => {
            if (element.hasPointerCapture(event.pointerId)) update(event);
        });
    }

    drag(original, event => {
        const box = original.getBoundingClientRect();
        x.value = clamp((event.clientX - box.left) * 100 / box.width, 0, 100);
        y.value = clamp((event.clientY - box.top) * 100 / box.height, 0, 100);
        position();
    });
    let edgeOffset;
    drag(edge, event => {
        if (event.type === 'pointerdown') {
            edgeOffset = crop.offsetWidth - event.clientX;
            return;
        }
        width = event.clientX + edgeOffset;
        resize();
    });
    edge.addEventListener('keydown', event => {
        const step = event.shiftKey ? 50 : 10;
        switch (event.key) {
            case 'Home': width = 0; break;
            case 'End': width = null; break;
            case 'ArrowRight': case 'ArrowUp': width = crop.offsetWidth + step; break;
            case 'ArrowLeft': case 'ArrowDown': width = crop.offsetWidth - step; break;
            default: return;
        }
        event.preventDefault();
        resize();
    });
    reset.addEventListener('click', () => {
        width = null;
        resize();
        edge.focus();
    });
    return open;
}
