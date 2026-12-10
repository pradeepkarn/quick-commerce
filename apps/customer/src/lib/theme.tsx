import { useQuery } from '@tanstack/react-query';
import { StatusBar } from 'expo-status-bar';
import * as SystemUI from 'expo-system-ui';
import { vars } from 'nativewind';
import { createContext, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { Platform, View } from 'react-native';

import { colors as defaultBrandColors } from '@sprynt/brand';
import type { AppThemeConfig, ThemeHeaderStyle, ThemeShadeScale } from '@sprynt/types';
import { UiThemeProvider } from '@sprynt/ui';

import { api } from './api';
import { storage } from './storage';

const THEME_STORAGE_KEY = 'sprynt.theme';
const SHADES = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', 'DEFAULT'] as const;

export interface CustomerTheme {
  colors: {
    primary: ThemeShadeScale;
    accent: ThemeShadeScale;
    ink: typeof defaultBrandColors.ink;
    surface: typeof defaultBrandColors.surface;
    success: typeof defaultBrandColors.success;
    warning: typeof defaultBrandColors.warning;
    danger: typeof defaultBrandColors.danger;
    veg: typeof defaultBrandColors.veg;
    nonveg: typeof defaultBrandColors.nonveg;
  };
  headerStyle: ThemeHeaderStyle;
  logo: { url: string | null; darkUrl: string | null } | null;
  version: number | null;
  hydrated: boolean;
}

const DEFAULT_CUSTOMER_THEME: CustomerTheme = {
  colors: {
    ...defaultBrandColors,
    primary: defaultBrandColors.primary,
    accent: defaultBrandColors.accent,
  },
  headerStyle: 'solid',
  logo: null,
  version: null,
  hydrated: false,
};

function isValidShadeScale(scale: unknown): scale is ThemeShadeScale {
  if (!scale || typeof scale !== 'object') return false;
  const record = scale as Record<string, unknown>;
  return SHADES.every((shade) => typeof record[shade] === 'string' && /^#[0-9A-Fa-f]{6}$/.test(record[shade] as string));
}

function isValidThemeConfig(raw: unknown): raw is AppThemeConfig {
  if (!raw || typeof raw !== 'object') return false;
  const candidate = raw as Record<string, unknown>;
  if (typeof candidate.version !== 'number') return false;
  const themeColors = candidate.colors as Record<string, unknown> | undefined;
  if (!themeColors) return false;
  return isValidShadeScale(themeColors.primary) && isValidShadeScale(themeColors.accent);
}

function parseSavedTheme(raw: string | null): AppThemeConfig | null {
  if (!raw) return null;
  try {
    const parsed: unknown = JSON.parse(raw);
    return isValidThemeConfig(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

function readInitialWebTheme(): AppThemeConfig | null {
  if (Platform.OS !== 'web') return null;
  try {
    return parseSavedTheme(globalThis.localStorage?.getItem(THEME_STORAGE_KEY) ?? null);
  } catch {
    return null;
  }
}

function toCssVarMap(primary: ThemeShadeScale, accent: ThemeShadeScale): Record<string, string> {
  const entries: Record<string, string> = {};
  for (const shade of SHADES) {
    entries[`--color-primary-${shade}`] = primary[shade];
    entries[`--color-accent-${shade}`] = accent[shade];
  }
  return entries;
}

const ThemeContext = createContext<CustomerTheme>(DEFAULT_CUSTOMER_THEME);

export function ThemeProvider({ children }: { children: ReactNode }) {
  const [cached, setCached] = useState<AppThemeConfig | null>(() => readInitialWebTheme());
  const [hydrated, setHydrated] = useState<boolean>(Platform.OS === 'web');

  useEffect(() => {
    if (Platform.OS === 'web') return;
    let alive = true;
    void storage
      .get(THEME_STORAGE_KEY)
      .then((raw) => {
        if (!alive) return;
        setCached(parseSavedTheme(raw));
        setHydrated(true);
      })
      .catch(() => {
        if (alive) setHydrated(true);
      });
    return () => {
      alive = false;
    };
  }, []);

  const configQuery = useQuery({
    queryKey: ['app-config'],
    queryFn: async () => (await api.request('GET /app/config')).data,
    staleTime: 60_000,
    refetchOnWindowFocus: true,
  });

  const config = configQuery.isSuccess ? configQuery.data : undefined;
  const [lastConfig, setLastConfig] = useState<typeof config>();
  if (config && config !== lastConfig) {
    setLastConfig(config);
    const incoming = config.theme;
    if (!incoming) setCached(null);
    else if (isValidThemeConfig(incoming)) {
      const nextJson = JSON.stringify(incoming);
      setCached((prev) => {
        if (prev && prev.version === incoming.version && JSON.stringify(prev) === nextJson) {
          return prev;
        }
        return incoming;
      });
    }
  }

  useEffect(() => {
    if (!config) return;
    const incoming = config.theme;
    if (!incoming) void storage.remove(THEME_STORAGE_KEY);
    else if (isValidThemeConfig(incoming)) void storage.set(THEME_STORAGE_KEY, JSON.stringify(incoming));
  }, [config]);

  const activeTheme = useMemo<CustomerTheme>(() => {
    if (!cached) {
      return { ...DEFAULT_CUSTOMER_THEME, hydrated };
    }
    return {
      colors: {
        ...defaultBrandColors,
        primary: cached.colors.primary,
        accent: cached.colors.accent,
      },
      headerStyle: cached.headerStyle ?? 'solid',
      logo: cached.logo ?? null,
      version: cached.version,
      hydrated,
    };
  }, [cached, hydrated]);

  const cssVarsMap = useMemo(
    () => toCssVarMap(activeTheme.colors.primary, activeTheme.colors.accent),
    [activeTheme.colors.primary, activeTheme.colors.accent],
  );

  const nativeWindVars = useMemo(() => vars(cssVarsMap), [cssVarsMap]);

  useEffect(() => {
    if (Platform.OS === 'web' && typeof document !== 'undefined') {
      const root = document.documentElement;
      for (const [key, value] of Object.entries(cssVarsMap)) {
        root.style.setProperty(key, value);
      }
      return () => {
        for (const key of Object.keys(cssVarsMap)) root.style.removeProperty(key);
      };
    }
  }, [cssVarsMap]);

  useEffect(() => {
    void SystemUI.setBackgroundColorAsync(activeTheme.colors.surface.sunken).catch(() => undefined);
  }, [activeTheme.colors.surface.sunken]);

  if (!hydrated) return null;

  return (
    <ThemeContext.Provider value={activeTheme}>
      <UiThemeProvider value={{ primary: activeTheme.colors.primary, accent: activeTheme.colors.accent }}>
        <StatusBar style="dark" />
        <View style={[{ flex: 1 }, nativeWindVars]}>{children}</View>
      </UiThemeProvider>
    </ThemeContext.Provider>
  );
}

function channel(v: number): number {
  const c = v / 255;
  return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
}

function luminance(hex: string): number {
  const h = hex.replace('#', '');
  const full = h.length === 3 ? h.split('').map((c) => c + c).join('') : h;
  const n = parseInt(full.slice(0, 6), 16);
  if (Number.isNaN(n)) return 0;
  return 0.2126 * channel((n >> 16) & 255) + 0.7152 * channel((n >> 8) & 255) + 0.0722 * channel(n & 255);
}

/** WCAG contrast ratio between two hex colours (1 to 21). */
export function contrastRatio(a: string, b: string): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

export function useTheme(): CustomerTheme {
  return useContext(ThemeContext);
}
