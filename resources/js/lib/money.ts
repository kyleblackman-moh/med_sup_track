/**
 * Kyle, 2026-12-09: a typed cost has at most two decimal places. On leaving the
 * field, "10" becomes "10.00" and "10.125" rounds to "10.13" (half up, on the
 * digits, so no floating point error). A leading "$" and thousands commas are
 * dropped. Anything that is not a plain amount is left as typed, for the
 * server to explain.
 */
export function roundMoney(raw: string): string {
    const value = raw
        .trim()
        .replace(/^\$\s*/, '')
        .replace(/,/g, '');
    const match = /^(\d*)(?:\.(\d*))?$/.exec(value);
    if (value === '' || match === null || (match[1] === '' && (match[2] ?? '') === '')) {
        return raw;
    }
    const whole = match[1] === '' ? '0' : match[1];
    const decimals = (match[2] ?? '').padEnd(3, '0');
    let cents = BigInt(whole + decimals.slice(0, 2));
    if (Number(decimals[2]) >= 5) {
        cents += 1n;
    }
    const digits = cents.toString().padStart(3, '0');

    return `${BigInt(digits.slice(0, -2)).toString()}.${digits.slice(-2)}`;
}

/** "$10.00" for a stored "10.00"; an empty value, or one that is not an amount, stays as it is. */
export function withDollar(value: string): string {
    return /^\d[\d,]*(\.\d*)?$/.test(value.trim()) ? `$${value.trim()}` : value;
}
