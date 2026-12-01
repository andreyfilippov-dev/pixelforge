/** Money is stored as integers in micro-units: the amount × 1,000,000 (see App\\Support\\Money). */
export const MONEY_SCALE = 1_000_000;

/**
 * Format micro-units as currency, e.g. 10748082 -> "$10.748082", 11000000 -> "$11.00".
 * Shows at least 2 and up to 6 decimals, so fractions of a cent aren't hidden.
 */
export function formatMoney(micros, currency = 'USD') {
    const value = BigInt(micros ?? 0);
    const sign = value < 0n ? '-' : '';
    const abs = value < 0n ? -value : value;
    const decimal = `${sign}${abs / BigInt(MONEY_SCALE)}.${String(abs % BigInt(MONEY_SCALE)).padStart(6, '0')}`;

    return new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 6,
    }).format(decimal);
}

const MICROS_PER_CENT = BigInt(MONEY_SCALE / 100);

/**
 * Format a balance (micro-units) rounded DOWN to whole cents, so it never shows more than the user has:
 * 10748082 -> "$10.74", -251918 -> "-$0.26".
 */
export function formatBalance(micros, currency = 'USD') {
    const value = BigInt(micros ?? 0);
    let cents = value / MICROS_PER_CENT; // truncates towards zero
    if (value % MICROS_PER_CENT < 0n) cents -= 1n; // floor for negative balances

    const sign = cents < 0n ? '-' : '';
    const abs = cents < 0n ? -cents : cents;

    return new Intl.NumberFormat(undefined, { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(
        `${sign}${abs / 100n}.${String(abs % 100n).padStart(2, '0')}`,
    );
}
