export interface LandingThemeConfig {
  themeId: string;
  heroFrom: string;
  heroTo: string;
  accentColor: string;
}

export const DEFAULT_LANDING_THEME: LandingThemeConfig = {
  themeId: 'emerald-network-v1',
  heroFrom: '#064e3b',
  heroTo: '#0f766e',
  accentColor: '#0f766e',
};

export interface WcagContrastSummary {
  heroFromRatio: number;
  heroToRatio: number;
  accentRatio: number;
  minRatio: number;
  passesAA: boolean;
  passesLargeAA: boolean;
}

function parseHexRgb(hex: string): [number, number, number] | null {
  const clean = hex.trim().replace(/^#/, '');
  if (!/^[0-9a-fA-F]{6}$/.test(clean)) return null;
  return [
    parseInt(clean.slice(0, 2), 16),
    parseInt(clean.slice(2, 4), 16),
    parseInt(clean.slice(4, 6), 16),
  ];
}

function relativeLuminance(rgb: [number, number, number]): number {
  const [r, g, b] = rgb.map((v) => {
    const s = v / 255;
    return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/**
 * Computes WCAG 2.1 contrast ratio (1.0 .. 21.0) between two #RRGGBB colors.
 */
export function calculateContrastRatio(hexA: string, hexB: string): number {
  const a = parseHexRgb(hexA);
  const b = parseHexRgb(hexB);
  if (!a || !b) return 0;
  const l1 = relativeLuminance(a);
  const l2 = relativeLuminance(b);
  const lighter = Math.max(l1, l2);
  const darker = Math.min(l1, l2);
  return Math.round(((lighter + 0.05) / (darker + 0.05)) * 100) / 100;
}

/**
 * Evaluates contrast of white text (#ffffff) over landing hero gradient & accent surfaces.
 */
export function evaluateThemeContrast(
  heroFrom: string,
  heroTo: string,
  accentColor: string,
): WcagContrastSummary {
  const heroFromRatio = calculateContrastRatio(heroFrom, '#ffffff');
  const heroToRatio = calculateContrastRatio(heroTo, '#ffffff');
  const accentRatio = calculateContrastRatio(accentColor, '#ffffff');
  const minRatio = Math.min(heroFromRatio, heroToRatio, accentRatio);
  return {
    heroFromRatio,
    heroToRatio,
    accentRatio,
    minRatio,
    passesAA: minRatio >= 4.5,
    passesLargeAA: minRatio >= 3.0,
  };
}
