/**
 * Shared Font Awesome icon picker.
 *
 * Usage:
 *   IconPicker.open('inputId', 'previewElementId');
 *   IconPicker.open('inputId', null, function (icon) { ... });
 *
 * The chosen class (for example "fa-star") is written to the input's value, the
 * preview element (if given) gets className "fas fa-star", and "input" and
 * "change" events are dispatched on the input. The modal and its styles are
 * created on first use, so pages only need to include this script (Bootstrap 5
 * must already be loaded). Safe to open on top of another Bootstrap modal.
 */
(function (window, document) {
    'use strict';

    var ICON_LIST = [
        // Communication & messaging
        'fa-comments', 'fa-comment', 'fa-envelope', 'fa-paper-plane', 'fa-broadcast-tower',
        'fa-satellite-dish', 'fa-phone', 'fa-terminal', 'fa-server', 'fa-network-wired',
        // Computing & tech
        'fa-desktop', 'fa-laptop', 'fa-microchip', 'fa-cpu', 'fa-code', 'fa-bug',
        'fa-database', 'fa-hdd', 'fa-keyboard', 'fa-mouse', 'fa-memory', 'fa-plug',
        'fa-robot', 'fa-cogs', 'fa-tools', 'fa-wrench', 'fa-screwdriver', 'fa-hammer',
        'fa-linux', 'fa-windows', 'fa-apple', 'fa-android',
        // Science & space
        'fa-rocket', 'fa-satellite', 'fa-globe', 'fa-flask', 'fa-atom', 'fa-dna',
        'fa-microscope', 'fa-star', 'fa-moon', 'fa-sun', 'fa-cloud', 'fa-cloud-sun',
        'fa-meteor', 'fa-temperature-high', 'fa-wind',
        // Arts & entertainment
        'fa-music', 'fa-headphones', 'fa-guitar', 'fa-film', 'fa-tv', 'fa-book',
        'fa-book-open', 'fa-palette', 'fa-paint-brush', 'fa-pen', 'fa-pencil-alt',
        'fa-camera', 'fa-photo-video', 'fa-images', 'fa-theater-masks',
        'fa-gamepad', 'fa-dice', 'fa-chess', 'fa-puzzle-piece',
        // People & community
        'fa-users', 'fa-user-friends', 'fa-handshake', 'fa-hands-helping',
        'fa-comments-dollar', 'fa-bullhorn', 'fa-megaphone', 'fa-vote-yea',
        'fa-landmark', 'fa-flag', 'fa-globe-americas', 'fa-map-marker-alt',
        // Nature & outdoors
        'fa-tree', 'fa-leaf', 'fa-seedling', 'fa-mountain', 'fa-hiking',
        'fa-campground', 'fa-fish', 'fa-paw', 'fa-dog', 'fa-cat', 'fa-crow',
        // Food & drink
        'fa-utensils', 'fa-coffee', 'fa-beer', 'fa-wine-glass', 'fa-pizza-slice',
        'fa-hamburger', 'fa-apple-alt', 'fa-carrot',
        // Health & body
        'fa-heartbeat', 'fa-heart', 'fa-medkit', 'fa-hospital', 'fa-dumbbell',
        'fa-running', 'fa-bicycle', 'fa-swimmer', 'fa-spa',
        // Religion & philosophy
        'fa-place-of-worship', 'fa-cross', 'fa-om', 'fa-star-of-david', 'fa-yin-yang',
        'fa-praying-hands',
        // Reactions & feedback
        'fa-thumbs-up', 'fa-thumbs-down', 'fa-hand-peace', 'fa-hand-spock', 'fa-fire',
        'fa-bolt', 'fa-trophy', 'fa-award', 'fa-medal', 'fa-grin', 'fa-grin-beam',
        'fa-grin-stars', 'fa-grin-tears', 'fa-surprise', 'fa-sad-tear', 'fa-angry',
        'fa-heart-broken', 'fa-lightbulb', 'fa-check', 'fa-times',
        // Misc & admin
        'fa-layer-group', 'fa-th-large', 'fa-th', 'fa-sitemap', 'fa-project-diagram',
        'fa-shield-alt', 'fa-lock', 'fa-key', 'fa-eye', 'fa-search',
        'fa-map', 'fa-compass', 'fa-clock', 'fa-calendar', 'fa-bell',
        'fa-tag', 'fa-tags', 'fa-bookmark', 'fa-thumbtack', 'fa-paperclip',
        'fa-archive', 'fa-box', 'fa-gift', 'fa-shopping-cart',
        'fa-dollar-sign', 'fa-coins', 'fa-chart-bar', 'fa-chart-line',
        'fa-ghost', 'fa-skull', 'fa-hat-wizard', 'fa-magic',
        'fa-laugh', 'fa-smile', 'fa-meh', 'fa-frown',
        'fa-question', 'fa-info-circle', 'fa-exclamation-circle',
        'fa-home', 'fa-building', 'fa-city', 'fa-monument',
        'fa-car', 'fa-train', 'fa-plane', 'fa-ship', 'fa-motorcycle',
        'fa-podcast', 'fa-rss', 'fa-ham'
    ];

    var ICONS = ICON_LIST.filter(function (ic, i) { return ICON_LIST.indexOf(ic) === i; });

    var MODAL_ID = 'iconPickerModal';
    var STYLE_ID = 'iconPickerStyle';

    var targetInput = null;
    var targetPreview = null;
    var targetCallback = null;
    var modalEl = null;

    function tr(key, fallback) {
        return window.t ? window.t(key, {}, fallback) : fallback;
    }

    function ensureStyle() {
        if (document.getElementById(STYLE_ID)) {
            return;
        }
        var style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent =
            '#iconPickerGrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(38px,1fr));gap:4px;}' +
            '.icon-pick-btn{width:38px;height:38px;padding:0;display:flex;align-items:center;' +
            'justify-content:center;font-size:1.1rem;}' +
            '#' + MODAL_ID + '{z-index:1075;}';
        document.head.appendChild(style);
    }

    function ensureModal() {
        if (modalEl) {
            return modalEl;
        }
        ensureStyle();
        modalEl = document.createElement('div');
        modalEl.className = 'modal fade';
        modalEl.id = MODAL_ID;
        modalEl.tabIndex = -1;
        modalEl.setAttribute('aria-hidden', 'true');
        modalEl.innerHTML =
            '<div class="modal-dialog modal-lg">' +
            '<div class="modal-content">' +
            '<div class="modal-header py-2">' +
            '<h6 class="modal-title"><i class="fas fa-icons me-2"></i><span data-icon-picker-title></span></h6>' +
            '<button type="button" class="btn-close btn-sm" data-bs-dismiss="modal"></button>' +
            '</div>' +
            '<div class="modal-body pb-2">' +
            '<input type="text" class="form-control form-control-sm mb-2" id="iconSearch" autocomplete="off">' +
            '<div id="iconPickerGrid" style="max-height:340px;overflow-y:auto;"></div>' +
            '</div></div></div>';
        document.body.appendChild(modalEl);

        modalEl.querySelector('#iconSearch').addEventListener('input', function () {
            renderGrid(this.value.toLowerCase().trim());
        });
        modalEl.querySelector('#iconPickerGrid').addEventListener('click', function (e) {
            var btn = e.target.closest('.icon-pick-btn');
            if (btn) {
                pick(btn.dataset.icon);
            }
        });
        modalEl.addEventListener('shown.bs.modal', function () {
            // Sit above the backdrop of a modal this one was opened from.
            var backdrops = document.querySelectorAll('.modal-backdrop');
            if (backdrops.length) {
                backdrops[backdrops.length - 1].style.zIndex = '1070';
            }
            modalEl.querySelector('#iconSearch').focus();
        });
        modalEl.addEventListener('hidden.bs.modal', function () {
            // Bootstrap clears modal-open when any modal closes; restore it if a parent is still open.
            if (document.querySelector('.modal.show')) {
                document.body.classList.add('modal-open');
            }
        });
        return modalEl;
    }

    function currentValue() {
        var el = targetInput ? document.getElementById(targetInput) : null;
        return el && el.value ? el.value.trim() : '';
    }

    function renderGrid(filter) {
        var current = currentValue();
        var list = filter ? ICONS.filter(function (ic) { return ic.replace('fa-', '').indexOf(filter) !== -1; }) : ICONS;
        document.getElementById('iconPickerGrid').innerHTML = list.map(function (ic) {
            var name = ic.replace('fa-', '');
            return '<button type="button" class="icon-pick-btn btn btn-sm ' +
                (ic === current ? 'btn-primary' : 'btn-outline-secondary') + '" data-icon="' + ic +
                '" title="' + name + '"><i class="fas ' + ic + '"></i></button>';
        }).join('');
    }

    function pick(icon) {
        var input = targetInput ? document.getElementById(targetInput) : null;
        if (input) {
            input.value = icon;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        var preview = targetPreview ? document.getElementById(targetPreview) : null;
        if (preview) {
            preview.className = 'fas ' + icon;
        }
        if (typeof targetCallback === 'function') {
            targetCallback(icon);
        }
        document.querySelectorAll('#iconPickerGrid .icon-pick-btn').forEach(function (btn) {
            var active = btn.dataset.icon === icon;
            btn.classList.toggle('btn-primary', active);
            btn.classList.toggle('btn-outline-secondary', !active);
        });
        // Brief delay so the selection is visible before closing.
        setTimeout(function () {
            var inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) {
                inst.hide();
            }
        }, 200);
    }

    /**
     * Open the picker.
     *
     * @param {string} inputId Id of the text input that receives the icon class.
     * @param {?string} previewId Id of an element whose className mirrors the icon, or null.
     * @param {?function(string)} onPick Optional callback invoked with the chosen icon class.
     */
    function open(inputId, previewId, onPick) {
        targetInput = inputId;
        targetPreview = previewId || null;
        targetCallback = onPick || null;
        var el = ensureModal();
        el.querySelector('[data-icon-picker-title]').textContent = tr('ui.common.icon_picker.title', 'Choose an Icon');
        var search = el.querySelector('#iconSearch');
        search.placeholder = tr('ui.common.icon_picker.search_placeholder', 'Search icons…');
        search.value = '';
        renderGrid('');
        bootstrap.Modal.getOrCreateInstance(el).show();
    }

    window.IconPicker = { open: open, icons: ICONS };
    // Backwards-compatible global used by inline handlers.
    window.openIconPicker = open;
})(window, document);
