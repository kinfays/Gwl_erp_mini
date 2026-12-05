// Chart.js for the pages that draw charts. Components load it through Livewire's @assets, so it
// is bundled and version-locked by package-lock.json instead of fetched from a CDN on every page.
import Chart from 'chart.js/auto';

window.Chart = Chart;

// Colours come from the design tokens in app.css, read at draw time, so every chart follows the
// light/dark theme. Series use the validated slot order --color-series-1…8; status colours use the
// status tokens. A few report services still send legacy hex colours; they map onto tokens here.
const LEGACY_COLOURS = {
    '#a32d2d': 'danger',
    '#b7791f': 'warning',
    '#21633c': 'success',
    '#185fa5': 'series-1',
    '#0e7490': 'series-3',
    '#0f766e': 'series-3',
    '#6b46c1': 'series-7',
    '#66758b': 'muted',
    '#475569': 'muted',
};

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function token(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
}

function colour(ref, index = 0) {
    if (! ref) {
        return token(`--color-series-${(index % 8) + 1}`);
    }

    const key = LEGACY_COLOURS[String(ref).toLowerCase()] || String(ref);

    if (key.startsWith('#') || key.startsWith('rgb')) {
        return key;
    }

    return token(`--color-${key}`) || key;
}

function withAlpha(value, alpha) {
    const hex = value.replace('#', '');

    if (hex.length !== 6) {
        return value;
    }

    const [r, g, b] = [0, 2, 4].map((i) => parseInt(hex.slice(i, i + 2), 16));

    return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

function plain(value) {
    return JSON.parse(JSON.stringify(value ?? null));
}

function readPath(source, path) {
    if (! path) {
        return source;
    }

    return String(path).split('.').reduce((node, key) => (node == null ? undefined : node[key]), source);
}

function formatter(unit) {
    const number = (value) => Number(value ?? 0).toLocaleString(undefined, { maximumFractionDigits: 1 });

    if (unit === '%') {
        return (value) => `${number(value)}%`;
    }

    if (unit === 'GHS') {
        return (value) => `GHS ${number(value)}`;
    }

    return unit ? (value) => `${number(value)} ${unit}` : number;
}

// A reference line across the value axis (e.g. 100% on an efficiency chart): `reference: {value, label}`.
const referenceLine = {
    id: 'gwlReference',
    afterDatasetsDraw(chart, args, options) {
        if (! options || options.value === undefined || options.value === null) {
            return;
        }

        const horizontal = chart.options.indexAxis === 'y';
        const scale = horizontal ? chart.scales.x : chart.scales.y;

        if (! scale) {
            return;
        }

        const at = scale.getPixelForValue(Number(options.value));
        const { ctx, chartArea } = chart;

        ctx.save();
        ctx.strokeStyle = token('--color-ink-2');
        ctx.lineWidth = 2;
        ctx.beginPath();

        if (horizontal) {
            ctx.moveTo(at, chartArea.top);
            ctx.lineTo(at, chartArea.bottom);
        } else {
            ctx.moveTo(chartArea.left, at);
            ctx.lineTo(chartArea.right, at);
        }

        ctx.stroke();

        if (options.label) {
            ctx.fillStyle = token('--color-ink-2');
            ctx.font = `600 11px ${token('--font-sans') || 'sans-serif'}`;
            ctx.textAlign = horizontal ? 'center' : 'right';
            ctx.fillText(options.label, horizontal ? at : chartArea.right, horizontal ? chartArea.top - 4 : at - 4);
        }

        ctx.restore();
    },
};

// The value of each bar written just after its end (above it on a vertical chart): `valueLabels`, one ready-made string per
// label, formatted on the server. Only the first series is labelled; nothing is calculated or formatted here. The colour is
// read when it is drawn, so it follows the light / dark theme. On a doughnut the string is written in the middle of its slice
// (white, skipped on a slice too thin to hold it).
const valueLabelFont = () => `600 11px ${token('--font-sans') || 'sans-serif'}`;

function textWidth(texts) {
    const context = document.createElement('canvas').getContext('2d');

    if (! context) {
        return Math.max(0, ...texts.map((text) => String(text).length * 7));
    }

    context.font = valueLabelFont();

    return Math.max(0, ...texts.map((text) => context.measureText(String(text)).width));
}

const valueLabels = {
    id: 'gwlValueLabels',
    afterDatasetsDraw(chart, args, options) {
        const texts = options?.texts;

        if (! Array.isArray(texts) || texts.length === 0) {
            return;
        }

        const meta = chart.getDatasetMeta(0);

        if (meta && ! meta.hidden && chart.config.type === 'doughnut') {
            const { ctx } = chart;

            ctx.save();
            ctx.fillStyle = '#ffffff';
            ctx.font = valueLabelFont();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';

            meta.data.forEach((arc, index) => {
                const text = texts[index];

                // A slice narrower than about 20 degrees has no room for its text (the table and tooltip still give it).
                if (! text || ! arc || (arc.endAngle - arc.startAngle) < 0.35) {
                    return;
                }

                const { x, y } = arc.tooltipPosition();
                ctx.fillText(text, x, y);
            });

            ctx.restore();

            return;
        }

        if (! meta || meta.hidden || meta.type !== 'bar') {
            return;
        }

        const horizontal = chart.options.indexAxis === 'y';
        const { ctx, chartArea } = chart;

        ctx.save();
        ctx.fillStyle = token('--color-ink-2');
        ctx.font = valueLabelFont();

        meta.data.forEach((bar, index) => {
            const text = texts[index];

            if (! text) {
                return;
            }

            if (horizontal) {
                // A bar with no value (a gap) starts at the axis: the text then sits next to the axis.
                const end = Number.isFinite(bar.x) ? bar.x : chartArea.left;
                ctx.textAlign = 'left';
                ctx.textBaseline = 'middle';
                ctx.fillText(text, Math.min(end + 6, chartArea.right + 6), bar.y);
            } else {
                const top = Number.isFinite(bar.y) ? bar.y : chartArea.bottom;
                ctx.textAlign = 'center';
                ctx.textBaseline = 'bottom';
                ctx.fillText(text, bar.x, Math.max(top - 4, chartArea.top - 4));
            }
        });

        ctx.restore();
    },
};

// Total in the middle of a doughnut.
const centerTotal = {
    id: 'gwlCenterTotal',
    afterDraw(chart, args, options) {
        if (! options?.enabled || chart.config.type !== 'doughnut') {
            return;
        }

        const meta = chart.getDatasetMeta(0);

        if (! meta?.data?.length) {
            return;
        }

        const total = (chart.data.datasets[0]?.data || []).reduce((sum, value) => sum + Number(value || 0), 0);
        const { x, y } = meta.data[0];
        const { ctx } = chart;

        ctx.save();
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = token('--color-ink');
        ctx.font = `700 22px ${token('--font-sans') || 'sans-serif'}`;
        // `center-text` replaces the summed total with a text the service wrote (e.g. "7.60M").
        ctx.fillText(options.text || total.toLocaleString(), x, y - (options.caption ? 8 : 0));

        if (options.caption) {
            ctx.fillStyle = token('--color-ink-3');
            ctx.font = `500 12px ${token('--font-sans') || 'sans-serif'}`;
            ctx.fillText(options.caption, x, y + 14);
        }

        ctx.restore();
    },
};

function buildConfig(config, labels, series) {
    const type = config.type || 'line';
    const isDoughnut = type === 'doughnut';
    const isLine = type === 'line' || type === 'area';
    const isScatter = type === 'scatter';
    const horizontal = type === 'hbar';
    const format = formatter(config.unit);
    const surface = token('--color-surface');
    const grid = token('--color-chart-grid');
    const axis = token('--color-chart-axis');
    const ink = token('--color-ink');
    const ink2 = token('--color-ink-2');
    const ink3 = token('--color-ink-3');
    const line = token('--color-line');
    const font = token('--font-sans') || 'sans-serif';

    // With a colour map, categories it doesn't name stay neutral so they can't borrow a mapped colour.
    const mapped = (category) => (config.colorMap ? (config.colorMap[category] ?? 'muted') : undefined);

    const datasets = series.map((item, index) => {
        const base = colour(item.color, index);

        if (isDoughnut) {
            const slices = (item.data || []).map((_, slice) => colour(mapped(labels[slice]) ?? item.colors?.[slice], slice));

            return {
                label: item.label,
                data: item.data || [],
                backgroundColor: slices,
                hoverBackgroundColor: slices,
                borderColor: surface,
                borderWidth: 2,
                borderRadius: 3,
                hoverOffset: 4,
            };
        }

        if (isScatter) {
            return {
                label: item.label,
                data: item.data || [],
                backgroundColor: withAlpha(base, 0.75),
                borderColor: base,
                pointRadius: 5,
                pointHoverRadius: 7,
                showLine: false,
            };
        }

        if (isLine) {
            // On a line chart a series may fill its own area (`fill: true`) or be a dashed reference line (`dashed: true`,
            // e.g. a monthly target), so one chart can mix them.
            const filled = type === 'area' || Boolean(item.fill);

            return {
                label: item.label,
                data: item.data || [],
                borderColor: base,
                borderDash: item.dashed ? [6, 4] : undefined,
                backgroundColor: filled
                    ? (context) => {
                        const { chartArea, ctx } = context.chart;

                        if (! chartArea) {
                            return withAlpha(base, 0.12);
                        }

                        const gradient = ctx.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
                        gradient.addColorStop(0, withAlpha(base, 0.22));
                        gradient.addColorStop(1, withAlpha(base, 0));

                        return gradient;
                    }
                    : base,
                fill: filled && ! item.dashed ? 'origin' : false,
                borderWidth: 2,
                tension: item.dashed ? 0 : 0.35,
                cubicInterpolationMode: 'monotone',
                pointRadius: (item.data || []).length === 1 ? 4 : 0,
                pointHoverRadius: 5,
                pointBackgroundColor: base,
                pointHoverBorderColor: surface,
                pointHoverBorderWidth: 2,
            };
        }

        // A reference line over bars (e.g. a target that is the same every month): `line: true` on the series.
        if (item.line && ! horizontal) {
            return {
                type: 'line',
                label: item.label,
                data: item.data || [],
                borderColor: base,
                backgroundColor: base,
                borderWidth: 2,
                borderDash: [6, 4],
                fill: false,
                tension: 0,
                pointRadius: 0,
                pointHoverRadius: 4,
                order: -1,
            };
        }

        const perPoint = (Array.isArray(item.colors) && item.colors.length > 0) || (config.colorMap && series.length === 1);

        return {
            label: item.label,
            data: item.data || [],
            backgroundColor: perPoint
                ? (item.data || []).map((_, point) => colour(mapped(labels[point]) ?? item.colors?.[point] ?? item.color, index))
                : base,
            borderRadius: config.stacked ? 0 : 4,
            borderSkipped: 'start',
            borderColor: surface,
            borderWidth: config.stacked ? { [horizontal ? 'right' : 'top']: 2 } : 0,
            maxBarThickness: 28,
            categoryPercentage: 0.72,
            barPercentage: 0.9,
        };
    });

    // `notes` (one text or null per label): an invisible helper series so the tooltip opens on a label whose values are gaps
    // (null), and says why there is no figure. It is left out of the legend, the scale and the table.
    const notes = Array.isArray(config.notes) ? config.notes : null;

    if (notes && notes.some(Boolean) && ! isDoughnut && ! isScatter) {
        datasets.push({
            type: 'line',
            label: '',
            gwlNotes: true,
            data: labels.map(() => 0),
            borderColor: 'transparent',
            backgroundColor: 'transparent',
            borderWidth: 0,
            pointRadius: 0,
            pointHoverRadius: 0,
            fill: false,
        });
    }

    const hasValueLabels = Array.isArray(config.valueLabels) && config.valueLabels.length > 0 && ! isLine && ! isScatter;
    // A doughnut writes its texts inside the slices: no room to reserve beside it.
    const labelRoom = hasValueLabels && ! isDoughnut ? Math.ceil(textWidth(config.valueLabels)) + 14 : 0;

    const showLegend = config.legend === false
        ? false
        : (isDoughnut || series.length > 1 || config.legend);

    const wholeNumbers = isScatter ? false : series.every((item) => (item.data || []).every((value) => Number.isInteger(Number(value))));

    const valueAxis = {
        beginAtZero: true,
        min: config.min ?? undefined,
        max: config.max ?? undefined,
        stacked: Boolean(config.stacked),
        grid: { color: grid, drawTicks: false },
        border: { display: false },
        // Axis ticks stay plain numbers (the unit is in the title and tooltip), except percentages.
        ticks: { color: ink3, padding: 8, maxTicksLimit: 6, precision: wholeNumbers ? 0 : undefined, callback: (value) => (config.unit === '%' ? format(value) : formatter(null)(value)) },
    };

    const categoryAxis = {
        stacked: Boolean(config.stacked),
        grid: { display: false },
        border: { color: axis },
        ticks: {
            color: ink3,
            padding: 6,
            autoSkip: true,
            maxRotation: 0,
            // Long names (districts, offices) are shortened on the axis; tooltips and the table keep them whole.
            callback(value) {
                const text = String(this.getLabelForValue(value) ?? '');
                const limit = horizontal ? 18 : 12;

                return text.length > limit ? `${text.slice(0, limit - 1)}…` : text;
            },
        },
    };

    // a scatter has a number line on both axes (its own titles); the labels name the points
    const scatterAxis = (title, unit) => ({
        type: 'linear',
        beginAtZero: true,
        title: { display: Boolean(title), text: title || '', color: ink3 },
        grid: { color: grid, drawTicks: false },
        border: { display: false },
        ticks: { color: ink3, padding: 8, maxTicksLimit: 8, callback: (value) => (unit === '%' ? `${value}%` : value) },
    });

    return {
        type: isDoughnut ? 'doughnut' : (isScatter ? 'scatter' : (isLine ? 'line' : 'bar')),
        data: { labels, datasets },
        plugins: [centerTotal, referenceLine, valueLabels],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion() ? false : { duration: 400 },
            indexAxis: horizontal ? 'y' : 'x',
            cutout: isDoughnut ? '68%' : undefined,
            interaction: isDoughnut || isScatter ? { mode: 'nearest', intersect: true } : { mode: 'index', intersect: false },
            // Room for the value labels after the bars (at the right, or on top of vertical bars), so none is clipped.
            layout: { padding: isDoughnut ? 4 : { top: labelRoom && ! horizontal ? 20 : 6, right: labelRoom && horizontal ? labelRoom : 8 } },
            font: { family: font, size: 12 },
            scales: isDoughnut ? {} : (isScatter ? { x: scatterAxis(config.xLabel, config.unit), y: scatterAxis(config.label, config.unit) } : (horizontal ? { x: valueAxis, y: categoryAxis } : { x: categoryAxis, y: valueAxis })),
            plugins: {
                legend: {
                    display: Boolean(showLegend),
                    position: config.legend === 'bottom' || config.legend === 'right' ? config.legend : (isDoughnut ? 'right' : 'bottom'),
                    align: isDoughnut ? 'center' : 'start',
                    labels: {
                        filter: (item, data) => ! data.datasets[item.datasetIndex]?.gwlNotes,
                        color: ink2,
                        usePointStyle: true,
                        pointStyle: 'circle',
                        boxWidth: 8,
                        boxHeight: 8,
                        padding: 14,
                        font: { family: font, size: 12 },
                    },
                },
                tooltip: {
                    backgroundColor: surface,
                    titleColor: ink,
                    bodyColor: ink2,
                    borderColor: line,
                    borderWidth: 1,
                    padding: 10,
                    cornerRadius: 12,
                    boxPadding: 4,
                    usePointStyle: true,
                    titleFont: { family: font, size: 13, weight: '700' },
                    bodyFont: { family: font, size: 13 },
                    filter: (item) => ! item.dataset.gwlNotes || Boolean(notes?.[item.dataIndex]),
                    callbacks: {
                        label(context) {
                            if (context.dataset.gwlNotes) {
                                return ` ${notes[context.dataIndex]}`;
                            }

                            const value = context.parsed?.x !== undefined && horizontal ? context.parsed.x : (context.parsed?.y ?? context.parsed);

                            if (isScatter) {
                                const name = labels[context.dataIndex] ? `${labels[context.dataIndex]}: ` : '';

                                return ` ${name}${format(context.parsed.x)} / ${format(context.parsed.y)}`;
                            }

                            if (isDoughnut) {
                                const total = context.dataset.data.reduce((sum, item) => sum + Number(item || 0), 0);
                                const share = total ? Math.round((Number(context.parsed) / total) * 100) : 0;

                                return ` ${context.label}: ${format(context.parsed)} (${share}%)`;
                            }

                            return ` ${context.dataset.label ? `${context.dataset.label}: ` : ''}${format(value)}`;
                        },
                    },
                },
                gwlCenterTotal: { enabled: Boolean(config.center), caption: config.centerCaption || '', text: config.centerText || '' },
                gwlReference: config.reference || null,
                gwlValueLabels: { texts: hasValueLabels ? config.valueLabels : null },
            },
        },
    };
}

