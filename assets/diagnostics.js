/* Local clipboard only. This action never sends a request. */
(function () {
    'use strict';
    var button = document.querySelector('[data-tradegear-copy-report]');
    var report = document.querySelector('[data-tradegear-setup-report]');
    var status = document.getElementById('tradegear-copy-status');
    if (!button || !report || !status) return;
    button.addEventListener('click', async function () {
        try {
            if (!navigator.clipboard || !window.isSecureContext) throw new Error('clipboard unavailable');
            await navigator.clipboard.writeText(report.value);
            status.textContent = status.dataset.copied;
        } catch (_) {
            report.focus();
            report.select();
            status.textContent = status.dataset.manual;
        }
    });
}());
