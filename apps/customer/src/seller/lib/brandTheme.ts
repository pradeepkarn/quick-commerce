import { vars } from 'nativewind';

import { colors } from '@sprynt/brand';

import { toCssVarMap } from '@/theme/variables';

export const sellerThemeColors = { primary: colors.primary, accent: colors.accent };
export const sellerThemeVars = vars(toCssVarMap(sellerThemeColors.primary, sellerThemeColors.accent));
