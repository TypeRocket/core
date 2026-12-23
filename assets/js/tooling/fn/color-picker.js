const $ = window.jQuery;

const { __ } = wp.i18n;

function splitHex(value) {
    const hex = (value || '').replace(/^#/, '');
    if (!/^(?:[a-f0-9]{3}|[a-f0-9]{6}|[a-f0-9]{8})$/i.test(hex)) return ['', 255];
    const rgb = hex.length === 3 ? hex.replace(/./g, '$&$&') : hex.slice(0, 6);
    return ['#' + rgb, hex.length === 8 ? parseInt(hex.slice(6), 16) : 255];
}

function alphaPicker(field) {
    const $field = $(field);
    if ($field.data('trAlphaReady')) return;
    $field.data('trAlphaReady', true);

    // The named input owns the full value. Rebuild only the unnamed Iris UI on clones.
    const $wrap = $field.parent();
    $wrap.children('.wp-picker-container').remove();
    let [rgb, alpha] = splitHex(field.value);
    const [defaultRgb, defaultAlpha] = splitHex(field.dataset.defaultColor);
    const locked = field.disabled || field.readOnly;
    const $picker = $('<input type="text" class="tr-color-picker">').val(rgb).appendTo($wrap);
    const $label = $('<label class="tr-color-opacity">').text(__('Opacity', 'typerocket-domain'));
    const $slider = $('<input type="range" min="0" max="100" />').appendTo($label);
    const $percent = $('<span aria-hidden="true">').appendTo($label);

    function sync() {
        const percent = Math.round(alpha * 100 / 255);
        const value = rgb && alpha < 255 ? rgb + alpha.toString(16).padStart(2, '0') : rgb;
        $slider.val(percent).attr('aria-valuetext', percent + '%').prop('disabled', locked || !rgb);
        $percent.text(percent + '%');
        $wrap.css('--tr-alpha-rgb', rgb || 'transparent').css('--tr-alpha-color', value || 'transparent');
        if (field.value !== value) $field.val(value).trigger('input').trigger('change');
    }

    $picker.wpColorPicker({
        palettes: window[field.dataset.palette],
        defaultColor: defaultRgb || false,
        change(event, ui) {
            [rgb] = splitHex(ui.color.toString());
            sync();
        },
        clear() {
            rgb = '';
            alpha = 255;
            sync();
        }
    });
    field.type = 'hidden';
    $label.insertBefore($wrap.find('.wp-picker-holder'));
    $slider.on('input change', function() {
        alpha = Math.round(this.valueAsNumber * 255 / 100);
        sync();
    });
    $wrap.find('.wp-picker-default').on('click', () => {
        rgb = defaultRgb;
        alpha = defaultAlpha;
        sync();
    });
    if (locked) $wrap.find('button, .wp-color-picker, .wp-picker-default, .wp-picker-clear').prop('disabled', true);
    sync();
}

export function color_picker(obj) {
    if ($.isFunction($.fn.wpColorPicker)) {
        $(obj).find('.tr-color-picker[name]').each(function() {
            if (this.parentElement.classList.contains('tr-color-alpha')) {
                alphaPicker(this);
                return;
            }

            var pal, settings, el, pc;
            el = $(this);

            if(el.hasClass('wp-color-picker')) {
                pc = el.parent().parent().parent().parent();
                el = el.clone().off().removeClass('wp-color-picker');
                $(this).parent().parent().parent().off().remove();
                pc.append(el);
            }

            pal = $(this).data('palette');
            settings = {
                palettes: window[pal]
            };
            el.wpColorPicker(settings);
        });
    }
}