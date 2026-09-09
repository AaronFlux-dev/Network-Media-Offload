(function () {
    'use strict';

    if (!window.wp || !wp.media || !wp.media.view || !wp.media.view.AttachmentsBrowser || !wp.media.view.AttachmentFilters) {
        return;
    }

    var settings = window.networkMediaOffloadGridFilter || {};

    // A plain wp.media.view.AttachmentFilters subclass — the same base
    // class WordPress's own "All media items" and date dropdowns use.
    // Each entry's `props` is merged into the shared query model when
    // selected, alongside whatever the native filters already set —
    // this one only ever touches its own query key.
    var StatusFilters = wp.media.view.AttachmentFilters.extend({
        id: 'network-media-offload-status-filter',

        createFilters: function () {
            var filters = {
                all: {
                    text: settings.allLabel || 'All offload statuses',
                    props: { network_media_offload_status: '' },
                    priority: 10,
                },
            };

            var priority = 20;

            Object.keys(settings.options || {}).forEach(function (value) {
                filters[value] = {
                    text: settings.options[value],
                    props: { network_media_offload_status: value },
                    priority: priority,
                };
                priority += 10;
            });

            this.filters = filters;
        },
    });

    var OriginalAttachmentsBrowser = wp.media.view.AttachmentsBrowser;

    wp.media.view.AttachmentsBrowser = OriginalAttachmentsBrowser.extend({
        createToolbar: function () {
            OriginalAttachmentsBrowser.prototype.createToolbar.apply(this, arguments);

            this.toolbar.set(
                'network-media-offload-status-filter',
                new StatusFilters({
                    controller: this.controller,
                    model: this.collection.props,
                    priority: -74,
                }).render()
            );
        },
    });
})();
