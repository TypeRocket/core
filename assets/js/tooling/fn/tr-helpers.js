const $ = window.jQuery;

export const tr_hash = (function() {
    let id = 0;

    return function() { return (new Date).getTime() + '' + id++; };  // Return and increment
})();

export function tr_editor_height() {
    $('.wp-editor-wrap').each(function() {
        let editor_iframe = $(this).find('iframe');
        if (editor_iframe.height() < 30) {
            editor_iframe.css({
                'height': 'auto'
            });
        }
    });
}

export function tr_esc_html(string) {
    var entityMap = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
        '/': '&#x2F;',
        '`': '&#x60;',
        '=': '&#x3D;'
    };

    return String(string).replace(/[&<>"'`=\/]/g, function (s) {
        return entityMap[s];
    })
}

export function tr_max_len(el) {
    let $that, length;
    $that = $(el);
    length = [...$that.val()].length;
    return parseInt($that.attr('maxlength')) - length;
}

export function tr_set_field_button_label($button, label) {
    $button.attr('value', label).children('.tr-field-button-label').text(label);
}

export function tr_add_button_toggle_limit($add, hide) {
    $add.toggleClass('disabled', hide);
    tr_set_field_button_label($add, $add.attr(hide ? 'data-limit' : 'data-add'));
}

export function tr_apply_repeater_callbacks($group_template) {
    let ri = 0;
    while (TypeRocket.repeaterCallbacks.length > ri) {
        if (typeof TypeRocket.repeaterCallbacks[ri] === 'function') {
            TypeRocket.repeaterCallbacks[ri]($group_template);
        }
        ri++;
    }

    return $group_template;
}

export function tr_replace_repeater_hash($group_template, replacement_id, owner) {
    const hash = tr_hash();
    // Qualify the key in input names, dot paths and generated label IDs.
    // Replacing a bare numeric index can rewrite a parent key or the field ID.
    const path = owner?.split('.').slice(1);
    const prefixes = path && ['[' + path.join('][') + '][', path.join('.') + '.', path.join('_') + '_'];
    const nameParse = value => {
        if (!prefixes) return value.replace(replacement_id, hash);
        for (const prefix of prefixes) {
            const key = prefix + replacement_id;
            if (value.includes(key)) return value.replace(key, () => prefix + hash);
        }
        return value;
    };

    const rewrite = (selector, attribute) => {
        $group_template.find(selector).each(function() {
            this.setAttribute(attribute, nameParse(this.getAttribute(attribute)));
        });
    };
    rewrite('[data-tr-context]', 'data-tr-context');
    rewrite('[data-tr-field]', 'data-tr-field');
    rewrite('[data-tr-group]', 'data-tr-group');
    rewrite('[id^="tr_field_"], .tr-form-field-help[id]', 'id');
    rewrite('.tr-label[for], .tr-toggle-box-label[for]', 'for');
    rewrite('.tr-label[aria-describedby], .tr-toggle-box-label[aria-describedby]', 'aria-describedby');
    rewrite('[name]', 'name');
    $group_template.find('.dev .field span').each(function() {
        $(this).html(nameParse($(this).html()));
    });

    if($group_template.attr('data-tr-component')) {
        $group_template.attr('data-tr-component', 'tr-clone-hash-parent-' + tr_hash())
    }

    $group_template.find('[data-tr-component]').each(function() {
        let lookup = $(this).attr('data-tr-component');
        let hash = 'tr-clone-hash-' + tr_hash();
        let tile = $group_template.find('[data-tr-component-tile='+lookup+']').first();
        $(this).attr('data-tr-component', hash);
        if(tile) {
            tile.attr('data-tr-component-tile', hash);
        }
    });

    // Keep descendant templates masked throughout the rewrite. Only controls in
    // the activated row may acquire a name before the field callbacks run.
    $group_template.find('[data-tr-name]').each(function() {
        const name = nameParse(this.getAttribute('data-tr-name'));
        if (this.closest('.tr-repeater-group-template') || this.matches('.tr-items-list')) {
            this.setAttribute('data-tr-name', name);
        } else {
            this.setAttribute('name', name);
            this.removeAttribute('data-tr-name');
        }
    });

    tr_apply_repeater_callbacks($group_template);
}
