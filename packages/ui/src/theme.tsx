import { createContext, useContext, type ReactNode } from 'react';

import { colors } from '@sprynt/brand';

export interface UiThemeColors {
  primary: typeof colors.primary;
  accent: typeof colors.accent;
}

const defaultUiColors: UiThemeColors = {
  primary: colors.primary,
  accent: colors.accent,
};

const UiThemeContext = createContext<UiThemeColors>(defaultUiColors);

export function UiThemeProvider({
  value,
  children,
}: {
  value: UiThemeColors;
  children: ReactNode;
}) {
  return <UiThemeContext.Provider value={value}>{children}</UiThemeContext.Provider>;
}

export function useUiThemeColors(): UiThemeColors {
  return useContext(UiThemeContext);
}
