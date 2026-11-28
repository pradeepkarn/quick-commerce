import { Text as RNText, type TextProps as RNTextProps } from 'react-native';

import { cn } from './format';

/** Size and weight only. Colour comes from `tone`, so the two never clash. */
const variants = {
  display: 'text-3xl font-extrabold',
  title: 'text-xl font-bold',
  heading: 'text-lg font-bold',
  body: 'text-base',
  label: 'text-sm font-semibold',
  caption: 'text-xs',
  tiny: 'text-2xs font-semibold',
} as const;

const tones = {
  default: 'text-ink',
  muted: 'text-ink-muted',
  faint: 'text-ink-faint',
  inverse: 'text-ink-inverse',
  primary: 'text-primary',
  accent: 'text-accent',
  success: 'text-success',
  warning: 'text-warning',
  danger: 'text-danger',
} as const;

export type TextVariant = keyof typeof variants;
export type TextTone = keyof typeof tones;

export interface TextProps extends RNTextProps {
  variant?: TextVariant;
  /** Defaults to `muted` for captions and tiny text, `default` otherwise. */
  tone?: TextTone;
  /** Layout and spacing classes. Use `tone` for colour. */
  className?: string;
}

export function Text({ variant = 'body', tone, className, ...rest }: TextProps) {
  const t = tone ?? (variant === 'caption' || variant === 'tiny' ? 'muted' : 'default');
  return <RNText className={cn(variants[variant], tones[t], className)} {...rest} />;
}
