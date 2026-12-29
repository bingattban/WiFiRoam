/**
 * Wi-Fi Roam | تجوال واي فاي — Canonical Visual Identity & Theme Tokens (Phase 20.1 / A02).
 * Single source of truth for brand naming, semantic colors, typography, spacing, and radii.
 */

export const BRAND_IDENTITY = {
  slug: 'wifi-roam',
  nameEn: 'Wi-Fi Roam',
  nameAr: 'تجوال واي فاي',
  digitSystem: 'western-0-9',
} as const;

export const COLOR_TOKENS = {
  brandPrimary: '#0f766e',
  brandPrimaryHover: '#115e59',
  brandPrimarySoft: '#f0fdfa',
  brandInk: '#0f172a',
  canvas: '#f8fafc',
  surface: '#ffffff',
  surfaceMuted: '#f1f5f9',
  border: '#e2e8f0',
  borderStrong: '#cbd5e1',
  textPrimary: '#0f172a',
  textSecondary: '#475569',
  textMuted: '#64748b',
  status: {
    success: { fg: '#065f46', bg: '#ecfdf5', border: '#a7f3d0' },
    warning: { fg: '#92400e', bg: '#fffbeb', border: '#fde68a' },
    danger: { fg: '#9f1239', bg: '#fff1f2', border: '#fecdd3' },
    info: { fg: '#075985', bg: '#f0f9ff', border: '#bae6fd' },
    neutral: { fg: '#334155', bg: '#f1f5f9', border: '#e2e8f0' },
  },
} as const;

export const TYPOGRAPHY_TOKENS = {
  fontSans: "'Cairo', 'Tajawal', system-ui, -apple-system, sans-serif",
  fontHeading: "'Tajawal', 'Cairo', system-ui, -apple-system, sans-serif",
  fontMono: "'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace",
  numericVariant: 'tabular-nums',
} as const;

export const SPACING_TOKENS = {
  pageMaxWidth: '72rem',
  sectionGap: '1.5rem',
  adminSidebarWidth: '15rem',
  headerHeight: '4rem',
  controlMinHeight: '2.75rem',
  cardPadding: '1rem',
  controlRadius: '0.5rem',
  cardRadius: '0.75rem',
} as const;

export type SemanticTone = keyof typeof COLOR_TOKENS.status;
