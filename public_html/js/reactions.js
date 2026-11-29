/**
 * Reactions UI shared by the echomail reader and the file detail modal.
 *
 * The server supplies a `reactions` list on each message/file:
 *   [{ key, label, icon, count, user_reacted }, ...]
 * An empty or missing list means the UI shows no reactions at all.
 *
 * See docs/proposals/Reactions_Proposal.md.
 */
(function (window, $) {
    'use strict';

    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function typeLabel(reaction) {
        return window.t
            ? window.t('ui.reactions.type.' + reaction.key, {}, reaction.label)
            : reaction.label;
    }

    function iconClass(reaction) {
        return /^fa-[a-z0-9-]+$/.test(reaction.icon || '') ? reaction.icon : 'fa-thumbs-up';
    }

    /**
     * Compact read-only badges for message list rows (types with a count only).
     *
     * @param {Array} reactions
     * @returns {string} HTML
     */
    function renderBadges(reactions) {
        if (!Array.isArray(reactions)) {
            return '';
        }
        return reactions
            .filter(function (r) { return r.count > 0; })
            .map(function (r) {
                return '<span class="badge bg-secondary ms-1 reaction-badge" title="' + esc(typeLabel(r)) + '">'
                    + '<i class="far ' + iconClass(r) + '"></i> ' + esc(r.count) + '</span>';
            })
            .join('');
    }

    /**
     * Render the reaction bar HTML.
     *
     * @param {Array}   reactions
     * @param {boolean} canReact  False renders read-only counts (guests)
     * @returns {string} HTML
     */
    function renderBar(reactions, canReact) {
        if (!Array.isArray(reactions) || reactions.length === 0) {
            return '';
        }
        return reactions.map(function (r) {
            const active = r.user_reacted;
            if (!canReact) {
                if (r.count <= 0) {
                    return '';
                }
                return '<span class="btn btn-sm btn-outline-secondary disabled me-1" title="' + esc(typeLabel(r)) + '">'
                    + '<i class="far ' + iconClass(r) + '"></i> ' + esc(r.count) + '</span>';
            }
            return '<button type="button" class="btn btn-sm me-1 reaction-btn '
                + (active ? 'btn-primary active' : 'btn-outline-secondary') + '"'
                + ' data-reaction-key="' + esc(r.key) + '"'
                + ' aria-pressed="' + (active ? 'true' : 'false') + '"'
                + ' title="' + esc(typeLabel(r)) + '">'
                + '<i class="' + (active ? 'fas' : 'far') + ' ' + iconClass(r) + '"></i> '
                + '<span class="reaction-label">' + esc(typeLabel(r)) + '</span> '
                + '<span class="reaction-count">' + esc(r.count) + '</span></button>';
        }).join('');
    }

    /**
     * Render a reaction bar into a container and bind toggling.
     *
     * @param {string|jQuery} container
     * @param {string}   targetType  'echomail' or 'file'
     * @param {number}   targetId
     * @param {Array}    reactions
     * @param {Object}   [options]   { canReact: boolean, onUpdate: function(reactions) }
     */
    function mount(container, targetType, targetId, reactions, options) {
        const $el = $(container);
        const opts = options || {};
        const canReact = opts.canReact !== false;

        $el.off('click.reactions').empty();
        const html = renderBar(reactions, canReact);
        $el.html(html).toggleClass('d-none', html === '');
        if (!html || !canReact) {
            return;
        }

        $el.on('click.reactions', '.reaction-btn', function () {
            const $btn = $(this);
            if ($btn.prop('disabled')) {
                return;
            }
            $btn.prop('disabled', true);
            const key = $btn.data('reaction-key');
            $.ajax({
                url: '/api/reactions/' + encodeURIComponent(targetType) + '/' + encodeURIComponent(targetId) + '/' + encodeURIComponent(key),
                method: 'POST',
                dataType: 'json'
            }).done(function (data) {
                mount($el, targetType, targetId, data.reactions, opts);
                if (typeof opts.onUpdate === 'function') {
                    opts.onUpdate(data.reactions);
                }
            }).fail(function (xhr) {
                $btn.prop('disabled', false);
                const payload = xhr.responseJSON || {};
                const fallback = window.t
                    ? window.t('errors.reactions.toggle_failed', {}, 'Failed to update reaction')
                    : 'Failed to update reaction';
                const message = window.getApiErrorMessage
                    ? window.getApiErrorMessage(payload, fallback)
                    : (payload.error || fallback);
                if (typeof window.showError === 'function') {
                    window.showError(message);
                }
            });
        });
    }

    window.Reactions = { renderBadges: renderBadges, renderBar: renderBar, mount: mount };
})(window, jQuery);
