import { tr_add_button_toggle_limit } from './fn/tr-helpers.js';

const { __ } = wp.i18n;

;jQuery(document).ready(function($) {

    // Switch local views without submitting the active option.
    $(document).on('click keydown', '.tr-button-group .tr-button-option button', function (event) {
        const group = this.closest('.tr-button-group');
        const buttons = Array.from(group.querySelectorAll('button'));
        let index = buttons.indexOf(this);
        if (event.type === 'keydown') {
            const direction = getComputedStyle(group).direction === 'rtl' ? -1 : 1;
            switch (event.key) {
                case 'ArrowRight': index += direction; break;
                case 'ArrowLeft': index -= direction; break;
                case 'ArrowDown': index++; break;
                case 'ArrowUp': index--; break;
                case 'Home': index = 0; break;
                case 'End': index = buttons.length - 1; break;
                default: return;
            }
            event.preventDefault();
        }
        const selected = buttons[(index + buttons.length) % buttons.length];
        for (const button of buttons) {
            button.tabIndex = button === selected ? 0 : -1;
            button.setAttribute('aria-checked', String(button === selected));
        }
        selected.focus({ preventScroll: true });

        $(group).trigger('tr-view-change', [selected]);
    });

    $(document).on('tr-view-change', '.tr-image-modes .tr-button-group', function (event, selected) {
        const modes = this.closest('.tr-image-modes');
        for (const view of modes.querySelectorAll('.tr-image-variant')) {
            view.hidden = view.dataset.mode !== selected.value;
        }
        updateImageSync(modes);
    });

    function imageActions(preview) {
        const edit = preview.querySelector('.tr-image-edit');
        if (!edit || edit.closest('.tr-image-actions')) return;

        const mode = preview.closest('.tr-image-variant')?.dataset.mode;
        const replace = {
            light: __('Replace image for light mode', 'typerocket-domain'),
            dark: __('Replace image for dark mode', 'typerocket-domain')
        };
        const remove = {
            light: __('Remove image for light mode', 'typerocket-domain'),
            dark: __('Remove image for dark mode', 'typerocket-domain')
        };
        const action = (name, icon, label) => $('<button>', {
            type: 'button', class: 'tr-image-' + name + ' dashicons dashicons-' + icon,
            title: label, 'aria-label': label
        });
        $('<div>', { class: 'tr-image-actions' }).append(
            edit,
            action('replace', 'update-alt', replace[mode] || __('Replace image', 'typerocket-domain')),
            action('remove', 'no-alt', remove[mode] || __('Remove image', 'typerocket-domain'))
        ).appendTo(preview);
    }

    function updateImageSync(modes) {
        const active = modes.querySelector('.tr-image-variant:not([hidden])');
        modes.querySelector('.tr-image-sync').disabled = !active.querySelector('img');
    }

    function clearImageFeedback(modes) {
        clearTimeout($.data(modes, 'imageTimer'));
        modes.querySelectorAll('.tr-image-updated').forEach(item => item.classList.remove('tr-image-updated'));
        modes.querySelector('.tr-image-status').textContent = '';
    }

    function imageFeedback(modes, targets) {
        clearImageFeedback(modes);
        updateImageSync(modes);
        for (const { mode, preview } of targets) {
            modes.querySelector('.tr-button-option button[value="' + mode + '"]').classList.add('tr-image-updated');
            preview.classList.add('tr-image-updated');
        }
        modes.querySelector('.tr-image-status').textContent = targets.length === 2
            ? __('Updated both light and dark images.', 'typerocket-domain')
            : targets[0].mode === 'dark' ? __('Updated the dark image.', 'typerocket-domain')
                : __('Updated the light image.', 'typerocket-domain');
        $.data(modes, 'imageTimer', setTimeout(() => clearImageFeedback(modes), 1000));
    }

    const initializeImages = root => {
        $(root).find('.tr-image-single').each((_, item) => {
            if (!item.closest('.tr-repeater-group-template')) imageActions(item);
        });
        $(root).find('.tr-image-modes').each((_, modes) => {
            if (modes.closest('.tr-repeater-group-template') || $.data(modes, 'trImageReady')) return;
            $.data(modes, 'trImageReady', true);
            clearImageFeedback(modes);
            updateImageSync(modes);
        });
    };
    initializeImages(document);
    TypeRocket.repeaterCallbacks.push(initializeImages);

    function imageTargets(button) {
        const modes = button.closest('.tr-image-modes');
        if (!modes) return [{ input: button.parentElement.previousElementSibling, preview: button.parentElement.nextElementSibling }];
        return Array.from(modes.querySelectorAll('.tr-image-variant'), variant => ({
            input: variant.querySelector('.image-picker'),
            preview: variant.querySelector('.tr-image-picker-placeholder'),
            mode: variant.dataset.mode,
            active: !variant.hidden
        }));
    }

    function applyImage(target, id, image, edit) {
        target.preview.replaceChildren(image.cloneNode(true), edit.cloneNode(true));
        imageActions(target.preview);
        $(target.input).val(id).trigger('change');
    }

    $(document).on('click', '.tr-image-sync', function () {
        const targets = imageTargets(this);
        const active = targets.find(target => target.active);
        const image = active.preview.querySelector('img');
        if (!image) return;
        applyImage(targets.find(target => !target.active), active.input.value, image, active.preview.querySelector('.tr-image-edit'));
        imageFeedback(this.closest('.tr-image-modes'), targets);
    });

    let set_image_uploader = function(button, default_size) {
        let btnTitle, temp_frame, title, typeInput, editText;
        default_size = default_size || 'thumbnail';
        title = __('Select an Image', 'typerocket-domain');
        const modes = button.closest('.tr-image-modes');
        const targets = imageTargets(button);
        const initial = targets.every(({ input }) => !input.value || input.value === '0');
        const selected = initial ? targets : targets.filter(target => target.active !== false);
        btnTitle = __('Use Image', 'typerocket-domain');
        if (modes) {
            btnTitle = initial ? __('Insert for both modes', 'typerocket-domain')
                : selected[0].mode === 'dark' ? __('Insert new dark image', 'typerocket-domain')
                    : __('Insert new light image', 'typerocket-domain');
        }
        editText = __('Edit', 'typerocket-domain');
        typeInput = 'image';
        temp_frame = wp.media({
            title: title,
            button: {
                text: btnTitle
            },
            library: {
                type: typeInput
            },
            multiple: false
        });
        temp_frame.uploader.options.uploader.params.allowed_mime_types = 'image';
        temp_frame.on('select', function() {
            const attachment = temp_frame.state().get('selection').first()?.toJSON();
            if (!attachment) return;

            const sizes = attachment.sizes;
            const image = sizes?.[button.dataset.size] || sizes?.[default_size] || sizes?.full || attachment;
            const url = window.trUtil.makeUrlHttpsMaybe(image.url);
            const edit = $('<a>', {
                tabindex: '0',
                class: 'dashicons dashicons-edit tr-image-edit',
                title: editText,
                'aria-label': editText,
                target: '_blank',
                href: window.trHelpers.admin_uri + '/post.php?post=' + attachment.id + '&action=edit'
            });
            const img = $('<img>').attr({ src: url, width: image.width, height: image.height, alt: attachment.alt || '' });
            for (const target of selected) applyImage(target, attachment.id, img[0], edit[0]);
            if (modes) imageFeedback(modes, selected);
        });
        wp.media.frames.image_frame = temp_frame;
        wp.media.frames.image_frame.open();
    };

    let set_bg_uploader = function(button, field, default_size) {
        let btnTitle, temp_frame, title, typeInput;
        default_size = default_size || 'full';
        title = __('Select an Image', 'typerocket-domain');
        btnTitle = __('Use Image', 'typerocket-domain');
        typeInput = 'image';
        temp_frame = wp.media({
            title: title,
            button: {
                text: btnTitle
            },
            library: {
                type: typeInput
            },
            multiple: false
        });
        temp_frame.uploader.options.uploader.params.allowed_mime_types = 'image';
        temp_frame.on('select', function() {
            const attachment = temp_frame.state().get('selection').first()?.toJSON();
            if (!attachment) return;

            const size = button.data('size') || default_size;
            const image = attachment.sizes?.[size] || attachment.sizes?.full || attachment;
            const url = window.trUtil.makeUrlHttpsMaybe(image.url);
            const container = field.closest('.tr-image-field-background');
            container.style.setProperty('--tr-image-field-bg-src', `url(${JSON.stringify(url)})`);
            $(container).find('.tr-image-background-placeholder').empty().append(
                $('<img>', { src: url, alt: '', draggable: false })
            );
            $(field).val(attachment.id);
            // A null point means center. An absent key keeps the old behavior
            // when the Media Library integration is disabled or unavailable.
            if (attachment.trFocalPoint !== undefined) {
                const point = attachment.trFocalPoint;
                positionPoint($(container).find('.tr-position-inputs input'), point?.x ?? 50, point?.y ?? 50, true);
            }
            $(field).trigger('change');
        });
        wp.media.frames.image_frame = temp_frame;
        wp.media.frames.image_frame.open();
    };

    let set_file_uploader = function(button, field) {
        var btnTitle, temp_frame, title, typeInput, options;
        title = __('Select a File', 'typerocket-domain');
        btnTitle = __('Use File', 'typerocket-domain');
        typeInput = button.data('type'); // https://codex.wordpress.org/Function_Reference/get_allowed_mime_types
        options = {
            title: title,
            button: {
                text: btnTitle
            },
            library: {
                type: typeInput
            },
            multiple: false
        };
        temp_frame = wp.media(options);
        if(options.library.type) {
          temp_frame.uploader.options.uploader.params.allowed_mime_types = options.library.type;
        }
        temp_frame.on('select', function() {
            const selected = temp_frame.state().get('selection').first();
            if (!selected) return;

            const attachment = selected.toJSON();
            const url = new URL(attachment.url, document.baseURI);
            if (!['http:', 'https:'].includes(url.protocol)) return;

            let path = url.pathname;
            try { path = decodeURIComponent(path); } catch { /* Keep malformed escapes literal. */ }
            const extension = path.match(/\.([a-z0-9]+)$/i)?.[1].toLowerCase();
            const icons = window.trFileIcons || {};
            const icon = Object.hasOwn(icons, extension) ? icons[extension] : 'media-default';
            const link = $('<a>', { target: '_blank', rel: 'noopener', href: url.href }).append(
                $('<span>', { class: 'dashicons dashicons-' + icon, 'aria-hidden': 'true' }),
                $('<span>').text(attachment.url)
            );
            $(button).parent().next().empty().append(link);
            $(field).val(attachment.id).trigger('change');
        });
        wp.media.frames.file_frame = temp_frame;
        wp.media.frames.file_frame.open();
    };

    function updateGallery(list) {
        const count = list.children.length;
        const limit = Number(list.dataset.limit);
        const controls = list.previousElementSibling;
        const input = controls.previousElementSibling;
        // Older Pro markup put the status after the gallery.
        const status = input.previousElementSibling?.matches('.tr-gallery-count')
            ? input.previousElementSibling : list.nextElementSibling;
        if (status?.matches('.tr-gallery-count')) {
            status.textContent = wp.i18n.sprintf(status.dataset.format, count, limit);
        }
        if (list.hasAttribute('data-limit')) {
            const add = controls.querySelector('.tr-gallery-picker-button');
            add.disabled = count >= limit;
            if (add.hasAttribute('data-add')) tr_add_button_toggle_limit($(add), add.disabled);
        }
        $(input).trigger('change');
    }

    let set_gallery_uploader = function(button, list) {
        var btnTitle, temp_frame, title, editText;
        title = __('Select Images', 'typerocket-domain');
        btnTitle = __('Use Images', 'typerocket-domain');
        editText = __('Edit', 'typerocket-domain');
        temp_frame = wp.media({
            title: title,
            button: {
                text: btnTitle
            },
            library: {
                type: 'image'
            },
            multiple: 'toggle'
        });
        temp_frame.uploader.options.uploader.params.allowed_mime_types = 'image';
        temp_frame.on('select', function() {
            var attachment, field, i, item, l, use_url, height, width, size, btn, edit, thumb_url;
            attachment = temp_frame.state().get('selection').toJSON();
            const remaining = Number(list.dataset.limit) - list.children.length;
            if (attachment.length > remaining) {
                window.alert(wp.i18n.sprintf(__('Select at most %d more images.', 'typerocket-domain'), remaining));
                return;
            }
            l = attachment.length;
            i = 0;
            while (i < l) {
                btn = $(button);
                field = btn.parent().prev().clone();
                use_url = '';
                thumb_url = '';
                size = btn.data('size') ? btn.data('size') : 'thumbnail';

                if(attachment[i].sizes !== undefined) {
                    if (attachment[i].sizes[size] === undefined) {
                        size = 'full';
                    }

                    thumb_url = attachment[i].sizes[size].url;
                    height = attachment[i].sizes[size].height;
                    width = attachment[i].sizes[size].width;
                } else {
                    thumb_url = attachment[i].url;
                    height = '';
                    width = '';
                }

                use_url = thumb_url;
                edit = '<a tabindex="0" class="dashicons dashicons-edit tr-image-edit" target="_blank" title="' + editText +'" href="'+ window.trHelpers.admin_uri + '/post.php?post=' + attachment[i].id +'&action=edit"></a>';
                item = $('<li tabindex="0" class="tr-gallery-item tr-image-picker-placeholder"><a tabindex="0" class="dashicons dashicons-no-alt tr-gallery-remove" title="Remove Image"></a>'+edit+'<img height="' + height + '" width="' + width + '" src="' + use_url + '"/></li>');
                $(item).append(field.val(attachment[i].id).attr('name', field.attr('name') + '[]')).trigger('change');
                $(list).append(item);
                i++;
            }
            updateGallery(list);
        });
        wp.media.frames.gallery_frame = temp_frame;
        wp.media.frames.gallery_frame.open();
        return false;
    };

    let clear_gallery = function(button, field) {
        if (confirm(__('Remove all images?', 'typerocket-domain'))) {
            $(field).html('');
            updateGallery(field);
        }
    };

    let clear_media = function(button, field) {
        $(button).parent().next().empty();
        $(field).val('').trigger('change');
    };

    let clear_media_bg = function(button, field) {
        const container = field.closest('.tr-image-field-background');
        container.style.setProperty('--tr-image-field-bg-src', 'none');
        $(container).find('.tr-image-background-placeholder').empty();
        $(field).val('').trigger('change');
    };

    // image
    $(document).on('click', '.tr-image-picker-button', function() {
        set_image_uploader(this);
    });

    $(document).on('click', '.tr-image-picker-clear', function () {
        const { input, preview } = imageTargets(this).find(target => target.active !== false);
        $(preview).empty();
        const dark = input.closest('.tr-image-variant')?.dataset.mode === 'dark';
        $(input).val(dark ? '0' : '').trigger('change');
        const modes = this.closest('.tr-image-modes');
        if (modes) {
            clearImageFeedback(modes);
            updateImageSync(modes);
        }
    });

    $(document).on('click', '.tr-image-actions button', function () {
        const controls = this.closest('.tr-image-modes')?.querySelector('.button-group')
            || this.closest('.tr-image-picker-placeholder').previousElementSibling;
        const action = this.classList.contains('tr-image-remove') ? '.tr-image-picker-clear' : '.tr-image-picker-button';
        const button = controls.querySelector(action);
        button.focus({ preventScroll: true });
        button.click();
    });

    // file
    $(document).on('click', '.tr-file-picker-button', function() {
        set_file_uploader($(this), $(this).parent().prev()[0]);
    });

    $(document).on('click', '.tr-file-picker-clear', function() {
        clear_media($(this), $(this).parent().prev()[0]);
    });

    // background
    $(document).on('click', '.tr-image-bg-picker-button', function() {
        set_bg_uploader($(this), $(this).parent().prev()[0]);
    });

    $(document).on('click', '.tr-image-bg-picker-clear', function() {
        clear_media_bg($(this), $(this).parent().prev()[0]);
    });

    const percent = value => Math.max(0, Math.min(100, Math.round(value)));

    function positionPoint(inputs, x, y, commit) {
        inputs.filter('.tr-pos-x').val(percent(x));
        inputs.filter('.tr-pos-y').val(percent(y));
        inputs.trigger('input');
        if (commit) inputs.trigger('change');
    }

    $(document).on('input change', '.tr-pos-x, .tr-pos-y', function (event) {
        if (this.closest('.tr-position-inputs')?.hidden || (this.value === '' && event.type === 'input')) return;
        const value = Number.isFinite(this.valueAsNumber) ? percent(this.valueAsNumber) : 50;
        if (this.valueAsNumber !== value) this.value = value;
        const axis = this.classList.contains('tr-pos-x') ? 'x' : 'y';
        const preview = this.closest('.tr-image-field-background').querySelector('.tr-position-image');
        preview.style.setProperty(`--tr-image-field-bg-${axis}`, value + '%');
    });

    $(document).on('pointerdown pointermove pointerup', '.tr-image-background-placeholder img', function (event) {
        const pointer = event.originalEvent;
        if (!pointer.isPrimary) return;
        if (event.type === 'pointerdown') {
            if (pointer.button !== 0) return;
            this.setPointerCapture(pointer.pointerId);
        } else if (!this.hasPointerCapture(pointer.pointerId)) {
            return;
        }

        const rect = this.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        positionPoint(
            $(this).closest('.tr-image-field-background').find('.tr-position-inputs:not([hidden]) input'),
            (pointer.clientX - rect.left) * 100 / rect.width,
            (pointer.clientY - rect.top) * 100 / rect.height,
            event.type === 'pointerup'
        );
    });

    // gallery
    $(document).on('click', '.tr-gallery-picker-button', function() {
        set_gallery_uploader($(this), $(this).parent().next()[0]);
    });

    $(document).on('click', '.tr-gallery-picker-clear', function() {
        clear_gallery($(this), $(this).parent().next()[0]);
    });

    $(document).on('click', '.tr-gallery-item', function(e) {
        $(this).focus();
    });

    $(document).on('click keydown', '.tr-gallery-remove', function(e) {
        if (e.type === 'keydown' && !['Enter', ' '].includes(e.key)) return;
        e.preventDefault();
        const list = this.closest('.tr-gallery-list');
        $(this).parent().remove();
        updateGallery(list);
    });
});
