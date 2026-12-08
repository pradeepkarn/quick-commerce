import { useEffect, useRef } from 'react';
import { cssInterop } from 'nativewind';
import { Animated, type DimensionValue, Platform, type ViewStyle } from 'react-native';

import { cn } from './format';

// NativeWind only styles the core components; without this, className on Animated.View is dropped.
cssInterop(Animated.View, { className: 'style' });

export interface SkeletonProps {
  width?: DimensionValue;
  height?: DimensionValue;
  className?: string;
  style?: ViewStyle;
}

/** Gentle pulsing placeholder block matching the preset surface/radius tokens. */
export function Skeleton({ width, height, className, style }: SkeletonProps) {
  const opacity = useRef(new Animated.Value(0.55)).current;

  useEffect(() => {
    const anim = Animated.loop(
      Animated.sequence([
        Animated.timing(opacity, {
          toValue: 1,
          duration: 750,
          useNativeDriver: Platform.OS !== 'web',
        }),
        Animated.timing(opacity, {
          toValue: 0.55,
          duration: 750,
          useNativeDriver: Platform.OS !== 'web',
        }),
      ]),
    );
    anim.start();
    return () => anim.stop();
  }, [opacity]);

  return (
    <Animated.View
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      className={cn('rounded bg-surface-line', className)}
      style={[{ width, height, opacity }, style]}
    />
  );
}
