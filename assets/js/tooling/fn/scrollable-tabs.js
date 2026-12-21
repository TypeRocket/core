const { __ } = wp.i18n;
const $ = window.jQuery;
const tabList = '.tr-tabbed-top > .tr-tabbed-sections > .tr-tabs';

function scrollButton(list, edge, icon, label) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'tr-tab-scroll tr-tab-scroll-' + edge;
    button.setAttribute('aria-label', label);

    const glyph = document.createElement('span');
    glyph.className = 'dashicons dashicons-arrow-' + icon + '-alt2';
    glyph.setAttribute('aria-hidden', 'true');
    button.append(glyph);
    edge === 'start' ? list.before(button) : list.after(button);

    return button;
}

function revealTab(list, link) {
    const viewport = list.getBoundingClientRect();
    const tab = link.getBoundingClientRect();
    if (tab.left < viewport.left) {
        list.scrollBy({ left: tab.left - viewport.left, behavior: 'instant' });
    } else if (tab.right > viewport.right) {
        list.scrollBy({ left: tab.right - viewport.right, behavior: 'instant' });
    }
}

function dragToScroll(list) {
    let drag;
    let dragged = false;

    list.addEventListener('pointerdown', event => {
        if (drag) {
            return;
        }
        dragged = false;
        // Touch scrolling stays native, including momentum and vertical gestures.
        if (event.pointerType === 'mouse' && event.button === 0 && list.scrollWidth > list.clientWidth + 1) {
            drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
        }
    });

    list.addEventListener('pointermove', event => {
        if (drag?.id !== event.pointerId) {
            return;
        }

        const distance = event.clientX - drag.x;
        if (!dragged) {
            if (Math.abs(distance) < 6 || Math.abs(distance) < Math.abs(event.clientY - drag.y)) {
                return;
            }

            drag.start = list.scrollLeft;
            dragged = true;
            list.setPointerCapture(event.pointerId);
            list.classList.add('tr-tabs-dragging');
        }

        list.scrollLeft = drag.start - distance;
    });

    const finish = event => {
        if (drag?.id === event.pointerId) {
            drag = undefined;
            list.classList.remove('tr-tabs-dragging');
        }
    };
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(type => list.addEventListener(type, finish));

    list.addEventListener('pointerleave', event => {
        if (!dragged) {
            finish(event);
        }
    });

    list.addEventListener('dragstart', event => {
        if (drag) {
            event.preventDefault();
        }
    });

    // Release can generate a click. Leave keyboard activation and ordinary clicks alone.
    list.addEventListener('click', event => {
        if (dragged && event.detail !== 0) {
            event.preventDefault();
            event.stopPropagation();
            dragged = false;
        }
    }, true);
}

function enhance(list) {
    const strip = list.parentElement;
    const start = scrollButton(list, 'start', 'left', __('Scroll tabs backward', 'typerocket-domain'));
    const end = scrollButton(list, 'end', 'right', __('Scroll tabs forward', 'typerocket-domain'));
    let viewportWidth = 0;

    dragToScroll(list);

    function updateButtons() {
        // In RTL, scrollLeft moves from zero to a negative value.
        const position = Math.abs(list.scrollLeft);
        start.setAttribute('aria-disabled', String(position <= 1));
        end.setAttribute('aria-disabled', String(position >= list.scrollWidth - list.clientWidth - 1));
    }

    for (const [button, direction] of [[start, -1], [end, 1]]) {
        button.addEventListener('click', () => {
            if (button.getAttribute('aria-disabled') === 'true') {
                return;
            }

            const rtl = getComputedStyle(list).direction === 'rtl';
            const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            list.scrollBy({
                left: direction * (rtl ? -1 : 1) * Math.max(1, list.clientWidth * 0.8),
                behavior: reduceMotion ? 'instant' : 'smooth',
            });
        });
    }

    list.addEventListener('scroll', updateButtons, { passive: true });
    list.addEventListener('focusin', event => {
        if (viewportWidth && event.target.matches('.tr-tab-link')) {
            revealTab(list, event.target);
        }
    });

    return needsScroll => {
        strip.classList.toggle('tr-tabs-overflow', needsScroll);

        const width = needsScroll ? list.clientWidth : 0;
        if (width && width !== viewportWidth) {
            const tab = list.querySelector(':scope > li > .tr-tab-link:focus')
                ?? list.querySelector(':scope > .active > .tr-tab-link');
            if (tab) {
                revealTab(list, tab);
            }
        }

        viewportWidth = width;
        if (width) {
            updateButtons();
        }
    };
}

export function scrollableTabs() {
    if (!window.ResizeObserver) {
        return;
    }

    const instances = new WeakMap();
    const observed = new WeakSet();
    const pending = new Set();

    function update(list) {
        if (!list.isConnected || list.closest('.tr-repeater-group-template')) {
            return;
        }

        const strip = list.parentElement;
        if (!instances.has(list)) {
            // Cloning a live row copies its markup, including any generated controls.
            strip.querySelectorAll(':scope > .tr-tab-scroll').forEach(button => button.remove());
            strip.classList.remove('tr-tabs-overflow');
            list.classList.remove('tr-tabs-dragging');
            instances.set(list, null);
        }

        for (const element of [list, ...list.children]) {
            if (!observed.has(element)) {
                resize.observe(element);
                observed.add(element);
            }
        }

        // Measure against the entire strip so the arrow gutters cannot keep it in overflow.
        const needsScroll = strip.clientWidth > 0 && list.scrollWidth > strip.clientWidth + 1;
        if (needsScroll && !instances.get(list)) {
            instances.set(list, enhance(list));
        }
        instances.get(list)?.(needsScroll);
    }

    function schedule(list) {
        if (!pending.size) {
            window.requestAnimationFrame(() => {
                pending.forEach(update);
                pending.clear();
            });
        }
        pending.add(list);
    }

    const resize = new ResizeObserver(entries => {
        for (const { target } of entries) {
            const list = target.closest(tabList);
            if (list && target.isConnected) {
                schedule(list);
            } else {
                resize.unobserve(target);
                observed.delete(target);
            }
        }
    });

    const initialize = scope => $(scope).find(tabList).addBack(tabList).each(function() {
        if (!this.closest('.tr-repeater-group-template')) {
            // Repeaters run callbacks before inserting their clones.
            schedule(this);
        }
    });
    initialize(document);
    TypeRocket.repeaterCallbacks.push(initialize);

    // Stop observing removed rows, including tab lists already hidden at removal.
    new MutationObserver(records => {
        for (const { removedNodes } of records) {
            for (const node of removedNodes) {
                if (node.nodeType !== Node.ELEMENT_NODE || node.isConnected) {
                    continue;
                }
                $(node).find('.tr-tabs, .tr-tabs > li').addBack('.tr-tabs, li').each(function() {
                    if (observed.delete(this)) {
                        resize.unobserve(this);
                    }
                });
            }
        }
    }).observe(document.body, { childList: true, subtree: true });
}
