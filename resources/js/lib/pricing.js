/**
 * Pixelforge cost estimation, mirroring App\Services\Pixelforge\CostCalculator::maxCost() exactly.
 * All math uses BigInt on scaled decimals (never floats), so results match the server to the nanodollar.
 *
 * @see https://pixelforge.promptedit.dev/docs#pricing-and-token-usage
 */

const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

/** "12.50" -> 12500000000n at scale 9 (accepts strings or numbers like 0.15). */
function toScaled(value, scale) {
    const [whole, fraction = ''] = String(value ?? '0').split('.');
    return BigInt(whole || '0') * 10n ** BigInt(scale) + BigInt((fraction + '0'.repeat(scale)).slice(0, scale) || '0');
}

const ceilDiv = (a, b) => (a + b - 1n) / b;

/**
 * The most tokens a generation can use: text tokens at the top of the variance, max reasoning tokens.
 *
 * @returns {{input_text_tokens: number, input_image_tokens: number, output_tokens: number, reasoning_tokens: number}}
 */
export function maxTokens(pricing, { prompt = '', size, quality, referenceImages = 0 }) {
    const rules = pricing.tokens ?? {};
    const characters = BigInt([...prompt].length); // Unicode characters, not bytes (like mb_strlen)
    const estimatedText = ceilDiv(characters, BigInt(rules.characters_per_text_token ?? 4));
    const variance = toScaled(rules.text_token_variance ?? 0, 6);

    return {
        input_text_tokens: Number(ceilDiv(estimatedText * (1_000_000n + variance), 1_000_000n)),
        input_image_tokens: (rules.per_reference_image ?? 765) * referenceImages,
        output_tokens: rules.output?.[quality]?.[size] ?? 0,
        reasoning_tokens: rules.reasoning?.[quality]?.max ?? 0,
    };
}

/**
 * Exact USD cost of a token usage at per-1M-token rates, as a 9-decimal string, e.g. "0.373875000".
 */
export function costUsd(tokens, rates) {
    // sum(tokens × rate) in units of 1e-9 USD per 1M tokens; ÷ 1M -> nanodollars (truncated, like bcdiv)
    const total = TOKEN_TYPES.reduce((sum, type) => sum + BigInt(tokens[type] ?? 0) * toScaled(rates[type] ?? '0', 9), 0n);
    const nanodollars = total / 1_000_000n;

    return `${nanodollars / 1_000_000_000n}.${String(nanodollars % 1_000_000_000n).padStart(9, '0')}`;
}

/**
 * @returns {{tokens: ReturnType<typeof maxTokens>, cost: string}}
 */
export function maxCost(pricing, options) {
    const tokens = maxTokens(pricing, options);

    return { tokens, cost: costUsd(tokens, pricing.rates ?? {}) };
}

/**
 * Pricing as the user pays it: every rate raised by the markup, exactly ("40.00" + 25% -> "50.000000000").
 * Estimates computed from it include the markup, and per-token breakdowns still add up.
 */
export function withMarkup(pricing, percent = 0) {
    if (!pricing) return pricing;
    const factor = 100n + BigInt(percent);
    const rates = Object.fromEntries(
        Object.entries(pricing.rates ?? {}).map(([type, rate]) => {
            const scaled = (toScaled(rate, 9) * factor) / 100n; // exact for rates with up to 7 decimals
            return [type, `${scaled / 1_000_000_000n}.${String(scaled % 1_000_000_000n).padStart(9, '0')}`];
        }),
    );

    return { ...pricing, rates };
}

/** Exact difference of two 9-decimal USD strings: "0.086306250" − "0.069045000" -> "0.017261250". */
export function subtractUsd(a, b) {
    const diff = toScaled(a, 9) - toScaled(b, 9);
    const sign = diff < 0n ? '-' : '';
    const abs = diff < 0n ? -diff : diff;

    return `${sign}${abs / 1_000_000_000n}.${String(abs % 1_000_000_000n).padStart(9, '0')}`;
}

/** "0.373875000" -> "$0.373875", "1.500000000" -> "$1.50" (exact, never rounded). Empty input -> "—". */
export function formatUsd(decimal) {
    if (decimal === null || decimal === undefined || decimal === '') return '—';
    const [whole, fraction = ''] = String(decimal).split('.');
    const trimmed = fraction.replace(/0+$/, '').padEnd(2, '0');

    return `$${whole}.${trimmed}`;
}
