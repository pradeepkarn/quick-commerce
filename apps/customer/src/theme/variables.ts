import type { ThemeShadeScale } from '@sprynt/types';

export const THEME_SHADES = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', 'DEFAULT'] as const;

export function toCssVarMap(primary: ThemeShadeScale, accent: ThemeShadeScale): Record<string, string> {
  const entries: Record<string, string> = {};
  for (const shade of THEME_SHADES) {
    entries[`--color-primary-${shade}`] = primary[shade];
    entries[`--color-accent-${shade}`] = accent[shade];
  }
  return entries;
}
