/**
 * FORM-COMPACT-1 (1): the ONE field-width scale of the request form. Every
 * field and every entry-row cell on the vendor form takes its width from
 * here, by the kind of value it holds and how long it usually is:
 *
 *   xs    short numbers and dates: quantities, prices, unit cost, lead time, dates
 *   sm    short text and codes: DIN, strength, dosage form, unit of measure,
 *         contract reference, a choice (select)
 *   md    names: supplier, manufacturer, brand, country, location
 *   lg    long text on one line: item description, remarks, a question
 *   full  the whole row: text areas (reasons, notes), tables, notices
 *   cycle, reference, question
 *         the Request Type row only (Kyle, 2026-12-17): the two tender cycle
 *         dates, the Contract Reference and the Yes/No question beside it
 *
 * Stacked fields sit in a FieldGrid (the card's width decides the columns, by
 * container query, so the sidebar state never breaks a row): one column below
 * 36rem, 6 columns from 36rem, 12 from 56rem. FIELD_WIDTH is the span of each
 * size. In an entry row (one line of inputs) ENTRY_WIDTH is the same scale as
 * a flex minimum; md and lg grow to fill the line.
 */
export type FieldWidth = 'xs' | 'sm' | 'md' | 'lg' | 'full' | 'cycle' | 'reference' | 'question';

/** The grid the stacked fields sit in (inside a `@container`, see FieldGrid). Labels stay above inputs. */
export const FIELD_GRID = 'grid grid-cols-1 items-start gap-x-5 gap-y-4 @min-[36rem]:grid-cols-6 @min-[56rem]:grid-cols-12';

/**
 * Column spans. At the 1280px viewport with the sidebar open the card is about
 * 940px: xs and sm are 220px (four a row), md 300px, lg 460px. From a 72rem
 * card (about 1536px) xs narrows to two of twelve columns (175px or more).
 */
export const FIELD_WIDTH: Record<FieldWidth, string> = {
    xs: 'col-span-full @min-[36rem]:col-span-2 @min-[56rem]:col-span-3 @min-[72rem]:col-span-2',
    sm: 'col-span-full @min-[36rem]:col-span-2 @min-[56rem]:col-span-3',
    md: 'col-span-full @min-[36rem]:col-span-3 @min-[56rem]:col-span-4',
    lg: 'col-span-full @min-[36rem]:col-span-6 @min-[56rem]:col-span-6',
    full: 'col-span-full',
    // One row from a 64rem card (2 + 2 + 3 + 5 of 12, so the question stays on one line). Below that the two
    // dates share a row and the Contract Reference keeps the question beside it; below 36rem all are stacked.
    cycle: 'col-span-full @min-[36rem]:col-span-3 @min-[56rem]:col-span-6 @min-[64rem]:col-span-2',
    reference: 'col-span-full @min-[36rem]:col-span-2 @min-[56rem]:col-span-4 @min-[64rem]:col-span-3',
    question: 'col-span-full @min-[36rem]:col-span-4 @min-[56rem]:col-span-8 @min-[64rem]:col-span-5',
};

/**
 * An entry-row cell: the scale above plus the two cell kinds that are not
 * typed values (the quotation's group of checks, and a server figure).
 * Fixed widths are a flex basis, the rest a minimum; both apply only in the
 * one-line layout. Minimums: xs 96px, sm 144px (a date
 * input with its picker icon, a select), md 112px and lg 160px (both grow;
 * lg takes twice the share). EntryTableFitTest mirrors these numbers.
 */
export type EntryWidth = Exclude<FieldWidth, 'full' | 'cycle' | 'reference' | 'question'> | 'checks' | 'value' | 'num' | 'date';

/** Kyle, 2026-11-26: the tighter side padding of the narrow cells' inputs (num) and date pickers (date). */
export const ENTRY_INPUT_PAD: Partial<Record<EntryWidth, string>> = { num: 'px-2', date: 'px-2.5' };

export const ENTRY_WIDTH: Record<EntryWidth, string> = {
    'xs': 'flex-1 min-w-24', // 96px minimum
    'sm': 'flex-1 min-w-36', // 144px minimum
    'md': 'flex-1 min-w-28', // 112px minimum, grows
    'lg': 'flex-[2] min-w-40', // 160px minimum, twice the share of the rest
    'checks': 'flex-none basis-88', // 352px in the one-line layout only (no minimum, so the wrapped grid never overflows): Considered, Recommended and Ex Stock
    'value': 'flex-none basis-24 min-w-24', // 96px: a server figure (a dash until saved)
    // Kyle, 2026-11-25: fixed, so the text columns get the room. A short number (a quantity, a %).
    // 2026-11-26: narrower (its input pads 8px, ENTRY_INPUT_PAD), so the orders and awards fit one line.
    'num': 'flex-none basis-16 min-w-16', // 64px
    // A date picker: "26 Nov 2026" and the calendar icon (its trigger pads 10px). Kyle, 2026-12-09: a little
    // wider, so the whole date shows beside the icon.
    'date': 'flex-none basis-34 min-w-34', // 136px
};
