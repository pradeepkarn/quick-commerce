import { Text, View } from 'react-native';

import { cn } from './format';

const tones = {
  primary: 'bg-primary-100 text-primary-700',
  accent: 'bg-accent text-primary-900',
  success: 'bg-success-soft text-success',
  warning: 'bg-warning-soft text-warning',
  danger: 'bg-danger-soft text-danger',
} as const;

export interface BadgeProps {
  label: string;
  tone?: keyof typeof tones;
  className?: string;
}

export function Badge({ label, tone = 'primary', className }: BadgeProps) {
  const [bg, fg] = tones[tone].split(' ');
  return (
    <View className={cn('self-start rounded-sm px-2 py-0.5', bg, className)}>
      <Text className={cn('text-2xs font-bold uppercase tracking-wide', fg)}>{label}</Text>
    </View>
  );
}

/** The square veg / non-veg mark used on food packs. */
export function VegMark({ veg }: { veg: boolean }) {
  return (
    <View
      accessibilityLabel={veg ? 'Vegetarian' : 'Non-vegetarian'}
      className={cn('h-4 w-4 items-center justify-center rounded-sm border-[1.5px]', veg ? 'border-veg' : 'border-nonveg')}
    >
      <View className={cn('h-2 w-2 rounded-full', veg ? 'bg-veg' : 'bg-nonveg')} />
    </View>
  );
}
