/**
 * Kyle, 2026-12-10: the Cost Impact Summary of a Change of Price, live as the
 * vendor types. The same rules, figures and messages as the server
 * (app/Support/CostImpact.php); tests/Unit/CostImpactTest.php runs both on the
 * same cases. Exact integer arithmetic (BigInt), never floats. No imports, so
 * the test can run this file with Node directly.
 */

export interface CostImpactFigures {
    direction: 'increase' | 'decrease';
    quantity: string;
    purchased: string;
    remaining: string;
    existing_price: string;
    new_price: string;
    original_cost: string;
    purchased_cost: string;
    remaining_cost: string;
    revised_cost: string;
    /** Always positive: the direction says which way. */
    difference: string;
    percent: string;
}

export interface CostImpactOrder {
    /** The order's row number on the form. */
    row: number;
    quantity: string;
    /** False when the order could belong to another awarded supplier. */
    assigned: boolean;
}

export interface CostImpact {
    problems: string[];
    figures: CostImpactFigures | null;
}

/**
 * The one number in a free text ("$3.00 per unit" is "3.00", "4 vials" is "4",
 * "3,000" is "3000"). Null when there is none or more than one, for a negative,
 * a percentage or cents, and where a word changes its size ("4 dozen").
 */
export function singleNumber(value: string | null | undefined): string | null {
    const text = (value ?? '').trim();
    if (/[%¢]|\d\s*(?:k|m|mil|million|thousand|hundred|dozen|doz|cents?|percent|per\s+cent)\b/iu.test(text)) return null;
    const matches = [...text.matchAll(/\d+(?:,\d+)*(?:\.\d+)?|(?<![\p{L}\d.])\.\d+/gu)];
    if (matches.length !== 1) return null;
    const figure = matches[0][0];
    if (/[-−]\s*\$?\s*$/u.test(text.slice(0, matches[0].index))) return null;
    if (!/^(?:(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,4})?|\.\d{1,4})$/.test(figure)) return null;
    const plain = figure.replace(/,/g, '');

    return plain.startsWith('.') ? `0${plain}` : plain;
}

/** Every value is held as a whole number of ten-thousandths (at most 4 decimals are read). */
const SCALE = 4;

function units(plain: string | null): bigint | null {
    if (plain === null) return null;
    const [whole, fraction = ''] = plain.split('.');

    return BigInt(whole + fraction.padEnd(SCALE, '0'));
}

/** A whole number at a scale, written without trailing zeros ("2", "2.5"). */
function plain(value: bigint, scale: number): string {
    const digits = value.toString().padStart(scale + 1, '0');

    return `${digits.slice(0, -scale)}.${digits.slice(-scale)}`.replace(/\.?0+$/, '');
}

const divide = (a: bigint, b: bigint) => (a * 2n + b) / (b * 2n); // half-up, positive values
const cents = (quantity: bigint, price: bigint) => divide(quantity * price, 1000000n);
const money = (value: bigint) => {
    const digits = value.toString().padStart(3, '0');

    return `${digits.slice(0, -2)}.${digits.slice(-2)}`;
};
const grouped = (value: string) => {
    const [whole, fraction] = value.split('.');

    return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (fraction === undefined ? '' : `.${fraction}`);
};

export function costImpact(
    increase: boolean,
    hasAward: boolean,
    awarded: string | null | undefined,
    existing: string | null | undefined,
    proposed: string | null | undefined,
    orders: CostImpactOrder[],
): CostImpact {
    const problems: string[] = [];
    const total = units(singleNumber(awarded)) ?? 0n;
    const from = units(singleNumber(existing)) ?? 0n;
    const to = units(singleNumber(proposed)) ?? 0n;

    if (!hasAward) {
        problems.push('The Supplier Name must match an awarded supplier.');
    } else if (total === 0n) {
        problems.push('Enter the Qty Awarded for this supplier.');
    }
    if (from === 0n) problems.push('Existing Detail needs a single price, such as $2.00.');
    if (to === 0n) problems.push('Proposed Variation Detail needs a single price, such as $3.00.');
    if (problems.length === 0 && !(increase ? to > from : to < from)) {
        problems.push(
            increase
                ? 'The new price must be higher than the existing price for a Price Increase.'
                : 'The new price must be lower than the existing price for a Price Decrease.',
        );
    }

    let purchased = 0n;
    for (const order of orders) {
        const quantity = units(singleNumber(order.quantity));
        if (!order.assigned) {
            problems.push(`Order Row ${order.row}: choose the Supplier.`);
        } else if (quantity === null) {
            problems.push(`Order Row ${order.row}: Qty Ordered needs a single number, such as 3,000.`);
        } else {
            purchased += quantity;
        }
    }
    if (problems.length === 0 && purchased > total) {
        problems.push(`The Qty Ordered so far (${grouped(plain(purchased, SCALE))}) is more than the Qty Awarded (${grouped(plain(total, SCALE))}).`);
    }

    const original = cents(total, from);
    if (problems.length === 0 && original === 0n) problems.push('The original cost is less than one cent.');
    if (problems.length > 0) return { problems, figures: null };

    const remaining = total - purchased;
    const purchasedCost = cents(purchased, from);
    const remainingCost = cents(remaining, to);
    const revised = purchasedCost + remainingCost;
    const difference = revised > original ? revised - original : original - revised;

    return {
        problems,
        figures: {
            direction: increase ? 'increase' : 'decrease',
            quantity: plain(total, SCALE),
            purchased: plain(purchased, SCALE),
            remaining: plain(remaining, SCALE),
            existing_price: plain(from, SCALE),
            new_price: plain(to, SCALE),
            original_cost: money(original),
            purchased_cost: money(purchasedCost),
            remaining_cost: money(remainingCost),
            revised_cost: money(revised),
            difference: money(difference),
            percent: plain(divide(difference * 10000n, original), 2),
        },
    };
}