function registerChart(Alpine) {
    // Chart instances live on the DOM node, outside Alpine's reactive proxies.
    Alpine.data('chart', (config = {}) => ({
        showTable: false,
        labels: config.labels || [],
        series: config.series || [],

        init() {
            this.draw();

            this.onTheme = () => this.draw();
            window.addEventListener('gwl:theme-changed', this.onTheme);

            if (config.event) {
                this.onData = (event) => {
                    const detail = event.detail?.[config.detailKey || 'charts'] ?? event.detail;
                    const source = readPath(detail, config.source);

                    if (source) {
                        this.setData(source);
                    }
                };
                window.addEventListener(config.event, this.onData);
            }

            if (config.watch && this.$wire) {
                this.$wire.$watch(config.watch, (value) => {
                    const source = readPath(value, config.source);

                    if (source) {
                        this.setData(source);
                    }
                });
            }
        },

        destroy() {
            this.$el._gwlChart?.destroy();
            this.$el._gwlChart = null;
            window.removeEventListener('gwl:theme-changed', this.onTheme);

            if (this.onData) {
                window.removeEventListener(config.event, this.onData);
            }
        },

        setData(source) {
            this.labels = source.labels || [];
            this.series = this.series.map((item) => ({
                ...item,
                data: item.key ? (source[item.key] || []) : item.data,
                colors: item.colorsKey ? (source[item.colorsKey] || []) : item.colors,
            }));
            this.draw();
        },

        draw() {
            if (! window.Chart || ! this.$refs.canvas) {
                return;
            }

            this.$el._gwlChart?.destroy();
            this.$el._gwlChart = new window.Chart(
                this.$refs.canvas,
                buildConfig(config, plain(this.labels) || [], plain(this.series) || []),
            );
        },

        get isEmpty() {
            return this.series.every((item) => (item.data || []).every((value) => (value !== null && typeof value === 'object' ? ! (Number(value.x) || Number(value.y)) : ! Number(value))));
        },

        get tableRows() {
            return this.labels.map((label, index) => ({
                label,
                values: this.series.map((item) => {
                    const point = (item.data || [])[index];

                    if (point === null || point === undefined) {
                        return '-';
                    }

                    return typeof point === 'object' ? `${formatter(config.unit)(point.x)} / ${formatter(config.unit)(point.y)}` : formatter(config.unit)(point);
                }),
                note: Array.isArray(config.notes) ? (config.notes[index] || '') : '',
            }));
        },
    }));
}

if (window.Alpine) {
    registerChart(window.Alpine);
} else {
    document.addEventListener('alpine:init', () => registerChart(window.Alpine));
}
