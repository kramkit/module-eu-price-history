(() => {
    'use strict';

    const runtime = document.querySelector('[data-kramkit-price-endpoint]');
    if (!runtime) {
        return;
    }
    const endpoint = new URL(runtime.dataset.kramkitPriceEndpoint, window.location.href);
    if (endpoint.origin !== window.location.origin) {
        return;
    }
    // Magento can resolve a store from the page URL before a store cookie exists.
    endpoint.searchParams.set('___store', runtime.dataset.store);

    const slotSelector = '[data-kramkit-price-id]';
    const conflictSelector = '[data-kramkit-price-conflict]';
    const priceSelector = [
        '.price-including-tax .price',
        '[data-price-type="finalPrice"] .price',
        '.final-price .price'
    ].join(',');
    const maxBatch = 48;
    const states = new Map();
    const locale = runtime.dataset.locale;
    const chartTemplate = document.querySelector('[data-kramkit-shopper-chart]');
    const productChartEnabled = chartTemplate && runtime.dataset.productChart === '1';
    const listingChartEnabled = chartTemplate && runtime.dataset.listingChart === '1';
    const chartSelector = '.kramkit-price-chart';
    let scanTimer;
    let refreshTimer;
    let refreshRequested = false;
    let refreshAt = 0;

    function normalized(text)
    {
        return text.normalize('NFKC').replace(/[\s\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/g, '');
    }

    function visible(node)
    {
        return node && node.getClientRects().length > 0 && getComputedStyle(node).visibility === 'visible';
    }

    function validId(value)
    {
        return /^[1-9]\d{0,9}$/.test(String(value));
    }

    function oneUnit(value)
    {
        return typeof value === 'string' && /^0*1(?:\.0+)?$/.test(value.trim());
    }

    function fields(root, pattern)
    {
        if (!root) {
            return [];
        }
        return Array.from(root.elements || root.querySelectorAll('input, select'))
            .filter(field => pattern.test(field.name) && !field.disabled)
            .filter(field => !['checkbox', 'radio'].includes(field.type) || field.checked);
    }

    function cartQuantity(id)
    {
        const field = document.querySelector(`[name="cart[${id}][qty]"]`);
        return field && oneUnit(field.value);
    }

    function groupedQuantity(id, form)
    {
        const field = fields(form, /^super_group\[\d+\]$/).find(input => input.name === `super_group[${id}]`);
        return field && oneUnit(field.value);
    }

    function configurable(root)
    {
        const values = new Map();
        for (const field of fields(root, /^super_attribute\[\d+\]$/)) {
            const id = field.name.match(/\[(\d+)\]/)[1];
            if (!validId(field.value) || values.has(id)) {
                return '';
            }
            values.set(id, field.value);
        }
        if (!values.size && root) {
            for (const element of root.querySelectorAll('[data-option-selected]')) {
                const id = element.dataset.attributeId;
                const option = element.dataset.optionSelected;
                if (!validId(id) || !validId(option) || values.has(id)) {
                    return '';
                }
                values.set(id, option);
            }
        }
        return Array.from(values).sort().map(([id, value]) => `${id}:${value}`).join(',');
    }

    function bundle(form)
    {
        const quantities = new Map();
        for (const field of fields(form, /^bundle_option_qty\[\d+\](?:\[\d+\])?$/)) {
            const pair = field.name.match(/\[(\d+)\]/g).map(part => part.slice(1, -1));
            const rawQuantity = field.value.trim();
            const quantity = String(Number(rawQuantity));
            quantities.set(pair.join(':'), /^\d+(?:\.0+)?$/.test(rawQuantity) && validId(quantity) ? quantity : '');
        }
        const selections = [];
        for (const field of fields(form, /^bundle_option\[\d+\](?:\[\d*\])?$/)) {
            const option = field.name.match(/\[(\d+)\]/)[1];
            const values = field.multiple ? Array.from(field.selectedOptions, item => item.value) : [field.value];
            for (const selection of values.filter(value => value && value !== '0')) {
                if (!validId(selection)) {
                    return '';
                }
                const specific = `${option}:${selection}`;
                const quantity = quantities.get(specific) ?? quantities.get(option);
                if (quantity === '') {
                    return '';
                }
                selections.push(quantity ? `${specific}:${quantity}` : specific);
            }
        }
        return selections.sort().join(',');
    }

    function placement(slot)
    {
        const id = slot.dataset.kramkitPriceId;
        const kind = slot.dataset.kramkitPriceKind;
        const parent = slot.dataset.kramkitPriceParent;
        if (!validId(id) || !visible(slot.parentElement)) {
            return null;
        }
        const form = document.getElementById('product_addtocart_form');
        switch (kind) {
            case 'list':
                return {group: 'products', id};
            case 'cart':
                return cartQuantity(id) ? {group: 'cart', id} : null;
            case 'grouped':
                return validId(parent) && groupedQuantity(id, form) ? {group: `grouped:${parent}`, id} : null;
            case 'simple':
            case 'configurable':
            case 'bundle': {
                const qty = fields(form, /^qty$/)[0];
                if (!form || (qty && !oneUnit(qty.value))) {
                    return null;
                }
                if (kind === 'simple') {
                    return {group: 'products', id};
                }
                const selection = kind === 'configurable' ? configurable(form) : bundle(form);
                return selection ? {group: `${kind}:${id}:${selection}`, id} : null;
            }
            case 'list-configurable': {
                const card = slot.closest('.product-item-info, .product-item');
                const selection = configurable(card);
                return selection ? {group: `configurable:${id}:${selection}`, id} : null;
            }
            default:
                return null;
        }
    }

    function clear(slot, state)
    {
        if (state.hasChart) {
            showChart(slot, state, null);
        }
        state.price = null;
        if (slot.firstChild) {
            slot.replaceChildren();
        }
        state.rendered = null;
    }

    function chartPlacement(slot)
    {
        return productChartEnabled && ['simple', 'configurable', 'bundle', 'grouped']
            .includes(slot.dataset.kramkitPriceKind);
    }

    function listingPlacement(slot)
    {
        return listingChartEnabled && slot.dataset.kramkitPriceKind === 'list';
    }

    function showChart(slot, state, chart, currency, listingKey)
    {
        const loadChart = listingKey ? controller => loadListingChart(slot, state, listingKey, controller) : null;
        state.hasChart = Boolean(chart || loadChart);
        document.dispatchEvent(new CustomEvent('kramkit:price-chart', {detail: {slot, chart, currency, loadChart}}));
    }

    function displayedPrice(root, offer)
    {
        const prices = root.querySelectorAll(priceSelector);
        const expected = new Set([normalized(offer.offer)]);
        try {
            const formatted = new Intl.NumberFormat(locale, {
                style: 'currency',
                currency: offer.currency,
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(Number(offer.offer_price));
            expected.add(normalized(formatted));
        } catch {
            // The storefront currency formatter still supplies a comparison.
        }
        return Array.from(prices).some(node => visible(node) && expected.has(normalized(node.textContent)));
    }

    function paint(slot, state)
    {
        const offer = state.offer;
        if (!offer || offer.validUntil <= performance.now()) {
            clear(slot, state);
            return;
        }
        const cart = slot.dataset.kramkitPriceKind === 'cart';
        const price = cart ? slot.parentElement : slot.previousElementSibling;
        const area = slot.closest('.product-item-info, .product-item, .product-info-main, tbody.cart, #bundleSummary')
            || slot.parentElement;
        if (!price || Array.from(area.querySelectorAll(conflictSelector)).some(visible)
            || (!offer.payable_label && !displayedPrice(price, offer))
            || (offer.payable_label && !cart)
        ) {
            clear(slot, state);
            return;
        }
        const chart = chartPlacement(slot) ? offer.price_chart : null;
        const listingKey = listingPlacement(slot) ? offer.price_chart_key : null;
        const content = JSON.stringify([
            offer.prior, offer.prior_label, offer.payable_label, offer.saving_label, offer.unit_label, chart, listingKey
        ]);
        if (state.rendered === content && state.price === price) {
            if ((chart || listingKey) && !slot.nextElementSibling?.matches(chartSelector)) {
                showChart(slot, state, chart, offer.currency, listingKey);
            }
            return;
        }
        const reference = document.createElement('span');
        const prior = document.createElement('s');
        prior.textContent = offer.prior;
        reference.append(offer.prior_label + ' ', prior);
        const lines = [reference];
        for (const value of [offer.payable_label, offer.saving_label, offer.unit_label]) {
            if (value) {
                const line = document.createElement('span');
                line.textContent = value;
                lines.push(line);
            }
        }
        slot.replaceChildren(...lines);
        state.price = price;
        state.rendered = content;
        if (chart || listingKey || state.hasChart) {
            showChart(slot, state, chart, offer.currency, listingKey);
        }
    }

    function scheduleRefresh()
    {
        clearTimeout(refreshTimer);
        if (document.hidden || !states.size) {
            return;
        }
        let delay = refreshAt - performance.now();
        for (const state of states.values()) {
            if (state.offer && state.offer.validUntil > performance.now()) {
                delay = Math.min(delay, state.offer.validUntil - performance.now());
            }
        }
        refreshTimer = setTimeout(() => schedule(true), Math.max(10, delay));
    }

    async function requestOffers(url, controller)
    {
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                mode: 'same-origin',
                cache: 'no-store',
                signal: controller.signal
            });
            if (response.ok) {
                const data = await response.json();
                if (data.store === runtime.dataset.store && data.currency === runtime.dataset.currency) {
                    return data;
                }
            }
        } catch {
            // An unsuccessful lookup cannot verify a disclosure.
        } finally {
            clearTimeout(timeout);
        }
        return null;
    }

    async function loadListingChart(slot, state, key, controller)
    {
        const id = slot.dataset.kramkitPriceId;
        const current = () => {
            if (document.hidden || !slot.isConnected || state.offer?.price_chart_key !== key
                || !listingPlacement(slot) || placement(slot)?.id !== id || state.signature !== `products|${id}`
            ) {
                return false;
            }
            paint(slot, state);
            return Boolean(state.rendered && state.hasChart);
        };
        if (!current()) {
            return null;
        }
        const url = new URL(endpoint);
        url.searchParams.set('listing_history', id);
        url.searchParams.set('chart_key', key);
        const started = performance.now();
        const data = await requestOffers(url, controller);
        const offer = data?.offers?.[id];
        const ttl = offer ? Date.parse(offer.expires_at) - data.now : 0;
        return offer?.price_chart && started + ttl > performance.now() && current() ? offer.price_chart : null;
    }

    async function load(group, entries)
    {
        const url = new URL(endpoint);
        if (entries.some(({slot}) => listingPlacement(slot))) {
            url.searchParams.set('listing_chart', '1');
        }
        if (productChartEnabled) {
            const chartIds = new Set(entries.filter(({slot}) => chartPlacement(slot)).map(({id}) => id));
            if (chartIds.size) {
                url.searchParams.set('history', '1');
                url.searchParams.set('history_ids', Array.from(chartIds).join(','));
            }
        }
        const [kind, product, ...selection] = group.split(':');
        const ids = Array.from(new Set(entries.map(entry => entry.id))).join(',');
        if (kind === 'products' || kind === 'cart') {
            url.searchParams.set(kind, ids);
        } else {
            url.searchParams.set('kind', kind);
            url.searchParams.set('product', product);
            url.searchParams.set('selection', kind === 'grouped' ? ids : selection.join(':'));
        }
        const started = performance.now();
        const request = Symbol();
        for (const {state} of entries) {
            state.request = request;
        }
        const data = await requestOffers(url, new AbortController());
        for (const {slot, state, signature, id} of entries) {
            if (states.get(slot) !== state || !slot.isConnected || state.signature !== signature || state.request !== request) {
                continue;
            }
            state.pending = false;
            const current = placement(slot);
            if (!current || `${current.group}|${current.id}` !== signature) {
                clear(slot, state);
                continue;
            }
            const offer = data?.offers?.[id];
            const ttl = offer ? Date.parse(offer.expires_at) - data.now : 0;
            if (offer && ttl > 0) {
                offer.validUntil = started + ttl;
                state.offer = offer;
            } else {
                state.offer = null;
            }
            paint(slot, state);
        }
        scheduleRefresh();
    }

    function scan(refresh)
    {
        if (refresh || !refreshAt) {
            refreshAt = performance.now() + 30000;
        }
        const groups = new Map();
        for (const [slot, state] of states) {
            if (!slot.isConnected) {
                clear(slot, state);
                states.delete(slot);
            }
        }
        for (const slot of document.querySelectorAll(slotSelector)) {
            const current = placement(slot);
            const signature = current ? `${current.group}|${current.id}` : '';
            const state = states.get(slot) || {signature: null, offer: null, pending: false};
            states.set(slot, state);
            const changed = state.signature !== signature;
            if (changed) {
                state.signature = signature;
                state.offer = null;
                state.pending = false;
                clear(slot, state);
            }
            paint(slot, state);
            if (!current || (!changed && !refresh) || state.pending || document.hidden) {
                continue;
            }
            if (!groups.has(current.group)) {
                groups.set(current.group, []);
            }
            groups.get(current.group).push({slot, state, signature, id: current.id});
        }
        for (const [group, entries] of groups) {
            for (let offset = 0; offset < entries.length; offset += maxBatch) {
                const batch = entries.slice(offset, offset + maxBatch);
                for (const {state} of batch) {
                    state.pending = true;
                }
                load(group, batch);
            }
        }
        scheduleRefresh();
    }

    function schedule(refresh = false)
    {
        refreshRequested = refreshRequested || refresh;
        if (!scanTimer) {
            scanTimer = setTimeout(() => {
                scanTimer = null;
                scan(refreshRequested);
                refreshRequested = false;
            }, 40);
        }
    }

    function checkVisibleOffers()
    {
        for (const [slot, state] of states) {
            if (!state.offer) {
                continue;
            }
            const current = placement(slot);
            if (!current || `${current.group}|${current.id}` !== state.signature) {
                state.offer = null;
                state.signature = null;
                state.pending = false;
                clear(slot, state);
            } else {
                paint(slot, state);
            }
        }
    }

    function observe()
    {
        const observer = new MutationObserver(changes => {
            for (const change of changes) {
                const node = change.target instanceof Element ? change.target : change.target.parentElement;
                if (node?.closest(slotSelector) || (chartTemplate && node?.closest(chartSelector))) {
                    continue;
                }
                const removedPrice = chartTemplate && Array.from(change.removedNodes).some(removed =>
                    removed instanceof Element && (removed.matches(slotSelector) || removed.querySelector(slotSelector))
                );
                if (node?.closest('.price-box, .price-as-configured, form, ' + conflictSelector)
                    || node?.querySelector(slotSelector) || removedPrice) {
                    checkVisibleOffers();
                    schedule();
                    break;
                }
            }
        });
        observer.observe(document.body, {
            attributes: true,
            attributeFilter: ['class', 'style', 'hidden', 'value', 'data-option-selected', 'data-price-amount'],
            childList: true,
            characterData: true,
            subtree: true
        });
    }

    function selectionChanged(event)
    {
        if (event.target instanceof Element
            && /^(qty$|super_attribute\[|bundle_option(?:_qty)?\[|super_group\[|cart\[)/.test(event.target.name || '')
        ) {
            checkVisibleOffers();
            schedule();
        }
    }

    document.addEventListener('input', selectionChanged);
    document.addEventListener('change', selectionChanged);
    document.addEventListener('visibilitychange', () => schedule(!document.hidden));
    window.addEventListener('pagehide', () => {
        clearTimeout(refreshTimer);
        clearTimeout(scanTimer);
        scanTimer = null;
        refreshRequested = false;
        for (const [slot, state] of states) {
            state.request = null;
            state.pending = false;
            state.offer = null;
            clear(slot, state);
        }
    });
    // A regular pageshow follows the initial scan. Only a restored page needs another lookup.
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            schedule(true);
        }
    });
    observe();
    schedule(true);
})();
