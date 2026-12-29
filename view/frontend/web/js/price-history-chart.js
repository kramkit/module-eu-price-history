(() => {
    'use strict';

    const template = document.querySelector('[data-kramkit-shopper-chart]');
    const runtime = document.querySelector('[data-kramkit-price-endpoint]');
    if (!template || !runtime) {
        return;
    }
    const panels = new WeakMap();
    const locale = runtime.dataset.locale;
    let openListing;

    function writeTime(time, instant, formatter)
    {
        const date = new Date(instant * 1000);
        time.dateTime = date.toISOString();
        time.textContent = formatter.format(date);
    }

    function drawPlot(panel, chart, money, dates, moments)
    {
        const {steps, ends} = chart;
        const first = steps[0][0];
        const prices = steps.map(([, price]) => BigInt(price.replace('.', '')));
        const high = prices.reduce((a, b) => a > b ? a : b);
        const low = prices.reduce((a, b) => a < b ? a : b);
        const span = Number(high - low);
        const x = instant => (400 * (instant - first) / (ends - first)).toFixed(3);
        const y = price => (span ? 104 - 100 * Number(price - low) / span : 54).toFixed(3);
        const line = [`M0 ${y(prices[0])}`];
        for (let i = 1; i < steps.length; i++) {
            line.push(`H${x(steps[i][0])} V${y(prices[i])}`);
        }
        line.push('H400');

        panel.classList.toggle('kramkit-price-chart--flat', !span);
        panel.querySelector('[data-chart-line]').setAttribute('d', line.join(' '));
        panel.querySelector('[data-chart-high]').textContent = span ? money.format(steps[prices.indexOf(high)][1]) : '';
        const index = prices.indexOf(low);
        const label = money.format(steps[index][1]);
        panel.querySelector('[data-chart-low]').textContent = label;
        const controls = panel.querySelector('[data-chart-controls]');
        const prev = controls.querySelector('[data-chart-prev]');
        const next = controls.querySelector('[data-chart-next]');
        const plot = panel.querySelector('svg');
        const band = panel.querySelector('[data-chart-band]');
        const periods = panel.querySelector('.kramkit-price-chart__periods');
        let selected = -1;
        function select(i)
        {
            if (i === selected || i < 0 || i >= steps.length) {
                return;
            }
            selected = i;
            const [start, value] = steps[i];
            const until = steps[i + 1]?.[0] ?? ends;
            const middle = x((start + until) / 2);
            band.setAttribute('x', x(start));
            band.setAttribute('width', Math.max(0, x(until) - x(start)));
            panel.querySelector('[data-chart-marker]').setAttribute('d', `M${middle} ${y(prices[i])} h0.001`);
            panel.querySelector('[data-chart-minimum]').hidden = prices[i] !== low;
            panel.querySelector('[data-chart-selected]').hidden = prices[i] === low;
            panel.querySelector('[data-minimum-price]').textContent = money.format(value);
            writeTime(panel.querySelector('[data-minimum-from]'), start, moments);
            writeTime(panel.querySelector('[data-minimum-until]'), until, moments);
            controls.querySelector('[data-chart-counter]').textContent = `${i + 1} / ${steps.length}`;
            prev.setAttribute('aria-disabled', String(i === 0));
            next.setAttribute('aria-disabled', String(i === steps.length - 1));
            markRow();
        }
        function markRow()
        {
            periods.querySelector('tr[aria-current]')?.removeAttribute('aria-current');
            periods.querySelector('tbody').rows[selected]?.setAttribute('aria-current', 'true');
        }
        if (steps.length > 1) {
            controls.hidden = false;
            prev.addEventListener('click', () => select(selected - 1));
            next.addEventListener('click', () => select(selected + 1));
            controls.addEventListener('keydown', event => {
                const keys = {ArrowLeft: selected - 1, ArrowRight: selected + 1, Home: 0, End: steps.length - 1};
                if (Object.hasOwn(keys, event.key)) {
                    event.preventDefault();
                    select(keys[event.key]);
                }
            });
            plot.addEventListener('click', event => {
                const box = plot.getBoundingClientRect();
                if (box.width > 0) {
                    const instant = first + (event.clientX - box.left) / box.width * (ends - first);
                    const after = steps.findIndex(([time]) => time > instant);
                    select(after === -1 ? steps.length - 1 : after - 1);
                }
            });
        }
        select(index);
        periods.addEventListener('toggle', () => {
            fillPeriods(periods, chart, money, moments);
            markRow();
        }, {once: true});
        writeTime(panel.querySelector('[data-chart-from]'), first, dates);
        writeTime(panel.querySelector('[data-chart-until]'), ends, dates);
    }

    function fillPeriods(table, chart, money, moments)
    {
        const periods = document.createDocumentFragment();
        chart.steps.forEach(([start, price], i) => {
            const row = document.createElement('tr');
            for (const instant of [start, chart.steps[i + 1]?.[0] ?? chart.ends]) {
                const cell = row.insertCell();
                const time = document.createElement('time');
                writeTime(time, instant, moments);
                cell.append(time);
            }
            row.insertCell().textContent = money.format(price);
            periods.append(row);
        });
        table.querySelector('tbody').append(periods);
    }

    document.addEventListener('kramkit:price-chart', ({detail: {slot, chart, currency, loadChart}}) => {
        panels.get(slot)?.remove();
        panels.delete(slot);
        if ((!chart && !loadChart) || !slot.isConnected) {
            return;
        }
        const panel = template.content.firstElementChild.cloneNode(true);
        slot.after(panel);
        if (loadChart) {
            panels.set(slot, setupListing(panel, loadChart, currency));
        } else {
            panels.set(slot, panel);
            panel.addEventListener('toggle', function onOpen()
            {
                if (panel.isConnected && panel.open) {
                    panel.removeEventListener('toggle', onOpen);
                    if (initialize(panel, chart, currency)) {
                        panel.querySelector('.kramkit-price-chart__body').hidden = false;
                    } else {
                        panel.remove();
                    }
                }
            });
        }
    });

    function setupListing(panel, loadChart, currency)
    {
        panel.classList.add('kramkit-price-chart--listing');
        const status = panel.querySelector('[data-chart-status]');
        const body = panel.querySelector('.kramkit-price-chart__body');
        let pending = null;
        const listing = {
            close() {
                const previous = pending;
                pending = null;
                previous?.abort();
                panel.open = false;
                if (openListing === listing) {
                    openListing = null;
                }
            },
            remove() {
                listing.close();
                panel.remove();
            }
        };
        panel.addEventListener('toggle', async () => {
            if (!panel.open || !panel.isConnected) {
                listing.close();
                return;
            }
            if (openListing !== listing) {
                openListing?.close();
                openListing = listing;
            }
            if (!body.hidden || pending) {
                return;
            }
            const controller = new AbortController();
            pending = controller;
            status.hidden = false;
            status.textContent = status.dataset.loading;
            const chart = await loadChart(controller);
            if (pending !== controller || !panel.open || !panel.isConnected) {
                return;
            }
            pending = null;
            if (chart && initialize(panel, chart, currency)) {
                body.hidden = false;
                status.hidden = true;
            } else {
                status.textContent = status.dataset.unavailable;
            }
        });
        return listing;
    }

    function initialize(panel, chart, currency)
    {
        const {timezone: timeZone} = chart;
        try {
            const money = new Intl.NumberFormat(locale, {
                style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 4
            });
            const dateFields = {timeZone, year: 'numeric', month: 'short', day: 'numeric'};
            const moments = new Intl.DateTimeFormat(locale, {
                ...dateFields, hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short'
            });
            drawPlot(panel, chart, money, new Intl.DateTimeFormat(locale, dateFields), moments);
            return true;
        } catch {
            // An unsupported chart locale or currency must leave the verified offer usable.
            return false;
        }
    }
})();
