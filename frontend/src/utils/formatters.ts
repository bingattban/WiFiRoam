import type { Locale } from '../i18n/messages';

const DECIMAL_GB = 1_000_000_000;

/**
 * Format bytes as decimal GB (1 GB = 1,000,000,000 bytes, A19) using Western digits (0-9).
 */
export function formatDecimalGb(bytes: number): string {
  const safeBytes = Math.max(0, Math.floor(bytes));
  const gb = safeBytes / DECIMAL_GB;
  return `${gb.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} GB`;
}

/**
 * Round a decimal string half-up to a fixed number of fractional digits without IEEE-754 float drift.
 */
function roundDecimalStringHalfUp(
  intStr: string,
  fracStr: string,
  scale: number,
): { intPart: string; fracPart: string } {
  const padded = fracStr.padEnd(scale + 1, '0');
  const keepDigits = padded.slice(0, scale);
  const nextDigit = Number(padded[scale] ?? '0');

  let scaled = BigInt(`${intStr}${keepDigits}`);
  if (nextDigit >= 5) {
    scaled += 1n;
  }

  const divisor = 10n ** BigInt(scale);
  const roundedInt = (scaled / divisor).toString();
  const roundedFrac = (scaled % divisor).toString().padStart(scale, '0');
  return { intPart: roundedInt, fracPart: roundedFrac };
}

/**
 * Format exact monetary amount using Western digits (0-9) and ISO-4217 currency code.
 * Per ADR-009: internal accounting uses DECIMAL(18,4) while YER display uses exactly 2 decimal places.
 */
export function formatMoney(amount: string | number, currency = 'YER'): string {
  const code = currency.toUpperCase();
  const raw =
    typeof amount === 'number'
      ? Number.isFinite(amount)
        ? amount.toFixed(4)
        : '0'
      : amount.trim();
  const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(raw);
  if (!match) {
    return `0.00 ${code}`;
  }
  const sign = match[1];
  const rawInt = match[2].replace(/^0+(?=\d)/, '') || '0';
  const rawFrac = match[3] ?? '';

  let finalInt = rawInt;
  let finalFrac: string;
  if (code === 'YER') {
    const rounded = roundDecimalStringHalfUp(rawInt, rawFrac, 2);
    finalInt = rounded.intPart;
    finalFrac = rounded.fracPart;
  } else {
    const trimmed = rawFrac.slice(0, 4).replace(/0+$/, '');
    finalFrac = trimmed.length < 2 ? trimmed.padEnd(2, '0') : trimmed;
  }

  const groupedInt = finalInt.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const isZero = finalInt === '0' && /^0+$/.test(finalFrac);
  const prefix = sign === '-' && !isZero ? '-' : '';
  return `${prefix}${groupedInt}.${finalFrac} ${code}`;
}

/**
 * Format generic integer or decimal number using Western digits (0-9) in all locales.
 */
export function formatNumber(value: number, fractionDigits = 0): string {
  const safe = Number.isFinite(value) ? value : 0;
  return safe.toLocaleString('en-US', {
    minimumFractionDigits: fractionDigits,
    maximumFractionDigits: fractionDigits,
  });
}

/**
 * Format ratio (0..100 percentage value) using Western digits (0-9).
 */
export function formatPercent(percentage: number, fractionDigits = 1): string {
  const safe = Number.isFinite(percentage) ? percentage : 0;
  return `${formatNumber(safe, fractionDigits)}%`;
}

/**
 * Format connected duration seconds with Western digits (0-9).
 */
export function formatDuration(seconds: number, locale: Locale): string {
  const safe = Math.max(0, Math.floor(seconds));
  const hours = Math.floor(safe / 3600);
  const minutes = Math.floor((safe % 3600) / 60);
  if (locale === 'ar') {
    return `${hours} ساعة ${minutes} دقيقة`;
  }
  return `${hours}h ${minutes}m`;
}

/**
 * Format ISO timestamp or Date using locale labels while strictly enforcing Western digits (0-9).
 */
export function formatDateTime(
  value: string | Date,
  locale: Locale,
  timeZone = 'Asia/Aden',
): string {
  const date = typeof value === 'string' ? new Date(value) : value;
  if (Number.isNaN(date.getTime())) {
    return '-';
  }

  const intlLocale = locale === 'ar' ? 'ar-YE-u-nu-latn' : 'en-GB-u-nu-latn';
  return new Intl.DateTimeFormat(intlLocale, {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
    timeZone,
  }).format(date);
}

export interface StatementReportInput {
  statementId: string;
  periodLabel: string;
  currency: string;
  netPayable: string | number;
  heldAmount: string | number;
  totalBytes: number;
  generatedAt: string;
}

export interface FormattedStatementReport {
  statementId: string;
  periodLabel: string;
  dir: 'rtl' | 'ltr';
  locale: Locale;
  formattedNetPayable: string;
  formattedHeldAmount: string;
  formattedTotalGb: string;
  formattedGeneratedAt: string;
}

/**
 * Prepare an immutable print/report representation of a settlement statement.
 * Guarantees Western digits (0-9) and identical authoritative figures in both Arabic and English.
 */
export function formatStatementForPrintReport(
  input: Readonly<StatementReportInput>,
  locale: Locale,
  timeZone = 'Asia/Aden',
): FormattedStatementReport {
  return {
    statementId: input.statementId,
    periodLabel: input.periodLabel,
    dir: locale === 'ar' ? 'rtl' : 'ltr',
    locale,
    formattedNetPayable: formatMoney(input.netPayable, input.currency),
    formattedHeldAmount: formatMoney(input.heldAmount, input.currency),
    formattedTotalGb: formatDecimalGb(input.totalBytes),
    formattedGeneratedAt: formatDateTime(input.generatedAt, locale, timeZone),
  };
}
