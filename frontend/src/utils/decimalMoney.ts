const SCALE = 4;
const FACTOR = 10_000n;

/**
 * Parse a decimal string (up to 4 fractional digits) into an exact BigInt scaled by 10^4.
 * Avoids IEEE-754 floating-point drift for YER financial previews.
 */
export function parseDecimalToScaled(value: string | number | null | undefined): bigint {
  if (value === null || value === undefined) return 0n;
  const raw =
    typeof value === 'number'
      ? Number.isFinite(value)
        ? value.toFixed(SCALE)
        : '0'
      : String(value).trim();

  const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(raw);
  if (!match) return 0n;

  const sign = match[1] === '-' ? -1n : 1n;
  const intPart = BigInt(match[2] || '0');
  const fracRaw = (match[3] ?? '').slice(0, SCALE).padEnd(SCALE, '0');
  const fracPart = BigInt(fracRaw || '0');

  return sign * (intPart * FACTOR + fracPart);
}

/**
 * Convert a scaled BigInt (10^4) back into an exact 4-decimal string.
 */
export function formatScaledToDecimal(scaled: bigint): string {
  const isNegative = scaled < 0n;
  const abs = isNegative ? -scaled : scaled;
  const intPart = abs / FACTOR;
  const fracPart = (abs % FACTOR).toString().padStart(SCALE, '0');
  return `${isNegative ? '-' : ''}${intPart.toString()}.${fracPart}`;
}

/**
 * Multiply a 4-decimal unit price string by a positive integer quantity using exact integer math.
 */
export function multiplyDecimalMoney(unitPrice: string, quantity: number): string {
  if (!Number.isInteger(quantity) || quantity <= 0) {
    return '0.0000';
  }
  const scaledUnit = parseDecimalToScaled(unitPrice);
  return formatScaledToDecimal(scaledUnit * BigInt(quantity));
}

/**
 * Subtract right from left using exact 4-decimal integer arithmetic.
 */
export function subtractDecimalMoney(left: string, right: string): string {
  return formatScaledToDecimal(parseDecimalToScaled(left) - parseDecimalToScaled(right));
}

/**
 * Compare two decimal money strings: -1 if left < right, 0 if equal, 1 if left > right.
 */
export function compareDecimalMoney(left: string, right: string): -1 | 0 | 1 {
  const a = parseDecimalToScaled(left);
  const b = parseDecimalToScaled(right);
  if (a < b) return -1;
  if (a > b) return 1;
  return 0;
}

export type QuantityValidationError =
  'EMPTY' | 'NON_INTEGER' | 'BELOW_MIN' | 'ABOVE_MAX' | 'EXCEEDS_STOCK' | null;

export interface ValidatedQuantityResult {
  valid: boolean;
  value: number | null;
  reason: QuantityValidationError;
}

/**
 * Validate a customer purchase quantity strictly as a positive integer within
 * authoritative [min, max] bounds and available inventory.
 */
export function parseValidatedQuantity(
  raw: string | number,
  min = 1,
  max = 20,
  availableInventory?: number | null,
): ValidatedQuantityResult {
  const str = typeof raw === 'number' ? String(raw) : raw.trim();
  if (str === '') {
    return { valid: false, value: null, reason: 'EMPTY' };
  }

  // Reject decimals, scientific notation, leading/trailing junk, or negative signs
  if (!/^-?\d+$/.test(str)) {
    return { valid: false, value: null, reason: 'NON_INTEGER' };
  }

  const parsed = Number.parseInt(str, 10);
  if (!Number.isSafeInteger(parsed)) {
    return { valid: false, value: null, reason: 'NON_INTEGER' };
  }

  const safeMin = Math.max(1, Math.floor(min));
  const safeMax = Math.max(safeMin, Math.floor(max));

  if (parsed < safeMin) {
    return { valid: false, value: parsed, reason: 'BELOW_MIN' };
  }
  if (parsed > safeMax) {
    return { valid: false, value: parsed, reason: 'ABOVE_MAX' };
  }
  if (
    typeof availableInventory === 'number' &&
    Number.isFinite(availableInventory) &&
    parsed > availableInventory
  ) {
    return { valid: false, value: parsed, reason: 'EXCEEDS_STOCK' };
  }

  return { valid: true, value: parsed, reason: null };
}
