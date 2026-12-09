(function () {
    'use strict';

    function init() {
        var form = document.getElementById('paymos-settings-form');
        var statusEl = document.getElementById('paymos-settings-status');
        var copyBtn = document.getElementById('paymos-copy-webhook');
        var webhookInput = document.getElementById('paymos_webhook_url');
        var envBadge = document.getElementById('paymos-env-badge');

        if (copyBtn && webhookInput) {
            copyBtn.addEventListener('click', function () {
                var fallbackSelect = function () {
                    webhookInput.focus();
                    webhookInput.select();
                    if (statusEl) {
                        statusEl.textContent = 'Webhook URL selected — copy from the field.';
                    }
                };

                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText(webhookInput.value)
                        .then(function () {
                            if (statusEl) {
                                statusEl.textContent = 'Webhook URL copied.';
                            }
                        })
                        .catch(fallbackSelect);
                } else {
                    fallbackSelect();
                }
            });
        }

        if (!form) {
            return;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (statusEl) {
                statusEl.textContent = 'Saving...';
            }

            var submitUrl =
                form.getAttribute('action') ||
                (window.OC && typeof window.OC.generateUrl === 'function'
                    ? window.OC.generateUrl('/apps/paymos_payments/settings')
                    : '');

            if (!submitUrl) {
                if (statusEl) {
                    statusEl.textContent = 'Unable to resolve settings endpoint URL.';
                }
                return;
            }

            var payload = {
                api_key: (document.getElementById('paymos_api_key') || {}).value || '',
                api_secret: (document.getElementById('paymos_api_secret') || {}).value || '',
                project_id: (document.getElementById('paymos_project_id') || {}).value || '',
                webhook_secret: (document.getElementById('paymos_webhook_secret') || {}).value || '',
                base_url: (document.getElementById('paymos_base_url') || {}).value || '',
                webhook_tolerance: (document.getElementById('paymos_webhook_tolerance') || {}).value || '300'
            };

            var headers = {
                'Content-Type': 'application/json',
                'Accept': 'application/json, application/problem+json'
            };
            var requestToken =
                (window.OC && window.OC.requestToken) ||
                (document.head && document.head.getAttribute('data-requesttoken')) ||
                '';
            if (requestToken) {
                headers.requesttoken = requestToken;
            }

            fetch(submitUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: JSON.stringify(payload)
            })
                .then(function (response) {
                    return response.text().then(function (rawText) {
                        var data = null;
                        if (rawText) {
                            try {
                                data = JSON.parse(rawText);
                            } catch (e) {
                                data = null;
                            }
                        }
                        return { ok: response.ok, status: response.status, data: data };
                    });
                })
                .then(function (result) {
                    if (!result.ok) {
                        if (statusEl) {
                            statusEl.textContent =
                                (result.data && (result.data.detail || result.data.title)) ||
                                'Failed to save settings (HTTP ' + result.status + ').';
                        }
                        return;
                    }

                    var apiSecretEl = document.getElementById('paymos_api_secret');
                    var whSecretEl = document.getElementById('paymos_webhook_secret');
                    if (apiSecretEl) {
                        apiSecretEl.value = '';
                    }
                    if (whSecretEl) {
                        whSecretEl.value = '';
                    }
                    if (envBadge && result.data && result.data.environment) {
                        envBadge.textContent = result.data.environment;
                    }
                    if (statusEl) {
                        statusEl.textContent = 'Settings saved.';
                    }
                })
                .catch(function () {
                    if (statusEl) {
                        statusEl.textContent = 'Network error while saving settings.';
                    }
                });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
