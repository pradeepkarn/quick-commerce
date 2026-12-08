import Ionicons from '@expo/vector-icons/Ionicons';
import { ActivityIndicator, Pressable, Text, View } from 'react-native';

import { cn } from './format';
import { useUiThemeColors } from './theme';

export interface AddStepperProps {
  qty: number;
  onChange: (qty: number) => void;
  max?: number;
  disabled?: boolean;
  /** The cart call is running: a spinner shows (on "Add" the first time, in place of the number after). */
  busy?: boolean;
  /** "2 options": the Add button opens a size picker instead of adding. */
  optionsLabel?: string;
  /**
   * Always keep one caption line under the button (empty when there is nothing to say), so buttons line up
   * across cards whether or not a product has several sizes. Used by product cards.
   */
  reserveCaption?: boolean;
  size?: 'sm' | 'md';
  /** Take the full width of the parent (narrow product cards). */
  fill?: boolean;
  className?: string;
}

const SIZES = {
  sm: { h: 'h-9', w: 'w-[88px]', icon: 16, text: 'text-sm' },
  md: { h: 'h-11', w: 'w-32', icon: 18, text: 'text-base' },
} as const;

/**
 * "Add" when the item isn't in the cart; a − qty + stepper once it is.
 * Sprynt look: outlined violet "Add", turning into a solid violet stepper with lime numbers.
 * The stepper has three equal parts, so −, the number and + always sit evenly spaced and centred.
 */
export function AddStepper({ qty, onChange, max = 99, disabled, busy, optionsLabel, reserveCaption, size = 'sm', fill, className }: AddStepperProps) {
  const themeColors = useUiThemeColors();
  const s = SIZES[size];
  const w = fill ? 'w-full' : s.w;
  const caption = qty <= 0 && !disabled ? optionsLabel : undefined;

  let control: React.ReactNode;

  if (disabled) {
    control = (
      <View className={cn(s.h, 'items-center justify-center rounded border border-surface-line bg-surface-sunken')}>
        <Text className="text-2xs font-bold uppercase text-ink-faint">Sold out</Text>
      </View>
    );
  } else if (qty <= 0) {
    control = (
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={busy ? 'Adding to cart' : 'Add to cart'}
        accessibilityState={{ busy: !!busy, disabled: !!busy }}
        hitSlop={{ top: 6, bottom: 6, left: 4, right: 4 }}
        disabled={busy}
        onPress={() => onChange(1)}
        className={cn(s.h, 'flex-row items-center justify-center gap-1 rounded border border-accent-600 bg-accent active:bg-accent-500')}
      >
        {busy ? (
          <ActivityIndicator size="small" color={themeColors.primary[900]} />
        ) : (
          <>
            <Text className={cn(s.text, 'font-extrabold text-primary-900')}>Add</Text>
            <Ionicons name="add" size={s.icon - 1} color={themeColors.primary[900]} />
          </>
        )}
      </Pressable>
    );
  } else {
    const atMax = qty >= max;
    control = (
      <View className={cn(s.h, 'flex-row items-stretch overflow-hidden rounded bg-primary')}>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Remove one"
          hitSlop={{ top: 6, bottom: 6, left: 6 }}
          onPress={() => onChange(qty - 1)}
          className="flex-1 items-center justify-center active:bg-primary-700"
        >
          <Ionicons name="remove" size={s.icon} color={themeColors.accent.DEFAULT} />
        </Pressable>
        <View className="flex-1 items-center justify-center">
          {busy ? (
            <ActivityIndicator size="small" color={themeColors.accent.DEFAULT} />
          ) : (
            <Text accessibilityLabel={`${qty} in cart`} className={cn(s.text, 'text-center font-extrabold text-accent')} style={{ fontVariant: ['tabular-nums'] }}>
              {qty}
            </Text>
          )}
        </View>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Add one more"
          accessibilityState={{ disabled: atMax }}
          hitSlop={{ top: 6, bottom: 6, right: 6 }}
          disabled={atMax}
          onPress={() => onChange(qty + 1)}
          className={cn('flex-1 items-center justify-center active:bg-primary-700', atMax && 'opacity-40')}
        >
          <Ionicons name="add" size={s.icon} color={themeColors.accent.DEFAULT} />
        </Pressable>
      </View>
    );
  }

  return (
    <View className={cn(w, className)}>
      {control}
      {(reserveCaption || caption) && (
        <Text numberOfLines={1} className="mt-0.5 h-3.5 text-center text-2xs leading-[14px] text-ink-muted">
          {caption ?? ''}
        </Text>
      )}
    </View>
  );
}
