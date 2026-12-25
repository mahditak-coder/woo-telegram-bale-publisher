(function () {
    'use strict';

    var config = window.WCTBP_ADMIN || {};

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var submitter = event.submitter || null;
        var message = (submitter && submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm') || '';
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }
        if (form.dataset.wctbpSubmitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.wctbpSubmitting = '1';
    });

    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-wctbp-submitting]').forEach(function (form) {
            form.dataset.wctbpSubmitting = '';
        });
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target instanceof HTMLInputElement && target.hasAttribute('data-wctbp-check-all')) {
            var scope = target.closest('form') || document;
            scope.querySelectorAll('input[data-wctbp-row-check]').forEach(function (box) {
                box.checked = target.checked;
            });
        }
    });

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function initSearch(input) {
        var form = input.closest('form');
        var results = document.querySelector('[data-wctbp-search-results]');
        if (!form || !results) {
            return;
        }
        var timer = null;
        var controller = null;

        function hide() {
            results.hidden = true;
            results.innerHTML = '';
        }

        input.addEventListener('input', function () {
            var term = input.value.trim();
            window.clearTimeout(timer);
            if (term.length < 2) {
                hide();
                return;
            }
            timer = window.setTimeout(function () {
                if (controller) {
                    controller.abort();
                }
                controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
                var params = new URLSearchParams();
                params.append('action', 'wctbp_product_search');
                params.append('nonce', config.searchNonce || '');
                params.append('term', term);
                fetch(config.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                    body: params.toString(),
                    signal: controller ? controller.signal : undefined
                }).then(function (response) {
                    return response.json();
                }).then(function (payload) {
                    if (!payload || !payload.success || !payload.data || !Array.isArray(payload.data.items)) {
                        hide();
                        return;
                    }
                    var items = payload.data.items;
                    if (!items.length) {
                        results.innerHTML = '<div class="wctbp-search-empty">' + escapeHtml(config.noResults || '') + '</div>';
                        results.hidden = false;
                        return;
                    }
                    var html = '';
                    items.forEach(function (item) {
                        var meta = '#' + escapeHtml(item.id) + ' · ' + escapeHtml(item.type || '') + (item.price ? ' · ' + item.price : '');
                        html += '<a href="' + escapeHtml(item.url) + '"><span>' + escapeHtml(item.title) + (item.sku ? ' <small>(' + escapeHtml(item.sku) + ')</small>' : '') + '</span><span class="wctbp-result-meta">' + meta + '</span></a>';
                    });
                    results.innerHTML = html;
                    results.hidden = false;
                }).catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    hide();
                });
            }, 250);
        });

        document.addEventListener('click', function (event) {
            if (!results.hidden && !results.contains(event.target) && event.target !== input) {
                hide();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-wctbp-search]').forEach(initSearch);
    });
})();
