(function () {
    'use strict';

    var settings = window.networkMediaOffloadSettings || {};
    var EXAMPLE_BLOG_ID = '7';
    var EXAMPLE_RELATIVE_PATH = '2026/08/photo.jpg';

    function sharedExampleKey() {
        return 'sites/' + EXAMPLE_BLOG_ID + '/uploads/' + EXAMPLE_RELATIVE_PATH;
    }

    function initModeToggle() {
        var radios = document.querySelectorAll('[data-mode-radio]');
        var panels = document.querySelectorAll('[data-mode-panel]');

        function apply() {
            var selected = document.querySelector('[data-mode-radio]:checked');
            var mode = selected ? selected.value : 'shared';

            panels.forEach(function (panel) {
                panel.classList.toggle('is-hidden', panel.getAttribute('data-mode-panel') !== mode);
            });
        }

        radios.forEach(function (radio) {
            radio.addEventListener('change', apply);
        });

        apply();
    }

    function initReplaceSecret() {
        document.querySelectorAll('.nmo-replace-secret').forEach(function (button) {
            button.addEventListener('click', function () {
                var field = document.getElementById(button.getAttribute('data-target'));

                if (!field) {
                    return;
                }

                field.hidden = false;
                var input = field.querySelector('input');
                if (input) {
                    input.focus();
                }

                button.hidden = true;

                var masked = document.getElementById(button.getAttribute('data-target').replace('-field', '-masked'));
                if (masked) {
                    masked.hidden = true;
                }
            });
        });
    }

    /**
     * Reads the current value of a credential field, whichever of its
     * two possible DOM shapes is present: a plain input (no stored
     * value yet), or a masked display + a "Replace" field that's
     * either still hidden (untouched — send blank so the server keeps
     * what's already stored) or revealed (send what was typed).
     */
    function currentSecretValue(plainInputId, maskedFieldId) {
        var plainInput = document.getElementById(plainInputId);
        if (plainInput) {
            return plainInput.value;
        }

        var field = document.getElementById(maskedFieldId);
        if (field && !field.hidden) {
            var input = field.querySelector('input');
            return input ? input.value : '';
        }

        return '';
    }

    function initSharedUrlPreview() {
        var bucketInput = document.getElementById('nmo-shared-bucket');
        var regionInput = document.getElementById('nmo-region');
        var domainInput = document.getElementById('nmo-shared-domain');
        var preview = document.getElementById('nmo-shared-url-preview');

        if (!preview) {
            return;
        }

        function update() {
            var bucket = (bucketInput && bucketInput.value) || 'your-bucket';
            var region = (regionInput && regionInput.value) || 'region';
            var domain = (domainInput && domainInput.value.trim()) || (bucket + '.' + region + '.digitaloceanspaces.com');
            var key = sharedExampleKey();

            preview.textContent = 'https://' + domain.replace(/^https?:\/\//, '').replace(/\/$/, '') + '/' + key;
        }

        [bucketInput, regionInput, domainInput].forEach(function (el) {
            if (el) {
                el.addEventListener('input', update);
            }
        });

        update();
    }

    /**
     * One admin-ajax POST, same shape NMOBulkPopup uses internally —
     * for the one-shot calls on this screen that aren't a popup run.
     */
    function post(action, nonce, fields) {
        var payload = new URLSearchParams(Object.assign({
            action: action,
            _ajax_nonce: nonce || '',
        }, fields || {}));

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
     * NMOBulkPopup shows `i18n.stopped` when Stop is pressed; each popup
     * on this screen has its own wording for what stopping means.
     */
    function popupI18n(stoppedKey) {
        return Object.assign({}, settings.i18n, { stopped: settings.i18n[stoppedKey] });
    }

    function initTestConnection() {
        var button = document.getElementById('nmo-test-connection');
        var result = document.getElementById('nmo-test-connection-result');

        if (!button) {
            return;
        }

        button.addEventListener('click', function () {
            var accessKey = currentSecretValue('nmo-access-key', 'nmo-access-key-field');
            var secretKey = currentSecretValue('nmo-secret-key', 'nmo-secret-key-field');

            var bucketMode = document.querySelector('[data-mode-radio]:checked');
            bucketMode = bucketMode ? bucketMode.value : 'shared';

            var sharedBucket = document.getElementById('nmo-shared-bucket');
            var backupBucket = document.getElementById('nmo-backup-bucket');

            var fields = {
                region: document.getElementById('nmo-region').value,
                access_key: accessKey,
                secret_key: secretKey,
                bucket_mode: bucketMode,
                shared_bucket_name: sharedBucket ? sharedBucket.value : '',
                backup_bucket_name: backupBucket ? backupBucket.value.trim() : '',
            };

            document.querySelectorAll('.nmo-dedicated-table input').forEach(function (input) {
                if (input.name.indexOf('dedicated_bucket[') === 0) {
                    fields[input.name] = input.value;
                }
            });

            button.disabled = true;
            var originalText = button.textContent;
            button.textContent = settings.i18n ? settings.i18n.testing : 'Testing…';
            result.textContent = '';
            result.className = '';

            post('network_media_offload_test_connection', settings.testNonce, fields)
                .then(function (json) {
                    var message = json.data && json.data.message ? json.data.message : '';
                    result.textContent = message;
                    result.className = json.success ? 'is-success' : 'is-error';
                })
                .catch(function () {
                    result.textContent = settings.i18n ? settings.i18n.enterCredentialsFirst : 'Something went wrong.';
                    result.className = 'is-error';
                })
                .finally(function () {
                    button.disabled = false;
                    button.textContent = originalText;
                });
        });
    }

    /**
     * Both confirmable checkboxes on this screen (delete-on-delete,
     * remove-data-on-uninstall) via the shared engine in
     * admin-confirmable-toggle.js — see that file for why.
     */
    function initConfirmToggle(checkboxId, confirmedFieldId, messageKey) {
        var checkbox = document.getElementById(checkboxId);

        if (!checkbox || !window.NMOConfirmableToggle) {
            return;
        }

        window.NMOConfirmableToggle.init({
            sensitiveInput: checkbox,
            confirmedField: document.getElementById(confirmedFieldId),
            wasAlreadySelected: function () {
                return checkbox.getAttribute('data-was-enabled') === '1';
            },
            revert: function () {
                checkbox.checked = false;
            },
            message: (settings.i18n && settings.i18n[messageKey]) || 'Are you sure?',
        });
    }

    /**
     * "Process queue now": no admin-selected candidates at all (it
     * doesn't create jobs, it just drains ones that already exist) —
     * opens straight to the Progress screen, per NMOBulkPopup's
     * no-candidates path.
     */
    function initQueueDrain() {
        var button = document.getElementById('nmo-process-queue-now');

        if (!button || !window.NMOBulkPopup) {
            return;
        }

        button.addEventListener('click', function () {
            window.NMOBulkPopup.open({
                title: settings.i18n.queueDrainTitle,
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.queueDrainNonce,
                startAction: 'network_media_offload_start_queue_drain',
                tickAction: 'network_media_offload_tick_queue_drain',
                stopAction: 'network_media_offload_stop_queue_drain',
                i18n: popupI18n('queueDrainStopped'),
                renderProgress: function (progress) {
                    if (!progress) {
                        return '';
                    }

                    return settings.i18n.queueDrainProgress
                        .replace('%1$d', progress.processed)
                        .replace('%2$d', progress.remaining);
                },
            });
        });
    }

    /**
     * "Back up now": same no-review-table popup as "Process queue now".
     * Only rendered when no daily schedule is set.
     */
    function initBackupNow() {
        var button = document.getElementById('nmo-backup-now');

        if (!button || !window.NMOBulkPopup) {
            return;
        }

        button.addEventListener('click', function () {
            window.NMOBulkPopup.open({
                title: settings.i18n.backupTitle,
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.backupNonce,
                startAction: 'network_media_offload_start_backup',
                tickAction: 'network_media_offload_tick_backup',
                stopAction: 'network_media_offload_stop_backup',
                extraFields: {
                    name: document.getElementById('nmo-backup-name').value,
                    note: document.getElementById('nmo-backup-note').value,
                },
                i18n: popupI18n('backupStopped'),
                renderProgress: function (progress) {
                    if (!progress) {
                        return '';
                    }

                    return settings.i18n.backupProgress
                        .replace('%1$d', progress.mirrored)
                        .replace('%2$d', progress.archived)
                        .replace('%3$d', progress.failed);
                },
            });
        });
    }

    /**
     * Restore: the bucket and restore point are picked on the page, the
     * real counts are fetched for the confirmation, and only then does
     * the shared progress popup run the restore.
     */
    function initRestore() {
        var button = document.getElementById('nmo-restore-start');

        if (!button || !window.NMOBulkPopup) {
            return;
        }

        button.addEventListener('click', function () {
            var bucket = document.getElementById('nmo-restore-bucket').value;
            var run = document.querySelector('input[name="nmo_restore_run"]:checked');

            if (!bucket || !run) {
                window.alert(settings.i18n.restorePickBoth);
                return;
            }

            var fields = { bucket: bucket, run_id: run.value };

            button.disabled = true;

            post('network_media_offload_preview_restore', settings.restoreNonce, fields)
                .then(function (json) {
                    if (!json.success) {
                        window.alert((json.data && json.data.message) || settings.i18n.error);
                        return;
                    }

                    if (json.data.remove + json.data.restore === 0) {
                        window.alert(settings.i18n.restoreNothing);
                        return;
                    }

                    var question = settings.i18n.restoreConfirm
                        .replace('%1$s', bucket)
                        .replace('%2$s', run.getAttribute('data-restore-point'))
                        .replace('%3$d', json.data.restore)
                        .replace('%4$d', json.data.remove);

                    if (!window.confirm(question)) {
                        return;
                    }

                    window.NMOBulkPopup.open({
                        title: settings.i18n.restoreTitle,
                        ajaxUrl: settings.ajaxUrl,
                        nonce: settings.restoreNonce,
                        startAction: 'network_media_offload_start_restore',
                        tickAction: 'network_media_offload_tick_restore',
                        stopAction: 'network_media_offload_stop_restore',
                        extraFields: fields,
                        i18n: popupI18n('restoreStopped'),
                        renderProgress: function (progress) {
                            if (!progress) {
                                return '';
                            }

                            return settings.i18n.restoreProgress
                                .replace('%1$d', progress.restored)
                                .replace('%2$d', progress.removed)
                                .replace('%3$d', progress.failed)
                                .replace('%4$d', progress.remaining);
                        },
                    });
                })
                .catch(function () {
                    window.alert(settings.i18n.error);
                })
                .finally(function () {
                    button.disabled = false;
                });
        });
    }

    /**
     * "Audit all sites using this bucket": the bucket is picked on the
     * page, then the same no-review-table popup as "Process queue now".
     */
    function initNetworkAudit() {
        var button = document.getElementById('nmo-network-audit-start');

        if (!button || !window.NMOBulkPopup) {
            return;
        }

        button.addEventListener('click', function () {
            window.NMOBulkPopup.open({
                title: settings.i18n.networkAuditTitle,
                ajaxUrl: settings.ajaxUrl,
                nonce: settings.networkAuditNonce,
                startAction: 'network_media_offload_start_network_audit',
                tickAction: 'network_media_offload_tick_network_audit',
                stopAction: 'network_media_offload_stop_network_audit',
                extraFields: { bucket: document.getElementById('nmo-network-audit-bucket').value },
                i18n: popupI18n('networkAuditStopped'),
                renderProgress: function (progress) {
                    if (!progress) {
                        return '';
                    }

                    if (progress.done) {
                        return settings.i18n.networkAuditDone;
                    }

                    return settings.i18n.networkAuditProgress
                        .replace('%1$d', progress.audited + progress.failed)
                        .replace('%2$d', progress.total)
                        .replace('%3$d', progress.failed);
                },
            });
        });
    }

    /**
     * Claim, take over and "mark current" each say exactly what they do
     * before they happen (plan/12-STAGING-AND-DISASTER-RECOVERY.md B6).
     */
    function initOwnershipForms() {
        document.querySelectorAll('.nmo-ownership-form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    event.preventDefault();
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initOwnershipForms();
        initModeToggle();
        initReplaceSecret();
        initSharedUrlPreview();
        initTestConnection();
        initConfirmToggle('nmo-delete-on-delete', 'nmo-delete-on-delete-confirmed', 'confirmDeleteOnDelete');
        initConfirmToggle('nmo-remove-data-on-uninstall', 'nmo-remove-data-on-uninstall-confirmed', 'confirmRemoveDataOnUninstall');
        initQueueDrain();
        initBackupNow();
        initRestore();
        initNetworkAudit();
    });
})();
