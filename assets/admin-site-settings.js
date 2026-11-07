(function () {
    'use strict';

    var settings = window.networkMediaOffloadSite || {};
    var pageData = window.networkMediaOffloadSiteData || {};

    function i18n(key, fallback) {
        return (settings.i18n && settings.i18n[key]) || fallback;
    }

    /**
     * Via the shared engine in admin-confirmable-toggle.js — see that
     * file for why this isn't its own implementation. A radio option
     * instead of a checkbox (a two-way choice, not an on/off toggle),
     * so "revert" means re-checking the other radio rather than
     * unchecking this one.
     */
    function initRetentionConfirm() {
        var removeRadio = document.getElementById('nmo-retention-remove');

        if (!removeRadio || !window.NMOConfirmableToggle) {
            return;
        }

        window.NMOConfirmableToggle.init({
            sensitiveInput: removeRadio,
            confirmedField: document.getElementById('nmo-retention-confirmed'),
            wasAlreadySelected: function () {
                return removeRadio.getAttribute('data-was-remove') === '1';
            },
            revert: function () {
                document.getElementById('nmo-retention-keep').checked = true;
            },
            message: i18n('confirmRetention', 'Are you sure?'),
        });
    }

    function ajax(action, extra) {
        var payload = new URLSearchParams(Object.assign({
            action: action,
            _ajax_nonce: settings.nonce || '',
        }, extra || {}));

        return fetch(settings.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: payload.toString(),
        }).then(function (response) {
            return response.json();
        });
    }

    /**
     * Via the shared formatter in admin-bulk-action-popup.js — this
     * screen's i18n strings are one flat bag shared across three
     * features rather than one nested `i18n` object per action (the
     * shape `defaultProgressText()` normally expects from the Media
     * Library bulk actions), so a small wrapper still exists here to
     * bridge that, but the actual count/format-string arithmetic is no
     * longer duplicated. See plan/07-OPEN-QUESTIONS.md #38.
     */
    function renderPushProgress(progress) {
        return window.NMOBulkPopup.defaultProgressText({
            doneField: 'offloaded',
            i18n: {
                progress: i18n('progress', '%1$d of %2$d done (%3$d failed)'),
                done: i18n('done', 'Finished.'),
            },
        }, progress);
    }

    /**
     * "Push existing media to bucket": review table lists every
     * currently un-offloaded attachment (fetched on demand, not on
     * page load — plan/07-OPEN-QUESTIONS.md #30 already found scanning
     * every file on every load too slow to do unconditionally).
     */
    function initExistingPush() {
        var startButton = document.getElementById('nmo-start-existing-push');

        if (!startButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            ajax('network_media_offload_existing_push_candidates').then(function (json) {
                var candidates = (json && json.success) ? json.data.candidates : [];

                window.NMOBulkPopup.open({
                    title: i18n('existingPushTitle', 'Push existing media to bucket'),
                    ajaxUrl: settings.ajaxUrl,
                    nonce: settings.nonce,
                    candidates: candidates,
                    columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colSize', 'Size')],
                    reviewIntro: i18n('existingPushReviewIntro', ''),
                    emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                    startAction: 'network_media_offload_start_existing_push',
                    tickAction: 'network_media_offload_tick_existing_push',
                    stopAction: 'network_media_offload_stop_existing_push',
                    idsFieldName: 'ids',
                    i18n: settings.i18n,
                    renderProgress: renderPushProgress,
                });
            });
        }

        startButton.addEventListener('click', openReview);

        // Reopening the screen while a batch is still running resumes
        // watching it instead of requiring Start to be clicked again —
        // plan/05-ADMIN-UI.md §3.
        if (pageData.existingPushInProgress && !pageData.existingPushInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('existingPushTitle', 'Push existing media to bucket'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_existing_push',
                stopAction: 'network_media_offload_stop_existing_push',
                i18n: settings.i18n,
                renderProgress: renderPushProgress,
            }, pageData.existingPushInProgress);
        }
    }

    /**
     * "Retry all": the failed-attachment list is already known from
     * this page load (cheap — just a status-filtered read, no disk
     * scanning), so its review table needs no extra AJAX round-trip
     * before it can open.
     */
    function initRetryAll() {
        var retryButton = document.getElementById('nmo-retry-all');

        if (!retryButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            window.NMOBulkPopup.open({
                title: i18n('retryTitle', 'Retry failed files'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                candidates: pageData.retryCandidates || [],
                columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colReason', 'Reason it failed')],
                reviewIntro: i18n('retryReviewIntro', ''),
                emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                startAction: 'network_media_offload_start_retry',
                tickAction: 'network_media_offload_tick_retry',
                stopAction: 'network_media_offload_stop_retry',
                idsFieldName: 'ids',
                i18n: settings.i18n,
                renderProgress: renderPushProgress,
            });
        }

        retryButton.addEventListener('click', openReview);

        if (pageData.retryInProgress && !pageData.retryInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('retryTitle', 'Retry failed files'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_retry',
                stopAction: 'network_media_offload_stop_retry',
                i18n: settings.i18n,
                renderProgress: renderPushProgress,
            }, pageData.retryInProgress);
        }
    }

    function renderCleanupProgress(progress) {
        return window.NMOBulkPopup.defaultProgressText({
            doneField: 'removed',
            i18n: {
                progress: i18n('cleanupProgress', '%1$d of %2$d done (%3$d could not be removed)'),
                done: i18n('done', 'Finished.'),
            },
        }, progress);
    }

    /**
     * "Free local disk space": review table lists every offloaded
     * attachment that still has a local copy — fetched on demand, not
     * on page load, for the same reason "push existing media"'s
     * candidate list is (per-file disk work, not just a cheap status
     * read). The count next to the button is cheap and shown on page
     * load (see SiteSettingsController) since it's just a stored-column
     * count, not a scan.
     */
    function initLocalCleanup() {
        var startButton = document.getElementById('nmo-start-local-cleanup');

        if (!startButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            ajax('network_media_offload_local_cleanup_candidates').then(function (json) {
                var candidates = (json && json.success) ? json.data.candidates : [];

                window.NMOBulkPopup.open({
                    title: i18n('cleanupTitle', 'Free local disk space'),
                    ajaxUrl: settings.ajaxUrl,
                    nonce: settings.nonce,
                    candidates: candidates,
                    columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colSpace', 'Local space used')],
                    reviewIntro: i18n('cleanupReviewIntro', ''),
                    emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                    startAction: 'network_media_offload_start_local_cleanup',
                    tickAction: 'network_media_offload_tick_local_cleanup',
                    stopAction: 'network_media_offload_stop_local_cleanup',
                    idsFieldName: 'ids',
                    i18n: settings.i18n,
                    renderProgress: renderCleanupProgress,
                });
            });
        }

        startButton.addEventListener('click', openReview);

        if (pageData.cleanupInProgress && !pageData.cleanupInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('cleanupTitle', 'Free local disk space'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_local_cleanup',
                stopAction: 'network_media_offload_stop_local_cleanup',
                i18n: settings.i18n,
                renderProgress: renderCleanupProgress,
            }, pageData.cleanupInProgress);
        }
    }

    function renderAuditProgress(progress) {
        return window.NMOBulkPopup.defaultProgressText({
            doneField: 'audited',
            i18n: {
                progress: i18n('auditProgress', '%1$d of %2$d checked (%3$d could not be checked)'),
                done: i18n('done', 'Finished.'),
            },
        }, progress);
    }

    /**
     * "Audit this site": review table lists every currently-offloaded
     * attachment (cheap to list — the actual local/bucket check is the
     * job's own work, not something candidates() does upfront). See
     * plan/07-OPEN-QUESTIONS.md #47.
     */
    function initAudit() {
        var startButton = document.getElementById('nmo-start-audit');

        if (!startButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            ajax('network_media_offload_audit_candidates').then(function (json) {
                var candidates = (json && json.success) ? json.data.candidates : [];

                window.NMOBulkPopup.open({
                    title: i18n('auditTitle', 'Audit this site'),
                    ajaxUrl: settings.ajaxUrl,
                    nonce: settings.nonce,
                    candidates: candidates,
                    columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colReason', 'Current status')],
                    reviewIntro: i18n('auditReviewIntro', ''),
                    emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                    startAction: 'network_media_offload_start_audit',
                    tickAction: 'network_media_offload_tick_audit',
                    stopAction: 'network_media_offload_stop_audit',
                    idsFieldName: 'ids',
                    i18n: settings.i18n,
                    renderProgress: renderAuditProgress,
                });
            });
        }

        startButton.addEventListener('click', openReview);

        if (pageData.auditInProgress && !pageData.auditInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('auditTitle', 'Audit this site'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_audit',
                stopAction: 'network_media_offload_stop_audit',
                i18n: settings.i18n,
                renderProgress: renderAuditProgress,
            }, pageData.auditInProgress);
        }
    }

    function renderPullProgress(progress) {
        return window.NMOBulkPopup.defaultProgressText({
            doneField: 'pulled',
            i18n: {
                progress: i18n('pullProgress', '%1$d of %2$d done (%3$d failed)'),
                done: i18n('done', 'Finished.'),
            },
        }, progress);
    }

    /**
     * "Pull media back to server": review table lists every offloaded
     * attachment with at least one file verified in the bucket but
     * missing locally — a real per-file disk scan, fetched on demand
     * like "push existing media"/"free local disk space" already are.
     */
    function initPull() {
        var startButton = document.getElementById('nmo-start-pull');

        if (!startButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            ajax('network_media_offload_pull_candidates').then(function (json) {
                var candidates = (json && json.success) ? json.data.candidates : [];

                window.NMOBulkPopup.open({
                    title: i18n('pullTitle', 'Pull media back to server'),
                    ajaxUrl: settings.ajaxUrl,
                    nonce: settings.nonce,
                    candidates: candidates,
                    columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colMissing', 'Missing locally')],
                    reviewIntro: i18n('pullReviewIntro', ''),
                    emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                    startAction: 'network_media_offload_start_pull',
                    tickAction: 'network_media_offload_tick_pull',
                    stopAction: 'network_media_offload_stop_pull',
                    idsFieldName: 'ids',
                    i18n: settings.i18n,
                    renderProgress: renderPullProgress,
                });
            });
        }

        startButton.addEventListener('click', openReview);

        if (pageData.pullInProgress && !pageData.pullInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('pullTitle', 'Pull media back to server'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_pull',
                stopAction: 'network_media_offload_stop_pull',
                i18n: settings.i18n,
                renderProgress: renderPullProgress,
            }, pageData.pullInProgress);
        }
    }

    function renderRegenerateProgress(progress) {
        return window.NMOBulkPopup.defaultProgressText({
            doneField: 'regenerated',
            i18n: {
                progress: i18n('regenerateProgress', '%1$d of %2$d done (%3$d failed)'),
                done: i18n('done', 'Finished.'),
            },
        }, progress);
    }

    /**
     * "Regenerate missing derivatives": review table lists every
     * offloaded attachment with a local original but at least one
     * currently-registered size missing from disk.
     */
    function initRegenerate() {
        var startButton = document.getElementById('nmo-start-regenerate');

        if (!startButton || !window.NMOBulkPopup) {
            return;
        }

        function openReview() {
            ajax('network_media_offload_regenerate_candidates').then(function (json) {
                var candidates = (json && json.success) ? json.data.candidates : [];

                window.NMOBulkPopup.open({
                    title: i18n('regenerateTitle', 'Regenerate missing derivatives'),
                    ajaxUrl: settings.ajaxUrl,
                    nonce: settings.nonce,
                    candidates: candidates,
                    columns: [i18n('colFile', 'File'), i18n('colType', 'File type'), i18n('colSizesMissing', 'Sizes missing locally')],
                    reviewIntro: i18n('regenerateReviewIntro', ''),
                    emptyMessage: i18n('nothingToDo', 'Nothing to do right now.'),
                    startAction: 'network_media_offload_start_regenerate',
                    tickAction: 'network_media_offload_tick_regenerate',
                    stopAction: 'network_media_offload_stop_regenerate',
                    idsFieldName: 'ids',
                    i18n: settings.i18n,
                    renderProgress: renderRegenerateProgress,
                });
            });
        }

        startButton.addEventListener('click', openReview);

        if (pageData.regenerateInProgress && !pageData.regenerateInProgress.done) {
            window.NMOBulkPopup.resume({
                title: i18n('regenerateTitle', 'Regenerate missing derivatives'),
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.nonce,
                tickAction: 'network_media_offload_tick_regenerate',
                stopAction: 'network_media_offload_stop_regenerate',
                i18n: settings.i18n,
                renderProgress: renderRegenerateProgress,
            }, pageData.regenerateInProgress);
        }
    }

    /**
     * "Remove attachment" (Missing section): a plain confirm() before
     * following the link, the same proportion WordPress core itself
     * uses for a single "Delete Permanently" row action — not the
     * heavier review-table flow every batch action above uses, since
     * this acts on one already-orphaned attachment at a time.
     */
    function initRemoveMissingConfirm() {
        confirmLinks('.nmo-remove-missing-link', 'confirmRemoveMissing');
        // "Restore from backup" (Missing section): the one action that
        // overwrites a file in the bucket, so it gets the same confirm().
        confirmLinks('.nmo-restore-from-backup-link', 'confirmRestoreFromBackup');
    }

    function confirmLinks(selector, messageKey) {
        document.querySelectorAll(selector).forEach(function (link) {
            link.addEventListener('click', function (event) {
                if (!window.confirm(i18n(messageKey, 'Are you sure?'))) {
                    event.preventDefault();
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initRetentionConfirm();
        initExistingPush();
        initRetryAll();
        initLocalCleanup();
        initAudit();
        initPull();
        initRegenerate();
        initRemoveMissingConfirm();
    });
})();
