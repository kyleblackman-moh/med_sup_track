import { prefersReducedMotion } from '@/components/dashboard/motion';
import { cn } from '@/lib/utils';
import type { Chart, ChartConfiguration, Plugin } from 'chart.js';
import { useEffect, useRef, useState } from 'react';

type ChartType = 'line' | 'bar' | 'doughnut';
export type Config = ChartConfiguration<ChartType, number[], string>;

/** What a chart is built with: theme colours by name ("primary"), as the browser resolved them. */
export interface Ink {
    (name: string, alpha?: number): string;
}

/** A canvas cannot read var(), so a hidden element resolves the theme's colour to one it can. */
function readInk(host: HTMLElement): Ink {
    const probe = document.createElement('span');
    probe.hidden = true;
    host.append(probe);
    const seen = new Map<string, string>();

    return (name, alpha = 1) => {
        const key = `${name}/${alpha}`;
        if (!seen.has(key)) {
            probe.style.color = `color-mix(in srgb, var(--color-${name}, var(--${name})) ${alpha * 100}%, transparent)`;
            seen.set(key, paint(getComputedStyle(probe).color));
        }
        return seen.get(key) as string;
    };
}

/** Any CSS colour as rgba(), the form Chart.js can animate between. */
function paint(colour: string): string {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 1;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    if (!context) return colour;
    context.fillStyle = colour;
    context.fillRect(0, 0, 1, 1);
    const [r, g, b, a] = context.getImageData(0, 0, 1, 1).data;
    return `rgba(${r}, ${g}, ${b}, ${a / 255})`;
}

/** Line charts: a hairline at the hovered week, so the two lines are read at the same point. */
const crosshair: Plugin = {
    id: 'crosshair',
    beforeDatasetsDraw(chart) {
        const point = chart.tooltip?.getActiveElements()[0];
        if (!point || !('type' in chart.config) || chart.config.type !== 'line') return;
        const { ctx, chartArea } = chart;
        ctx.save();
        ctx.strokeStyle = String(chart.options.borderColor);
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(point.element.x, chartArea.top);
        ctx.lineTo(point.element.x, chartArea.bottom);
        ctx.stroke();
        ctx.restore();
    },
};

/**
 * One Chart.js chart (Kyle, 2026-12-11). Chart.js loads in the browser only,
 * after the page, behind a skeleton of the same size. `build` gives the whole
 * chart; when it changes the same chart moves to the new numbers. The canvas
 * is one image to a screen reader, so every chart also has its numbers in a
 * table (DataTableSummary) or a key.
 */
export function ChartCanvas({ label, className = 'h-72', build }: { label: string; className?: string; build: (ink: Ink) => Config }) {
    const hostRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const chartRef = useRef<Chart<ChartType, number[], string> | null>(null);
    const [state, setState] = useState<'loading' | 'ready' | 'failed'>('loading');

    useEffect(() => {
        let gone = false;

        const draw = async () => {
            const lib = await import('chart.js');
            if (gone || !hostRef.current || !canvasRef.current) return;

            const config = build(readInk(hostRef.current));
            if (chartRef.current) {
                chartRef.current.data = config.data;
                chartRef.current.options = config.options ?? {};
                chartRef.current.update();
                return;
            }

            lib.Chart.register(
                lib.LineController,
                lib.BarController,
                lib.DoughnutController,
                lib.LineElement,
                lib.PointElement,
                lib.BarElement,
                lib.ArcElement,
                lib.CategoryScale,
                lib.LinearScale,
                lib.Filler,
                lib.Tooltip,
            );
            chartRef.current = new lib.Chart<ChartType, number[], string>(canvasRef.current, {
                ...config,
                plugins: [crosshair],
            } as ChartConfiguration<ChartType, number[], string>);
            setState('ready');
        };

        draw().catch(() => !gone && setState('failed'));
        return () => {
            gone = true;
        };
    }, [build]);

    useEffect(
        () => () => {
            chartRef.current?.destroy();
            chartRef.current = null;
        },
        [],
    );

    return (
        <div ref={hostRef} role="img" aria-label={label} className={cn('relative w-full min-w-0', className)}>
            {state === 'loading' && <div className="skeleton absolute inset-0" />}
            {state === 'failed' && <p className="text-base-content/70 text-sm">The chart could not be loaded. Refresh the page to try again.</p>}
            <canvas ref={canvasRef} className={state === 'failed' ? 'hidden' : undefined} />
        </div>
    );
}

