import { ActivityIndicator, Pressable, type PressableProps, Text } from 'react-native';

import { cn } from './format';
import { useUiThemeColors } from './theme';

const looks = {
  /** Main action: violet with white text. */
  primary: { box: 'bg-primary active:bg-primary-700', text: 'text-ink-inverse' },
  /** Stand-out action (e.g. "Pay"): lime with dark text. */
  accent: { box: 'bg-accent active:bg-accent-500', text: 'text-primary-900' },
  outline: { box: 'border border-primary bg-surface active:bg-primary-50', text: 'text-primary' },
  ghost: { box: 'bg-transparent active:bg-primary-50', text: 'text-primary' },
} as const;

const sizes = {
  sm: { box: 'h-9 px-3 rounded', text: 'text-sm' },
  md: { box: 'h-12 px-5 rounded-lg', text: 'text-base' },
  lg: { box: 'h-14 px-6 rounded-lg', text: 'text-lg' },
} as const;

export interface ButtonProps extends Omit<PressableProps, 'children'> {
  title: string;
  look?: keyof typeof looks;
  size?: keyof typeof sizes;
  loading?: boolean;
  fullWidth?: boolean;
  className?: string;
}

export function Button({ title, look = 'primary', size = 'md', loading, fullWidth, disabled, className, ...rest }: ButtonProps) {
  const themeColors = useUiThemeColors();
  const l = looks[look];
  const s = sizes[size];
  const off = disabled || loading;
  const spinnerColor =
    look === 'primary'
      ? '#FFFFFF'
      : look === 'accent'
        ? themeColors.primary[900]
        : themeColors.primary.DEFAULT;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: !!off, busy: !!loading }}
      disabled={off}
      className={cn('flex-row items-center justify-center', l.box, s.box, fullWidth && 'w-full', off && 'opacity-50', className)}
      {...rest}
    >
      {loading ? <ActivityIndicator color={spinnerColor} /> : <Text className={cn('font-bold', l.text, s.text)}>{title}</Text>}
    </Pressable>
  );
}
