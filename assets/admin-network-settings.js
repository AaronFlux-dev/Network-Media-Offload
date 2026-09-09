(function () {
    'use strict';

    var settings = window.networkMediaOffloadSettings || {};
    var patterns = window.networkMediaOffloadSettingsData || {};
    var EXAMPLE_BLOG_ID = '7';
    var EXAMPLE_FILENAME = 'photo.jpg';

    // String.prototype.replace() with a plain string argument only
    // replaces the first match — PHP's str_replace() (what
    // Support\ObjectKeyPattern::render() actually uses server-side for
    // this exact substitution) replaces every match. A custom prefix
    // pattern reusing the same placeholder twice (e.g.
    // "{year}/{year}/{filename}") used to render correctly here but
    // wrong in this live preview — split()/join() replaces every
    // occurrence of a literal string, matching str_replace(). See
    // plan/07-OPEN-QUESTIONS.md #38.
    function replaceAll(haystack, needle, replacement) {
        return haystack.split(needle).join(replacement);
    }

    function renderExampleKey(pattern, includeBlogId) {
        var now = new Date();
        var year = String(now.getFullYear());
        var month = String(now.getMonth() + 1).padStart(2, '0');

        var key = replaceAll(pattern, '{year}', year);
        key = replaceAll(key, '{month}', month);
        key = replaceAll(key, '{filename}', EXAMPLE_FILENAME);

        if (includeBlogId) {
            key = replaceAll(key, '{blog_id}', EXAMPLE_BLOG_ID);
        }

        return key;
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
            var key = renderExampleKey(patterns.sharedPattern || '', true);

            preview.textContent = 'https://' + domain.replace(/^https?:\/\//, '').replace(/\/$/, '') + '/' + key;
        }

        [bucketInput, regionInput, domainInput].forEach(function (el) {
            if (el) {
                el.addEventListener('input', update);
            }
        });

        update();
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
            var firstDedicatedBucket = document.querySelector('.nmo-dedicated-table input[name^="dedicated_bucket"]');

            var payload = new URLSearchParams({
                action: 'network_media_offload_test_connection',
                _ajax_nonce: settings.testNonce || '',
                region: document.getElementById('nmo-region').value,
                access_key: accessKey,
                secret_key: secretKey,
                bucket_mode: bucketMode,
                shared_bucket_name: sharedBucket ? sharedBucket.value : '',
                dedicated_bucket_name: firstDedicatedBucket ? firstDedicatedBucket.value : '',
            });

            button.disabled = true;
            var originalText = button.textContent;
            button.textContent = settings.i18n ? settings.i18n.testing : 'Testing…';
            result.textContent = '';
            result.className = '';

            fetch(settings.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: payload.toString(),
            })
                .then(function (response) {
                    return response.json();
                })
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
                i18n: settings.i18n,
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

    document.addEventListener('DOMContentLoaded', function () {
        initModeToggle();
        initReplaceSecret();
        initSharedUrlPreview();
        initTestConnection();
        initConfirmToggle('nmo-delete-on-delete', 'nmo-delete-on-delete-confirmed', 'confirmDeleteOnDelete');
        initConfirmToggle('nmo-remove-data-on-uninstall', 'nmo-remove-data-on-uninstall-confirmed', 'confirmRemoveDataOnUninstall');
        initQueueDrain();
    });
})();
