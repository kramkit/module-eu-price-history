'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

const source = readFileSync(join(__dirname, '../../view/frontend/web/js/price-history.js'), 'utf8');

// Exercise the production scheduler with a controlled clock and a read-only product grid.
function grid(count, enabled = true)
{
    const events = new Map();
    const timers = new Map();
    const requests = [];
    const runtime = {dataset: {
        kramkitPriceEndpoint: '/offer/', store: 'default', currency: 'EUR', locale: 'en-US',
        listingChart: enabled ? '1' : '0'
    }};
    const slots = Array.from({length: count}, (_, i) => ({
        dataset: {kramkitPriceId: String(i + 1), kramkitPriceKind: 'list'},
        parentElement: {getClientRects: () => [1]},
        isConnected: true
    }));
    const listen = (event, handler) => events.set(event, handler);
    runInNewContext(source, {
        URL, AbortController, performance,
        window: {location: new URL('https://shop.example/'), addEventListener: listen},
        document: {
            addEventListener: listen,
            getElementById: () => null,
            querySelector: key => key.includes('endpoint') ? runtime : {},
            querySelectorAll: () => slots
        },
        MutationObserver: class { observe() {} },
        getComputedStyle: () => ({visibility: 'visible'}),
        setTimeout: (callback, delay) => {
            timers.set(callback, delay);
            return callback;
        },
        clearTimeout: callback => timers.delete(callback),
        fetch: (url, options) => {
            const response = Promise.withResolvers();
            requests.push({url, options, complete: () => response.resolve({
                ok: true, json: async () => ({store: 'default', currency: 'EUR', offers: {}})
            })});
            return response.promise;
        }
    });
    return {
        requests,
        emit: (name, persisted = false) => events.get(name)({persisted}),
        flush: async () => {
            for (const [callback, delay] of timers) {
                if (delay === 40) {
                    timers.delete(callback);
                    callback();
                }
            }
            await new Promise(resolve => setImmediate(resolve));
        }
    };
}

test('the initial pageshow never repeats a completed lookup, but a restored page is checked again', async () => {
    const page = grid(2);
    await page.flush();
    const first = page.requests[0];
    assert.equal(first.url.searchParams.get('products'), '1,2');
    assert.equal(first.url.searchParams.get('listing_chart'), '1');
    assert.equal(first.url.searchParams.has('history'), false);
    assert.equal(first.url.searchParams.has('listing_history'), false);
    assert.equal(first.options.cache, 'no-store');
    first.complete();
    await page.flush();
    page.emit('pageshow');
    await page.flush();
    assert.equal(page.requests.length, 1);
    page.emit('pagehide');
    page.emit('pageshow', true);
    await page.flush();
    assert.equal(page.requests.length, 2);
    page.requests[1].complete();
    await page.flush();
});

test('a pending lookup does not block a new audience after restoration', async () => {
    const page = grid(1, false);
    await page.flush();
    page.emit('pagehide');
    page.emit('pageshow', true);
    await page.flush();
    assert.equal(page.requests.length, 2);
    assert.equal(page.requests[1].url.searchParams.has('listing_chart'), false);
    page.requests[1].complete();
    page.requests[0].complete();
    await page.flush();
});

test('large grids respect the endpoint limit', async () => {
    const page = grid(100);
    await page.flush();
    assert.deepEqual(page.requests.map(r => r.url.searchParams.get('products').split(',').length), [48, 48, 4]);
    page.requests.forEach(r => r.complete());
    await page.flush();
});
