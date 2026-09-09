(function () {
    'use strict';

    if (!window.wp || !wp.media || !wp.media.view || !wp.media.view.AttachmentsBrowser || !wp.media.view.Button) {
        return;
    }

    // Same source of truth as the List view's Bulk Actions dropdown
    // (assets/admin-media-library-bulk-actions.js) — one config entry
    // per bulk action, contributed via the
    // `network_media_offload_bulk_actions` PHP filter. Grid view's
    // "Bulk Select" toolbar has no PHP hook of its own (its queries and
    // its toolbar are both built in JS — the same reason
    // admin-media-grid-status-filter.js has to extend
    // wp.media.view.AttachmentsBrowser instead of using a WordPress
    // filter), so this is a second *trigger* for the same actions, not
    // a second implementation of them — see
    // plan/07-OPEN-QUESTIONS.md #37.
    var settings = window.networkMediaOffloadBulkActions || {};
    var actions = settings.actions || [];

    if (actions.length === 0 || !window.NMOBulkPopup) {
        return;
    }

    /**
     * Disabled/enabled the same way core's own "Delete permanently"
     * bulk button is (wp.media.view.DeleteSelectedButton in
     * wp-includes/js/media-grid.js): toggling `disabled` on the model
     * triggers a re-render via `wp.media.View`'s own model-change
     * listener. Visibility is bound directly to `select:activate`/
     * `select:deactivate` rather than left to fall out of that same
     * mechanism — entering Bulk Select with nothing selected doesn't
     * itself change `disabled` (it's already `true`), so relying only
     * on the disabled-change listener left the button hidden until a
     * selection was *also* made, and stuck visible after leaving
     * select mode since nothing ever removed the class again. Explicit
     * `toggleClass()` (not `addClass()`) on every render fixes both.
     */
    var BulkActionButton = wp.media.view.Button.extend({
        initialize: function () {
            wp.media.view.Button.prototype.initialize.apply(this, arguments);
            this.controller.on('selection:toggle', this.toggleDisabled, this);
            this.controller.on('select:activate select:deactivate', this.render, this);
        },

        toggleDisabled: function () {
            this.model.set('disabled', !this.controller.state().get('selection').length);
        },

        render: function () {
            wp.media.view.Button.prototype.render.apply(this, arguments);

            this.$el.addClass('network-media-offload-bulk-action-button');
            this.$el.toggleClass('hidden', !this.controller.isModeActive('select'));
            this.toggleDisabled();

            return this;
        },
    });

    function selectedAttachmentIds(controller) {
        var ids = [];

        controller.state().get('selection').each(function (model) {
            ids.push(model.get('id'));
        });

        return ids;
    }

    var OriginalAttachmentsBrowser = wp.media.view.AttachmentsBrowser;

    wp.media.view.AttachmentsBrowser = OriginalAttachmentsBrowser.extend({
        createToolbar: function () {
            OriginalAttachmentsBrowser.prototype.createToolbar.apply(this, arguments);

            var controller = this.controller;

            actions.forEach(function (config, index) {
                this.toolbar.set('networkMediaOffloadBulkAction' + index, new BulkActionButton({
                    text: config.i18n.title,
                    controller: controller,
                    priority: -65 - index,
                    click: function () {
                        if (!controller.state().get('selection').length) {
                            return;
                        }

                        window.NMOBulkPopup.openForIds(
                            Object.assign({}, config, { ajaxUrl: settings.ajaxUrl }),
                            selectedAttachmentIds(controller)
                        );
                    },
                }).render());
            }, this);
        },
    });
})();
