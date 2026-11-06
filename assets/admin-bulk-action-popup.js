/**
 * Shared bulk-action popup: a Review Table screen (checkbox list,
 * uncheck to narrow the run, cancel closes with no server call since
 * nothing has started yet) followed by a Progress screen (bar/text,
 * Stop button, self-rescheduling poll). One DOM/AJAX/polling engine
 * reused by every queue-driven bulk action in this plugin instead of
 * copying the popup markup and polling logic per feature — see
 * plan/10-BUCKET-SYNC-COMPARISON.md §2 for why this shape (review
 * before running, not just a confirm() dialog) was worth adopting.
 *
 * Callers only ever supply data and small per-feature bits (candidate
 * list, action names, a renderProgress formatter) — this file owns no
 * knowledge of what "offloaded" or "retried" or "processed" means.
 */
window.NMOBulkPopup = (function () {
    'use strict';

    var overlay = null;
    var els = {};
    var state = { config: null, pollTimer: null };
    // About 30 seconds of retries in all before a tick is given up on.
    var MAX_TICK_RETRIES = 5;
    var RETRY_DELAY_MS = 2000;

    function ensureDom() {
        if (overlay) {
            return;
        }

        overlay = document.createElement('div');
        overlay.className = 'nmo-bulk-popup-overlay';
        overlay.hidden = true;
        overlay.innerHTML =
            '<div class="nmo-bulk-popup" role="dialog" aria-modal="true">' +
                '<div class="nmo-bulk-popup-header">' +
                    '<h2 class="nmo-bulk-popup-title"></h2>' +
                    '<button type="button" class="nmo-bulk-popup-close" aria-label="Close">&times;</button>' +
                '</div>' +
                '<div class="nmo-bulk-popup-body">' +
                    '<div class="nmo-bulk-popup-review" hidden>' +
                        '<p class="nmo-bulk-popup-review-intro"></p>' +
                        '<div class="nmo-bulk-popup-review-table-wrap">' +
                            '<table class="widefat striped">' +
                                '<thead><tr>' +
                                    '<td class="check-column"><input type="checkbox" class="nmo-bulk-popup-select-all" checked></td>' +
                                    '<th class="nmo-bulk-popup-col-label"></th>' +
                                    '<th class="nmo-bulk-popup-col-type"></th>' +
                                    '<th class="nmo-bulk-popup-col-detail"></th>' +
                                '</tr></thead>' +
                                '<tbody class="nmo-bulk-popup-review-rows"></tbody>' +
                            '</table>' +
                        '</div>' +
                        '<p class="nmo-bulk-popup-skipped-note description"></p>' +
                    '</div>' +
                    '<div class="nmo-bulk-popup-progress" hidden>' +
                        '<div class="nmo-progress-bar-track"><div class="nmo-progress-bar-fill"></div></div>' +
                        '<p class="nmo-bulk-popup-progress-text" role="status"></p>' +
                    '</div>' +
                '</div>' +
                '<div class="nmo-bulk-popup-footer">' +
                    '<button type="button" class="button nmo-bulk-popup-cancel"></button>' +
                    '<button type="button" class="button button-primary nmo-bulk-popup-start"></button>' +
                    '<button type="button" class="button nmo-bulk-popup-stop" hidden></button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(overlay);

        els = {
            title: overlay.querySelector('.nmo-bulk-popup-title'),
            close: overlay.querySelector('.nmo-bulk-popup-close'),
            review: overlay.querySelector('.nmo-bulk-popup-review'),
            reviewIntro: overlay.querySelector('.nmo-bulk-popup-review-intro'),
            colLabel: overlay.querySelector('.nmo-bulk-popup-col-label'),
            colType: overlay.querySelector('.nmo-bulk-popup-col-type'),
            colDetail: overlay.querySelector('.nmo-bulk-popup-col-detail'),
            selectAll: overlay.querySelector('.nmo-bulk-popup-select-all'),
            rows: overlay.querySelector('.nmo-bulk-popup-review-rows'),
            skippedNote: overlay.querySelector('.nmo-bulk-popup-skipped-note'),
            progress: overlay.querySelector('.nmo-bulk-popup-progress'),
            progressTrack: overlay.querySelector('.nmo-progress-bar-track'),
            progressFill: overlay.querySelector('.nmo-progress-bar-fill'),
            progressText: overlay.querySelector('.nmo-bulk-popup-progress-text'),
            cancel: overlay.querySelector('.nmo-bulk-popup-cancel'),
            start: overlay.querySelector('.nmo-bulk-popup-start'),
            stop: overlay.querySelector('.nmo-bulk-popup-stop'),
        };

        els.close.addEventListener('click', hide);
        els.cancel.addEventListener('click', hide);
        els.selectAll.addEventListener('click', function () {
            toggleAllRows(els.selectAll.checked);
        });
        els.start.addEventListener('click', onStartClick);
        els.stop.addEventListener('click', onStopClick);
    }

    function toggleAllRows(checked) {
        var boxes = els.rows.querySelectorAll('input[type="checkbox"]');
        for (var i = 0; i < boxes.length; i++) {
            boxes[i].checked = checked;
        }
    }

    function selectedIds() {
        var ids = [];
        var boxes = els.rows.querySelectorAll('input[type="checkbox"]:checked');
        for (var i = 0; i < boxes.length; i++) {
            ids.push(boxes[i].value);
        }
        return ids;
    }

    function i18n(key, fallback) {
        return (state.config.i18n && state.config.i18n[key]) || fallback || '';
    }

    function ajax(action, extra) {
        var payload = new URLSearchParams(Object.assign({
            action: action,
            _ajax_nonce: state.config.nonce || '',
        }, extra || {}));

        return fetch(state.config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: payload.toString(),
        }).then(function (response) {
            return response.json();
        });
    }

    function showScreen(name) {
        els.review.hidden = name !== 'review';
        els.progress.hidden = name !== 'progress';
        els.start.hidden = name !== 'review';
        els.cancel.hidden = name !== 'review';
        els.stop.hidden = name !== 'progress';
        els.stop.disabled = false;

        if (name === 'progress') {
            els.stop.textContent = i18n('stopButton', 'Stop');
        }
    }

    function showCloseAction() {
        els.start.hidden = true;
        els.stop.hidden = true;
        els.cancel.hidden = false;
        els.cancel.textContent = i18n('closeButton', 'Close');
    }

    function renderRows(candidates) {
        els.rows.innerHTML = '';

        candidates.forEach(function (item) {
            var row = document.createElement('tr');

            var checkTd = document.createElement('td');
            checkTd.className = 'check-column';
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.value = String(item.id);
            box.checked = true;
            checkTd.appendChild(box);

            var labelTd = document.createElement('td');
            labelTd.textContent = item.label || '';

            var typeTd = document.createElement('td');
            typeTd.textContent = item.type || '';

            var detailTd = document.createElement('td');
            detailTd.textContent = item.detail || '';

            row.appendChild(checkTd);
            row.appendChild(labelTd);
            row.appendChild(typeTd);
            row.appendChild(detailTd);
            els.rows.appendChild(row);
        });

        els.selectAll.checked = true;
    }

    function renderProgress(data) {
        els.progressText.textContent = state.config.renderProgress
            ? state.config.renderProgress(data)
            : defaultProgressText(state.config, data);

        var known = data && typeof data.total === 'number' && data.total > 0 && typeof data.remaining === 'number';

        if (known) {
            var percent = Math.min(100, Math.round(((data.total - data.remaining) / data.total) * 100));
            els.progressFill.style.width = percent + '%';
            els.progressTrack.classList.remove('is-indeterminate');
        } else {
            els.progressTrack.classList.add('is-indeterminate');
        }

        if (data && data.done) {
            showCloseAction();
        }
    }

    function stopPolling() {
        if (state.pollTimer) {
            clearTimeout(state.pollTimer);
            state.pollTimer = null;
        }
    }

    /**
     * Self-rescheduling: the next tick is only ever queued from inside
     * the previous request's own resolution, never on a fixed
     * setInterval — a naive fixed-interval poller is exactly what let
     * media-r2-offload's progress-state race compound (overlapping
     * in-flight requests), per plan/07-OPEN-QUESTIONS.md #32.
     */
    function poll() {
        tick(0);
    }

    /**
     * A tick that never got an answer (the connection was dropped, or a
     * proxy sent an error page instead of JSON) is tried again before the
     * popup gives up: every tick is safe to repeat, since the server locks
     * each batch and only counts what is done. Managed hosts drop a
     * request now and then, and one dropped request used to end the
     * popup with "Something went wrong" while the work carried on.
     */
    function tick(failures) {
        ajax(state.config.tickAction, state.config.extraFields).then(function (json) {
            if (!state.pollTimer) {
                return;
            }

            if (!json.success) {
                els.progressText.textContent = i18n('error', 'Something went wrong. Try reloading this page.');
                stopPolling();
                showCloseAction();
                return;
            }

            renderProgress(json.data);

            if (json.data.done) {
                stopPolling();
                return;
            }

            state.pollTimer = setTimeout(poll, state.config.pollDelayMs || 800);
        }).catch(function () {
            if (!state.pollTimer) {
                return;
            }

            if (failures < MAX_TICK_RETRIES) {
                els.progressText.textContent = i18n('retrying', 'The connection dropped. Trying again…');
                state.pollTimer = setTimeout(function () {
                    tick(failures + 1);
                }, RETRY_DELAY_MS * (failures + 1));
                return;
            }

            els.progressText.textContent = i18n('error', 'Something went wrong. Try reloading this page.');
            stopPolling();
            showCloseAction();
        });
    }

    function callStart(extraFields) {
        showScreen('progress');
        els.progressText.textContent = i18n('starting', 'Starting…');
        els.progressTrack.classList.add('is-indeterminate');

        ajax(state.config.startAction, extraFields).then(function (json) {
            if (!json.success) {
                // A start the server refused says why (for example, this
                // site is a staging copy that never changes the buckets).
                els.progressText.textContent = (json.data && json.data.message) || i18n('error', 'Something went wrong. Try reloading this page.');
                showCloseAction();
                return;
            }

            renderProgress(json.data);

            if (!json.data.done) {
                state.pollTimer = setTimeout(poll, state.config.pollDelayMs || 800);
            }
        }).catch(function () {
            els.progressText.textContent = i18n('error', 'Something went wrong. Try reloading this page.');
            showCloseAction();
        });
    }

    function onStartClick() {
        if (state.config.confirmStart && !window.confirm(state.config.confirmStart)) {
            return;
        }

        var ids = selectedIds();
        var fields = Object.assign({}, state.config.extraFields);

        ids.forEach(function (id, index) {
            fields[(state.config.idsFieldName || 'ids') + '[' + index + ']'] = id;
        });

        callStart(fields);
    }

    function onStopClick() {
        stopPolling();
        els.stop.disabled = true;
        els.progressText.textContent = i18n('stopping', 'Stopping…');

        if (!state.config.stopAction) {
            showCloseAction();
            return;
        }

        ajax(state.config.stopAction, state.config.extraFields).then(function (json) {
            if (json.success) {
                renderProgress(json.data);
                els.progressText.textContent = i18n('stopped', 'Stopped.');
                showCloseAction();
                return;
            }
            els.progressText.textContent = i18n('error', 'Something went wrong. Try reloading this page.');
            showCloseAction();
        }).catch(function () {
            els.progressText.textContent = i18n('error', 'Something went wrong. Try reloading this page.');
            showCloseAction();
        });
    }

    function hide() {
        stopPolling();
        overlay.hidden = true;
    }

    /**
     * The text a progress tick renders as, shared by every caller that
     * doesn't supply its own `renderProgress` — one attachment count
     * ("N of M done, X failed") built from `config.doneField` (each
     * bulk action names its own success-count field: `offloaded`,
     * `retried`, `removed`) and `config.i18n`. A pure function of the
     * `config` passed in — deliberately not reading module `state`, so
     * it's safe to call standalone (e.g. as a caller's own
     * `renderProgress` callback, built from a differently-shaped i18n
     * bag) rather than only ever as this file's own internal fallback.
     */
    function defaultProgressText(config, progress) {
        if (!progress || progress.total === 0) {
            return (config.i18n && config.i18n.done) || 'Finished.';
        }

        var doneCount = progress[config.doneField] + progress.failed;

        return (config.i18n && config.i18n.progress || '')
            .replace('%1$d', doneCount)
            .replace('%2$d', progress.total)
            .replace('%3$d', progress.failed);
    }

    /**
     * Resolves candidates for `ids` via `config.candidatesAction`, then
     * opens the review popup (or a plain alert if nothing in the
     * selection turned out to be eligible) — the "fetch eligible rows
     * for this selection, then show the review table" step every
     * bulk-action *trigger* needs (the Media Library's row-checkbox
     * form, the Grid view's Bulk Select toolbar). Pulled out here, once,
     * instead of duplicated per trigger surface — those callers only
     * ever supply `config` (one entry from the
     * `network_media_offload_bulk_actions` filter, plus `ajaxUrl`) and
     * the attachment IDs currently selected on their own surface.
     */
    function openForIds(config, ids) {
        if (!ids || ids.length === 0) {
            return;
        }

        state.config = config;

        var fields = {};
        ids.forEach(function (id, index) {
            fields[(config.idsFieldName || 'ids') + '[' + index + ']'] = id;
        });

        ajax(config.candidatesAction, fields).then(function (json) {
            var data = (json && json.success) ? json.data : { candidates: [], skipped: 0 };

            if (data.candidates.length === 0) {
                window.alert(data.skipped > 0 ? i18n('allSkipped') : i18n('nothingToDo'));
                return;
            }

            open(Object.assign({}, config, {
                candidates: data.candidates,
                reviewIntro: data.skipped > 0
                    ? (i18n('reviewIntroWithSkipped') || '').replace('%d', data.skipped)
                    : i18n('reviewIntro'),
                renderProgress: config.renderProgress || function (progress) {
                    return defaultProgressText(config, progress);
                },
            }));
        });
    }

    /**
     * Opens the popup. `config.candidates`:
     *   - a non-empty array: show the Review Table first (all rows
     *     pre-checked); Start only fires once the admin confirms.
     *   - an empty array: nothing to do — shows a plain message, no
     *     Start/Stop.
     *   - omitted/null: no review step at all (nothing for the admin
     *     to select — e.g. "Process queue now") — jumps straight to
     *     the Progress screen and calls startAction immediately.
     */
    function open(config) {
        ensureDom();
        stopPolling();

        state.config = config;
        els.title.textContent = config.title || '';
        overlay.hidden = false;

        if (Array.isArray(config.candidates) && config.candidates.length > 0) {
            els.reviewIntro.textContent = config.reviewIntro || '';
            els.colLabel.textContent = config.columns[0];
            els.colType.textContent = config.columns[1];
            els.colDetail.textContent = config.columns[2];
            els.skippedNote.textContent = config.skippedNote || '';
            els.skippedNote.hidden = !config.skippedNote;
            renderRows(config.candidates);
            els.start.textContent = i18n('startButton', 'Start');
            els.cancel.textContent = i18n('cancelButton', 'Cancel');
            showScreen('review');
            return;
        }

        els.stop.textContent = i18n('stopButton', 'Stop');

        if (Array.isArray(config.candidates) && config.candidates.length === 0) {
            showScreen('progress');
            els.stop.hidden = true;
            els.progressText.textContent = config.emptyMessage || i18n('done', 'Nothing to do.');
            showCloseAction();
            return;
        }

        callStart(config.extraFields);
    }

    /**
     * Re-attaches to a batch already running server-side (found on
     * page load) — skips the review step and the start call entirely,
     * since the batch already exists; just shows progress and resumes
     * polling. Closing/reloading this page never stops a batch — see
     * plan/05-ADMIN-UI.md §3 — this is what makes reopening reconnect
     * to it instead of starting over.
     */
    function resume(config, progressData) {
        ensureDom();
        stopPolling();

        state.config = config;
        els.title.textContent = config.title || '';
        els.stop.textContent = i18n('stopButton', 'Stop');
        overlay.hidden = false;
        showScreen('progress');
        renderProgress(progressData);

        if (!progressData.done) {
            state.pollTimer = setTimeout(poll, config.pollDelayMs || 800);
        }
    }

    return { open: open, resume: resume, hide: hide, openForIds: openForIds, defaultProgressText: defaultProgressText };
})();
