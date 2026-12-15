/**
 * Kyle, 2026-12-15: Qty Requested is typed as text ("500 Boxes of 10"). The first number in it
 * is the quantity (App\Support\QuantityText::number, the server's rule): commas removed.
 * Empty when there is none (the server asks for one).
 */
export function quantityNumber(value: string): string {
    const match = /\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?/.exec(value);

    return match ? match[0].replace(/,/g, '') : '';
}
