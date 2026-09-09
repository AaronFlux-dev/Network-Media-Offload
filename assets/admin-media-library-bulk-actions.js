(function () {
    'use strict';

    // Generalized from a single-action script: every bulk action on
    // this screen that opens the shared review-table-then-progress
    // popup contributes one config entry (via the
    // `network_media_offload_bulk_actions` PHP filter, collected once
    // by Plugin::registerBulkActionsScript()) instead of each having
    // its own copy of this file. See plan/07-OPEN-QUESTIONS.md #36.
    var settings = window.networkMediaOffloadBulkActions || {};
    var actions = settings.actions || [];

    function findMatchingAction(form) {
        var selects = form.querySelectorAll('select[name="action"], select[name="action2"]');

        for (var i = 0; i < selects.length; i++) {
            for (var j = 0; j < actions.length; j++) {
                if (selects[i].value === actions[j].bulkAction) {
                    return actions[j];
                }
            }
        }

        return null;
    }

    function selectedMediaIds(form) {
        var ids = [];
        var boxes = form.querySelectorAll('input[name="media[]"]:checked');

        for (var i = 0; i < boxes.length; i++) {
            ids.push(boxes[i].value);
        }

        return ids;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('posts-filter');

        if (!form || actions.length === 0 || !window.NMOBulkPopup) {
            return;
        }

        form.addEventListener('submit', function (event) {
            var config = findMatchingAction(form);

            if (!config) {
                return;
            }

            var ids = selectedMediaIds(form);

            if (ids.length === 0) {
                return;
            }

            // Every selection, any size, goes through the review popup
            // + real background processing instead of a single
            // synchronous request — see plan/07-OPEN-QUESTIONS.md #18.
            event.preventDefault();

            window.NMOBulkPopup.openForIds(Object.assign({}, config, { ajaxUrl: settings.ajaxUrl }), ids);
        });
    });
})();
