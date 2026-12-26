(function () {
    'use strict';

    var config = window.WCTBP_ADMIN || {};

    function text(key, fallback) {
        return typeof config[key] === 'string' && config[key] !== '' ? config[key] : fallback;
    }

    function bulkState(form) {
        var pairs = form.querySelectorAll('input[data-wctbp-row-check]:checked').length;
        var destinations = form.querySelectorAll('input[data-wctbp-bulk-destination]:checked').length;
        var opField = form.querySelector('[data-wctbp-bulk-operation]');
        var operation = opField ? opField.value : 'sync';
        var confirmBox = form.querySelector('[data-wctbp-confirm-destructive]');
        return {
            pairs: pairs,
            destinations: destinations,
            total: pairs * destinations,
            operation: operation,
            destructive: operation === 'resync' || operation === 'unpublish',
            confirmed: confirmBox ? confirmBox.checked : true
        };
    }

    function syncCheckAll() {
        document.querySelectorAll('input[data-wctbp-check-all]').forEach(function (master) {
            var form = master.closest('form') || document;
            var boxes = form.querySelectorAll('input[data-wctbp-row-check]');
            var checked = 0;
            boxes.forEach(function (box) {
                if (box.checked) {
                    checked++;
                }
            });
            master.checked = boxes.length > 0 && checked === boxes.length;
            master.indeterminate = checked > 0 && checked < boxes.length;
        });
    }

    function updateBulkUi() {
        syncCheckAll();
        document.querySelectorAll('form[data-wctbp-bulk]').forEach(function (form) {
            var state = bulkState(form);
            var counter = form.querySelector('[data-wctbp-bulk-count]');
            if (counter) {
                counter.textContent = text('bulkCountLabel', 'تعداد کل عملیات: ') + String(state.total);
            }
            var messages = [];
            if (state.total === 0) {
                messages.push(text('bulkEmpty', ''));
            }
            if (state.total > 20) {
                messages.push(text('bulkLarge', ''));
            }
            if (state.total > 5000) {
                messages.push(text('bulkLimit', ''));
            }
            if (state.destructive && !state.confirmed) {
                messages.push(text('bulkConfirmDestructive', ''));
            }
            var hint = form.querySelector('[data-wctbp-bulk-hint]');
            if (hint) {
                hint.textContent = messages.filter(Boolean).join(' ');
                hint.classList.toggle('is-error', messages.length > 0);
            }
            var confirmBox = form.querySelector('[data-wctbp-confirm-destructive]');
            if (confirmBox) {
                var confirmLabel = confirmBox.closest('label');
                if (confirmLabel) {
                    confirmLabel.classList.toggle('is-required', state.destructive && !confirmBox.checked);
                }
            }
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (form.hasAttribute('data-wctbp-bulk')) {
            var state = bulkState(form);
            if (state.total === 0 || state.total > 5000 || (state.destructive && !state.confirmed)) {
                event.preventDefault();
                updateBulkUi();
                var hint = form.querySelector('[data-wctbp-bulk-hint]');
                if (hint) {
                    hint.scrollIntoView({block: 'nearest'});
                }
                return;
            }
        }
        var submitter = event.submitter || null;
        var message = (submitter && submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm') || '';
        if (message) {
            if (!window.confirm(message)) {
                event.preventDefault();
                return;
            }
            form.querySelectorAll('[data-wctbp-confirm-field]').forEach(function (field) {
                field.checked = true;
            });
            if (!form.querySelector('[name="_wctbp_confirmed"]')) {
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = '_wctbp_confirmed';
                hidden.value = '1';
                form.appendChild(hidden);
            }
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
        if (!(target instanceof HTMLInputElement) && !(target instanceof HTMLSelectElement)) {
            return;
        }
        if (target instanceof HTMLInputElement && target.hasAttribute('data-wctbp-check-all')) {
            var scope = target.closest('form') || document;
            scope.querySelectorAll('input[data-wctbp-row-check]').forEach(function (box) {
                box.checked = target.checked;
            });
        }
        if (target.hasAttribute('data-wctbp-row-check')
            || target.hasAttribute('data-wctbp-bulk-destination')
            || target.hasAttribute('data-wctbp-confirm-destructive')
            || target.hasAttribute('data-wctbp-bulk-operation')
            || target.hasAttribute('data-wctbp-check-all')) {
            updateBulkUi();
        }
    });

    /* ------------------------------------------------------ live search */

    function initSearch(input) {
        var form = input.closest('form');
        var results = form ? form.querySelector('[data-wctbp-search-results]') : document.querySelector('[data-wctbp-search-results]');
        if (!form || !results) {
            return;
        }
        var timer = null;
        var controller = null;
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-autocomplete', 'list');

        function hide() {
            results.hidden = true;
            results.innerHTML = '';
            input.setAttribute('aria-expanded', 'false');
        }

        function renderMessage(message, className) {
            results.innerHTML = '';
            var div = document.createElement('div');
            div.className = className;
            div.textContent = message;
            results.appendChild(div);
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function renderItems(items) {
            results.innerHTML = '';
            items.forEach(function (item) {
                var link = document.createElement('a');
                link.href = String(item.url || '#');
                link.setAttribute('role', 'option');
                if (item.image) {
                    var img = document.createElement('img');
                    img.src = String(item.image);
                    img.alt = '';
                    img.loading = 'lazy';
                    link.appendChild(img);
                }
                var main = document.createElement('span');
                main.className = 'wctbp-search-result-main';
                var title = document.createElement('span');
                title.className = 'wctbp-search-result-title';
                title.textContent = String(item.title || '');
                main.appendChild(title);
                var subParts = [];
                if (item.variation_title) {
                    subParts.push(text('variationLabel', 'تنوع') + ': ' + item.variation_title);
                }
                subParts.push('#' + item.id);
                if (item.type_label) {
                    subParts.push(item.type_label);
                }
                if (item.sku) {
                    subParts.push('SKU: ' + item.sku);
                }
                if (item.stock_label) {
                    subParts.push(item.stock_label);
                }
                var sub = document.createElement('span');
                sub.className = 'wctbp-search-result-sub';
                sub.textContent = subParts.join(' · ');
                main.appendChild(sub);
                link.appendChild(main);
                var meta = document.createElement('span');
                meta.className = 'wctbp-result-meta';
                meta.textContent = item.price ? String(item.price) : '';
                link.appendChild(meta);
                results.appendChild(link);
            });
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        input.addEventListener('input', function () {
            var term = input.value.trim();
            window.clearTimeout(timer);
            if (term.length < 2) {
                hide();
                return;
            }
            renderMessage(text('searching', '…'), 'wctbp-search-loading');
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
                        renderMessage(text('searchError', ''), 'wctbp-search-empty');
                        return;
                    }
                    if (!payload.data.items.length) {
                        renderMessage(text('noResults', ''), 'wctbp-search-empty');
                        return;
                    }
                    renderItems(payload.data.items);
                }).catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    renderMessage(text('searchError', ''), 'wctbp-search-empty');
                });
            }, 250);
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                hide();
                return;
            }
            if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
                return;
            }
            var links = Array.prototype.slice.call(results.querySelectorAll('a'));
            if (!links.length) {
                return;
            }
            event.preventDefault();
            var current = links.indexOf(document.activeElement);
            var next = event.key === 'ArrowDown'
                ? (current < 0 ? 0 : (current + 1) % links.length)
                : (current <= 0 ? links.length - 1 : current - 1);
            links[next].focus();
        });

        form.addEventListener('submit', function () {
            hide();
        });

        document.addEventListener('click', function (event) {
            if (!results.hidden && !results.contains(event.target) && event.target !== input) {
                hide();
            }
        });
    }

    /* --------------------------------------------------- template chips */

    document.addEventListener('click', function (event) {
        var button = event.target instanceof Element ? event.target.closest('[data-wctbp-insert]') : null;
        if (!button) {
            return;
        }
        var scope = button.closest('form') || document;
        var textarea = scope.querySelector('[data-wctbp-template-body]') || document.querySelector('[data-wctbp-template-body]');
        if (!textarea) {
            return;
        }
        event.preventDefault();
        var token = button.getAttribute('data-wctbp-insert') || '';
        var start = typeof textarea.selectionStart === 'number' ? textarea.selectionStart : textarea.value.length;
        var end = typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : textarea.value.length;
        var value = textarea.value;
        textarea.value = value.slice(0, start) + token + value.slice(end);
        var pos = start + token.length;
        textarea.focus();
        if (typeof textarea.setSelectionRange === 'function') {
            textarea.setSelectionRange(pos, pos);
        }
        textarea.dispatchEvent(new Event('input', {bubbles: true}));
    });

    /* -------------------------------------------- live template preview */

    function initTemplatePreview() {
        var root = document.querySelector('[data-wctbp-template-preview]');
        if (!root) {
            return;
        }
        var output = root.querySelector('[data-wctbp-template-preview-output]');
        var status = root.querySelector('[data-wctbp-preview-status]');
        var form = document.querySelector('[data-wctbp-template-form]');
        var textarea = document.querySelector('[data-wctbp-template-body]');
        var productSelect = root.querySelector('[data-wctbp-preview-product]');
        var destinationSelect = root.querySelector('[data-wctbp-preview-destination]');
        if (!output || !form || !textarea || !productSelect || !destinationSelect) {
            return;
        }
        var templateId = root.getAttribute('data-template-id') || '0';
        var timer = null;
        var controller = null;

        function refresh() {
            var target = productSelect.value || '';
            var parts = target.split(':');
            var destinationId = destinationSelect.value || '0';
            if (!parts[0] || destinationId === '0') {
                return;
            }
            if (controller) {
                controller.abort();
            }
            controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            output.classList.add('is-loading');
            if (status) {
                status.textContent = text('previewLoading', '…');
            }
            var params = new URLSearchParams();
            params.append('action', 'wctbp_template_preview');
            params.append('nonce', config.previewNonce || '');
            params.append('product_id', parts[0]);
            params.append('variation_id', parts[1] || '0');
            params.append('destination_id', destinationId);
            params.append('template_id', templateId);
            params.append('body', textarea.value);
            fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: params.toString(),
                signal: controller ? controller.signal : undefined
            }).then(function (response) {
                return response.json();
            }).then(function (payload) {
                output.classList.remove('is-loading');
                if (!payload || !payload.success || !payload.data) {
                    if (status) {
                        status.textContent = text('previewError', '');
                    }
                    return;
                }
                if (status) {
                    status.textContent = '';
                }
                if (typeof payload.data.html === 'string') {
                    output.innerHTML = payload.data.html;
                }
            }).catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }
                output.classList.remove('is-loading');
                if (status) {
                    status.textContent = text('previewError', '');
                }
            });
        }

        textarea.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(refresh, 350);
        });
        productSelect.addEventListener('change', refresh);
        destinationSelect.addEventListener('change', refresh);
    }

    /* ------------------------------------------ collapsible sections */
    var SECTION_STORAGE_KEY = 'wctbp_sections_v1';

    function sectionElements(root) {
        return Array.prototype.slice.call((root || document).querySelectorAll('details[data-wctbp-section]'));
    }

    function readSectionState() {
        try {
            var raw = window.localStorage ? window.localStorage.getItem(SECTION_STORAGE_KEY) : null;
            var parsed = raw ? JSON.parse(raw) : {};
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (error) {
            return {};
        }
    }

    function writeSectionState(state) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem(SECTION_STORAGE_KEY, JSON.stringify(state));
            }
        } catch (error) {
            // Private mode / storage disabled: state simply is not persisted.
        }
    }

    function applyStoredSectionState() {
        var state = readSectionState();
        sectionElements().forEach(function (details) {
            var id = details.getAttribute('data-wctbp-section');
            if (!id) {
                return;
            }
            if (Object.prototype.hasOwnProperty.call(state, id)) {
                details.open = !!state[id];
            }
        });
    }

    function bindSectionPersistence() {
        sectionElements().forEach(function (details) {
            if (details.getAttribute('data-wctbp-section-bound') === '1') {
                return;
            }
            details.setAttribute('data-wctbp-section-bound', '1');
            details.addEventListener('toggle', function () {
                var id = details.getAttribute('data-wctbp-section');
                if (!id) {
                    return;
                }
                var state = readSectionState();
                state[id] = !!details.open;
                writeSectionState(state);
            });
        });
    }

    function setAllSections(open) {
        var state = readSectionState();
        sectionElements().forEach(function (details) {
            details.open = !!open;
            var id = details.getAttribute('data-wctbp-section');
            if (id) {
                state[id] = !!open;
            }
        });
        writeSectionState(state);
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (target.closest('[data-wctbp-open-all]')) {
            event.preventDefault();
            setAllSections(true);
        } else if (target.closest('[data-wctbp-close-all]')) {
            event.preventDefault();
            setAllSections(false);
        }
    });

    /* ------------------------------------------- channel route UI */
    function initProviderRouteUi() {
        var providerInputs = document.querySelectorAll('input[name="provider"][type="radio"]');
        function updateProviderFields() {
            var selected = document.querySelector('input[name="provider"][type="radio"]:checked');
            var provider = selected ? selected.value : 'telegram';
            document.querySelectorAll('[data-wctbp-provider-fields]').forEach(function (element) {
                var match = element.getAttribute('data-wctbp-provider-fields') === provider;
                element.hidden = !match;
                element.style.display = match ? '' : 'none';
            });
        }
        if (providerInputs.length) {
            providerInputs.forEach(function (input) {
                input.addEventListener('change', updateProviderFields);
            });
            updateProviderFields();
        }
        var routeInputs = document.querySelectorAll('input[name="route_mode"]');
        function updateRoutePanels() {
            var selected = document.querySelector('input[name="route_mode"]:checked');
            var mode = selected ? selected.value : 'direct';
            document.querySelectorAll('[data-wctbp-route-panel]').forEach(function (element) {
                var expected = element.getAttribute('data-wctbp-route-panel') || '';
                var match = expected === '' || expected === mode;
                element.hidden = !match;
                element.style.display = match ? '' : 'none';
            });
        }
        if (routeInputs.length) {
            routeInputs.forEach(function (input) {
                input.addEventListener('change', updateRoutePanels);
            });
            updateRoutePanels();
        }
    }

    /* ------------------------------------------- schedule form UI */
    function initScheduleForms() {
        var forms = document.querySelectorAll('[data-wctbp-schedule-form]');
        if (!forms.length) {
            return;
        }
        var dt = window.WCTBPDateTime || null;
        forms.forEach(function (form) {
            var filter = form.querySelector('[data-wctbp-schedule-filter]');
            if (filter) {
                var items = form.querySelectorAll('[data-wctbp-schedule-search]');
                filter.addEventListener('input', function () {
                    var raw = dt ? dt.toLatinDigits(filter.value) : filter.value;
                    var term = raw.trim().toLowerCase();
                    items.forEach(function (item) {
                        var hay = String(item.getAttribute('data-wctbp-schedule-search') || '').toLowerCase();
                        var hide = term !== '' && hay.indexOf(term) === -1;
                        item.hidden = hide;
                        item.style.display = hide ? 'none' : '';
                    });
                });
            }
            var dateInput = form.querySelector('[data-wctbp-schedule-date]');
            var timeInput = form.querySelector('[data-wctbp-schedule-time]');
            var preview = form.querySelector('[data-wctbp-schedule-preview]');
            if (!dateInput || !timeInput || !preview || !dt) {
                return;
            }
            var refreshPreview = function () {
                var dateValue = dateInput.value.trim();
                var timeValue = timeInput.value.trim();
                if (dateValue === '' && timeValue === '') {
                    preview.textContent = '';
                    preview.classList.remove('is-error');
                    return;
                }
                var parsed = dt.parseLocal(dateValue, timeValue);
                if (!parsed.ok) {
                    preview.textContent = parsed.error || text('scheduleInvalid', 'تاریخ یا ساعت معتبر نیست.');
                    preview.classList.add('is-error');
                    return;
                }
                if (parsed.timestamp <= Math.floor(Date.now() / 1000)) {
                    preview.textContent = text('schedulePast', 'زمان انتخاب‌شده گذشته است؛ تاریخ/ساعت آینده به وقت تهران وارد کنید.');
                    preview.classList.add('is-error');
                    return;
                }
                preview.classList.remove('is-error');
                preview.textContent = text('schedulePreviewLabel', 'زمان اجرا به وقت تهران: ') + dt.formatUtc(parsed.utc, 'datetime');
            };
            dateInput.addEventListener('input', refreshPreview);
            timeInput.addEventListener('input', refreshPreview);
            dateInput.addEventListener('change', refreshPreview);
            timeInput.addEventListener('change', refreshPreview);
            refreshPreview();
        });
    }

    function initScrollableTables() {
        document.querySelectorAll('.wctbp-table-wrap').forEach(function (wrap) {
            var update = function () {
                if (wrap.scrollWidth > wrap.clientWidth + 1) {
                    wrap.setAttribute('tabindex', '0');
                    wrap.setAttribute('role', 'region');
                    wrap.setAttribute('aria-label', text('scrollableTableLabel', 'جدول قابل پیمایش'));
                } else {
                    wrap.removeAttribute('tabindex');
                    wrap.removeAttribute('role');
                    wrap.removeAttribute('aria-label');
                }
            };
            update();
            window.addEventListener('resize', update);
        });
    }

    function init() {
        if (window.WCTBPDateTime) {
            window.WCTBPDateTime.enhance(document);
        }
        applyStoredSectionState();
        bindSectionPersistence();
        initProviderRouteUi();
        initScheduleForms();
        initScrollableTables();
        document.querySelectorAll('input[data-wctbp-search]').forEach(initSearch);
        initTemplatePreview();
        updateBulkUi();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