/** What every chart shares: the page's font and colours, quiet lines, whole numbers, motion only when allowed. */
export function baseOptions(ink: Ink): NonNullable<Config['options']> {
    const font = { family: getComputedStyle(document.body).fontFamily, size: 12 };

    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: prefersReducedMotion() ? false : { duration: 500 },
        color: ink('base-content'),
        borderColor: ink('base-content', 0.35),
        font,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: ink('base-100'),
                borderColor: ink('base-300'),
                borderWidth: 1,
                titleColor: ink('base-content'),
                bodyColor: ink('base-content'),
                titleFont: { ...font, weight: 'bold' },
                bodyFont: font,
                padding: 10,
                boxWidth: 10,
                boxHeight: 10,
                boxPadding: 6,
            },
        },
    };
}

/** The category axis (names, no lines) and the value axis (from 0, whole numbers, hairlines). */
export function axes(ink: Ink, valueAxis: 'x' | 'y' = 'y'): NonNullable<Config['options']>['scales'] {
    const ticks = { color: ink('base-content', 0.75), maxRotation: 0, autoSkipPadding: 16 };
    const names = { grid: { display: false }, border: { color: ink('base-300') }, ticks };
    const values = { beginAtZero: true, grid: { color: ink('base-300', 0.6) }, border: { display: false }, ticks: { ...ticks, precision: 0 } };

    return valueAxis === 'y' ? { x: names, y: values } : { x: values, y: names };
}

export interface Series {
    key: string;
    label: string;
    /** The swatch's static class and the same theme colour's name for the canvas. */
    swatch: string;
    ink: string;
    total?: string | number;
}

/** The chart's key: each line hides or shows its series (the last one shown stays). */
export function SeriesKey({ series, hidden, onToggle }: { series: Series[]; hidden: string[]; onToggle: (key: string) => void }) {
    return (
        <div role="group" aria-label="Show or hide" className="flex flex-wrap gap-1">
            {series.map((s) => {
                const shown = !hidden.includes(s.key);
                return (
                    <button
                        key={s.key}
                        type="button"
                        aria-pressed={shown}
                        disabled={shown && hidden.length === series.length - 1}
                        className="btn btn-ghost btn-xs disabled:text-base-content gap-2 font-medium capitalize disabled:bg-transparent"
                        onClick={() => onToggle(s.key)}
                    >
                        <span className={cn('size-3 rounded-xs', s.swatch, !shown && 'opacity-25')} aria-hidden="true" />
                        <span className={cn(!shown && 'line-through')}>{s.label}</span>
                        {s.total !== undefined && <span className="tabular-nums">{s.total}</span>}
                    </button>
                );
            })}
        </div>
    );
}

export function useHiddenSeries(): [string[], (key: string) => void] {
    const [hidden, setHidden] = useState<string[]>([]);
    return [hidden, (key) => setHidden((now) => (now.includes(key) ? now.filter((k) => k !== key) : [...now, key]))];
}

/** The numbers behind a chart, for screen readers (the chart itself is one image). */
export function DataTableSummary({ caption, headers, rows }: { caption: string; headers: string[]; rows: (string | number)[][] }) {
    return (
        <div className="sr-only">
            <table>
                <caption>{caption}</caption>
                <thead>
                    <tr>
                        {headers.map((h) => (
                            <th key={h} scope="col">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={String(row[0])}>
                            {row.map((cell, i) =>
                                i === 0 ? (
                                    <th key={i} scope="row">
                                        {cell}
                                    </th>
                                ) : (
                                    <td key={i}>{cell}</td>
                                ),
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
