/**
 * Shared by every "turning this on/selecting this needs a one-time
 * confirmation" control across the network and per-site settings
 * screens (delete-on-delete, remove-data-on-uninstall, retention
 * policy) — a checkbox or a radio option, the underlying pattern is
 * the same: watch for a change into the sensitive state, skip the
 * dialog if it was already in that state, revert the selection on
 * cancel. `sensitiveInput` is the element whose `checked` becoming
 * true means the sensitive state was just selected; `wasAlreadySelected`
 * reports whether that was already true before this change (a plain
 * function so each caller can read it however its own markup exposes
 * it — a data-* attribute today, but callers own that detail, not this
 * file); `revert()` undoes the selection when the admin cancels —
 * unchecking a checkbox, or re-checking the other radio in a group,
 * depending on which shape this particular control is. Previously two
 * separate, near-identical implementations (network settings' checkbox
 * version, site settings' from-scratch radio version) — found during a
 * full-codebase audit. See plan/07-OPEN-QUESTIONS.md #38.
 */
window.NMOConfirmableToggle = (function () {
    'use strict';

    function init(config) {
        var sensitiveInput = config.sensitiveInput;
        var confirmedField = config.confirmedField;

        if (!sensitiveInput || !confirmedField) {
            return;
        }

        sensitiveInput.addEventListener('change', function () {
            if (!sensitiveInput.checked || config.wasAlreadySelected()) {
                return;
            }

            if (!window.confirm(config.message)) {
                config.revert();
                confirmedField.value = '0';
                return;
            }

            confirmedField.value = '1';
        });
    }

    return { init: init };
})();
