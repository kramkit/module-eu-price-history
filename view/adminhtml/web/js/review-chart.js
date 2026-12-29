define([], function () {
    'use strict';

    var colors = {
        manual: '#205d94',
        automatic: '#167466',
        corrected: '#764492',
        mixed: '#4b5261'
    };

    /**
     * Draw stripes only where the timeline contains uncovered time.
     */
    function stripes(context, from, until, top, height)
    {
        var width = Math.max(1, until - from),
            stripe;

        context.fillStyle = '#e3e6ea';
        context.fillRect(from, top, width, height);
        context.save();
        context.beginPath();
        context.rect(from, top, width, height);
        context.clip();
        context.strokeStyle = '#87929e';
        context.beginPath();
        for (stripe = from - height; stripe < from + width; stripe += 7) {
            context.moveTo(stripe, top + height);
            context.lineTo(stripe + height, top);
        }
        context.stroke();
        context.restore();
    }

    /**
     * Draw an exact price or the observed price range for a summarized time bucket.
     */
    function mark(context, point, left, right, top, bottom, summarized)
    {
        var middle = (left + right) / 2;

        context.fillStyle = colors[point.kind];
        if (summarized && (point.gap || top !== bottom)) {
            context.fillRect(middle - 1, top, 2, Math.max(4, bottom - top));
        } else {
            context.save();
            context.strokeStyle = colors[point.kind];
            context.lineWidth = 4;
            if (point.kind === 'automatic') {
                context.setLineDash([7, 3]);
            } else if (point.kind === 'corrected') {
                context.setLineDash([3, 2]);
            }
            context.beginPath();
            context.moveTo(left, top);
            context.lineTo(Math.max(left + 1, right), top);
            context.stroke();
            context.restore();
        }
    }

    return function (config, canvas) {
        var context = canvas.getContext('2d'),
            observer;

        if (!context) {
            return;
        }

        function draw()
        {
            var width = canvas.clientWidth,
                height = canvas.clientHeight,
                scale = Math.min(window.devicePixelRatio || 1, 2),
                left = 8,
                right = width - 8,
                corrections = config.summarized && config.points.some(function (point) {
                    return point.corrected;
                }),
                top = corrections ? 50 : 35,
                bottom = height - 48,
                selected = config.limit,
                reference = config.reference,
                referenceFrom,
                referenceUntil,
                selectedFrom,
                selectedUntil,
                y;

            if (width <= left + 8 || bottom <= top) {
                return;
            }
            canvas.width = Math.round(width * scale);
            canvas.height = Math.round(height * scale);
            context.scale(scale, scale);

            function x(fraction)
            {
                return left + fraction * (right - left);
            }

            function price(fraction)
            {
                return bottom - fraction * (bottom - top);
            }

            context.font = '12px system-ui, sans-serif';
            context.fillStyle = '#414b58';
            context.fillText(config.fromLabel, left, height - 5);
            context.textAlign = 'right';
            context.fillText(config.untilLabel, right, height - 5);
            context.textAlign = 'left';

            context.strokeStyle = '#bdc5ce';
            [top, (top + bottom) / 2, bottom].forEach(function (line) {
                context.beginPath();
                context.moveTo(left, line);
                context.lineTo(right, line);
                context.stroke();
            });
            if (config.high !== null) {
                if (config.low === config.high) {
                    context.fillText(config.high, left, price(0.5) - 10);
                } else {
                    context.fillText(config.high, left, corrections ? top - 29 : top - 12);
                    context.fillText(config.low, left, bottom + 18);
                }
            }

            if (reference.from !== 0 || reference.until !== 1) {
                referenceFrom = x(reference.from);
                referenceUntil = x(reference.until);
                context.fillStyle = '#e8eef5';
                context.fillRect(referenceFrom, top, Math.max(1, referenceUntil - referenceFrom), bottom - top);
            }

            config.points.forEach(function (point) {
                var center;

                if (config.summarized && point.gap) {
                    stripes(context, x(point.from), x(point.until), top, bottom - top);
                }
                if (corrections && point.corrected) {
                    // A mixed bucket can contain an amendment even when the price extrema are unchanged.
                    center = x((point.from + point.until) / 2);
                    context.fillStyle = colors.corrected;
                    context.beginPath();
                    context.moveTo(center - 5, top - 19);
                    context.lineTo(center + 5, top - 19);
                    context.lineTo(center, top - 10);
                    context.closePath();
                    context.fill();
                }
            });
            config.points.forEach(function (point) {
                if (!config.summarized && point.gap) {
                    stripes(context, x(point.from), x(point.until), top, bottom - top);
                } else if (point.high !== null) {
                    mark(
                        context,
                        point,
                        x(point.from),
                        x(point.until),
                        price(point.high),
                        price(point.low),
                        config.summarized
                    );
                }
            });
            if (selected !== null) {
                selectedFrom = x(selected.from);
                selectedUntil = x(selected.until);
                y = price(selected.value);
                context.strokeStyle = '#a54f05';
                context.lineWidth = 2;
                if (selectedUntil - selectedFrom < 12) {
                    // A ring locates a short-lived low without making the time span appear longer.
                    context.beginPath();
                    context.arc((selectedFrom + selectedUntil) / 2, y, 6, 0, 2 * Math.PI);
                    context.stroke();
                } else {
                    context.strokeRect(selectedFrom, y - 5, selectedUntil - selectedFrom, 10);
                }
            }
        }

        canvas.hidden = false;
        draw();
        if (window.ResizeObserver) {
            observer = new window.ResizeObserver(draw);
            observer.observe(canvas);
        } else {
            window.addEventListener('resize', draw);
        }
    };
});
