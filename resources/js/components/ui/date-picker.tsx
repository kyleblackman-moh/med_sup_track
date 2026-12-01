import { cn } from '@/lib/utils';
import { CalendarDays } from 'lucide-react';
import { type CSSProperties, useRef, useState } from 'react';
import { DayPicker, type Matcher } from 'react-day-picker';

/** 'YYYY-MM-DD' → a local Date (no time zone shift); null when empty or malformed. */
export function parseDay(value: string | null | undefined): Date | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '');
    if (!match) {
        return null;
    }
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));

    return Number.isNaN(date.getTime()) ? null : date;
}

/** A local Date → 'YYYY-MM-DD', the value every date field sends to the server. */
export function formatDayValue(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/** Today's date in Port of Spain ('YYYY-MM-DD'), the server's "today" for date limits. */
export function todayInPortOfSpain(): string {
    return new Date().toLocaleDateString('en-CA', { timeZone: 'America/Port_of_Spain' });
}

/** "2 Nov 2026": the day as the field shows it. */
function displayDay(date: Date): string {
    return date.toLocaleDateString('en-TT', { day: 'numeric', month: 'short', year: 'numeric' });
}

const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

/**
 * Typed text → 'YYYY-MM-DD' (Kyle, 2026-11-30: typing is quicker than the calendar).
 * Day first, as in Trinidad: "15/10/2026", "15-10-26", "15.10.2026", "15 Oct 2026",
 * "15 october 26", plus "2026-10-15". Two-digit years are 20xx. Returns '' for blank
 * text and null when the text is not a real day.
 */
export function parseTypedDay(text: string): string | null {
    const t = text.trim().toLowerCase();
    if (t === '') {
        return '';
    }
    let y: number, m: number, d: number;
    let match = /^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/.exec(t);
    if (match) {
        [y, m, d] = [Number(match[1]), Number(match[2]), Number(match[3])];
    } else if ((match = /^(\d{1,2})[\s/.-]+(\d{1,2})[\s/.-]+(\d{2}|\d{4})$/.exec(t))) {
        [d, m, y] = [Number(match[1]), Number(match[2]), Number(match[3])];
    } else if ((match = /^(\d{1,2})[\s/.-]*([a-z]{3,})\.?[\s/.,-]*(\d{2}|\d{4})$/.exec(t))) {
        const month = MONTHS.indexOf(match[2].slice(0, 3));
        if (month < 0) {
            return null;
        }
        [d, m, y] = [Number(match[1]), month + 1, Number(match[3])];
    } else {
        return null;
    }
    if (y < 100) {
        y += 2000;
    }
    const date = new Date(y, m - 1, d);
    if (date.getFullYear() !== y || date.getMonth() !== m - 1 || date.getDate() !== d) {
        return null;
    }

    return formatDayValue(date);
}

interface DatePickerProps {
    /** The trigger's id: the field label's htmlFor and any error jump link point at it. */
    id: string;
    /** 'YYYY-MM-DD', or '' when no date is chosen. */
    value: string;
    onChange: (value: string) => void;
    /** Earliest and latest days that can be chosen ('YYYY-MM-DD'). */
    min?: string | null;
    max?: string | null;
    invalid?: boolean;
    required?: boolean;
    /** For fields whose visible label is elsewhere (table cells). */
    ariaLabel?: string;
    describedBy?: string;
    size?: 'sm' | 'md';
    placeholder?: string;
    className?: string;
}

/**
 * Kyle, 2026-11-30: the day can be typed ("15/10/26", "15 Oct 2026") and is read
 * when the field loses focus or Enter is pressed; the calendar button still opens
 * the picker. Text that isn't a day (or is outside min/max) turns the field red.
 *
 * The one date field (Blueprint calendar: React Day Picker in a popover
 * dropdown). The trigger looks like the form's inputs and shows the chosen
 * day; it opens a month calendar with month and year menus, Today and Clear.
 * Days outside min/max cannot be chosen. Arrow keys move through the days,
 * Enter picks one, Esc closes. The value stays 'YYYY-MM-DD'.
 */
export function DatePicker({
    id,
    value,
    onChange,
    min,
    max,
    invalid,
    required,
    ariaLabel,
    describedBy,
    size = 'md',
    placeholder = 'DD/MM/YYYY',
    className,
}: DatePickerProps) {
    const popoverId = `${id}-calendar`;
    const anchor = `--${id.replace(/[^a-zA-Z0-9_-]/g, '-')}-calendar`;
    const panelRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLInputElement>(null);
    // What the person is typing; null while the field just shows the chosen day.
    const [draft, setDraft] = useState<string | null>(null);
    const [badText, setBadText] = useState(false);
    const [open, setOpen] = useState(false);
    // Bumped on every open: the calendar remounts on the chosen month and takes focus, and stays
    // mounted while the popover fades out (so it never flashes empty).
    const [opens, setOpens] = useState(0);

    const selected = parseDay(value) ?? undefined;
    const earliest = parseDay(min) ?? undefined;
    const latest = parseDay(max) ?? undefined;
    const today = new Date();
    const disabled: Matcher[] = [...(earliest ? [{ before: earliest }] : []), ...(latest ? [{ after: latest }] : [])];
    const todayAllowed = !(earliest && today < earliest) && !(latest && today > latest);

    const commit = () => {
        if (draft === null) {
            return;
        }
        const parsed = parseTypedDay(draft);
        const outOfRange = parsed && ((min && parsed < min) || (max && parsed > max));
        if (parsed === null || outOfRange) {
            setBadText(true);
            return;
        }
        setBadText(false);
        setDraft(null);
        if (parsed !== value) {
            onChange(parsed);
        }
    };

    const choose = (date: Date | undefined) => {
        setDraft(null);
        setBadText(false);
        onChange(date ? formatDayValue(date) : '');
        panelRef.current?.hidePopover();
        triggerRef.current?.focus();
    };

    return (
        <>
            <label
                style={{ anchorName: anchor } as CSSProperties}
                className={cn(
                    'input w-full min-w-0 tabular-nums',
                    size === 'sm' ? 'input-sm' : 'max-md:h-11',
                    (invalid || badText) && 'input-error',
                    className,
                )}
            >
                <input
                    ref={triggerRef}
                    id={id}
                    type="text"
                    inputMode="text"
                    autoComplete="off"
                    placeholder={placeholder}
                    value={draft ?? (selected ? displayDay(selected) : '')}
                    onChange={(e) => setDraft(e.target.value)}
                    onBlur={commit}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            commit();
                        }
                    }}
                    aria-label={ariaLabel}
                    aria-required={required ? true : undefined}
                    aria-invalid={invalid || badText ? true : undefined}
                    aria-describedby={describedBy}
                    title={badText ? 'Type a day like 15/10/2026 or 15 Oct 2026' : undefined}
                    className="min-w-0 grow"
                />
                <button
                    type="button"
                    popoverTarget={popoverId}
                    aria-haspopup="dialog"
                    aria-expanded={open}
                    aria-label="Open calendar"
                    className="btn btn-ghost btn-xs btn-square -me-1 shrink-0"
                >
                    <CalendarDays className="text-base-content/60 size-4" aria-hidden="true" />
                </button>
            </label>

            <div
                ref={panelRef}
                id={popoverId}
                popover="auto"
                role="dialog"
                aria-label="Choose a date"
                onToggle={(e) => {
                    const isOpen = e.newState === 'open';
                    setOpen(isOpen);
                    if (isOpen) {
                        setOpens((n) => n + 1);
                    }
                }}
                className="dropdown bg-base-100 border-base-300 rounded-box mt-1 border p-2 shadow-md"
                style={{ positionAnchor: anchor } as CSSProperties}
            >
                {opens > 0 && (
                    <DayPicker
                        key={opens}
                        className="react-day-picker"
                        mode="single"
                        autoFocus
                        selected={selected}
                        onSelect={choose}
                        defaultMonth={selected ?? (todayAllowed ? today : (latest ?? earliest ?? today))}
                        disabled={disabled}
                        captionLayout="dropdown"
                        startMonth={earliest ?? new Date(today.getFullYear() - 10, 0)}
                        endMonth={latest ?? new Date(today.getFullYear() + 10, 11)}
                        showOutsideDays
                    />
                )}
                <div className="border-base-300 mt-1 flex justify-end gap-2 border-t px-1 pt-2">
                    {value && (
                        <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={() => choose(undefined)}>
                            Clear
                        </button>
                    )}
                    <button type="button" className="btn btn-sm capitalize" disabled={!todayAllowed} onClick={() => choose(today)}>
                        Today
                    </button>
                </div>
            </div>
        </>
    );
}
