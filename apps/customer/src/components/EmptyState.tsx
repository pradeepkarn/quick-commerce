import Ionicons from '@expo/vector-icons/Ionicons';
import { View } from 'react-native';

import { Button, Text } from '@sprynt/ui';

import { useTheme } from '@/lib/theme';

export interface EmptyStateProps {
  icon: keyof typeof Ionicons.glyphMap;
  badgeIcon?: keyof typeof Ionicons.glyphMap;
  title: string;
  message: string;
  actionLabel?: string;
  onAction?: () => void;
}

/** Original branded empty state with layered theme halo, accent badge, friendly copy and optional CTA. */
export function EmptyState({ icon, badgeIcon, title, message, actionLabel, onAction }: EmptyStateProps) {
  const { colors } = useTheme();

  return (
    <View className="flex-1 items-center justify-center gap-3 px-8 py-14">
      <View className="relative mb-1 h-24 w-24 items-center justify-center rounded-full bg-primary-50 border border-primary-100">
        <View className="h-16 w-16 items-center justify-center rounded-full bg-primary-100">
          <Ionicons name={icon} size={32} color={colors.primary.DEFAULT} />
        </View>
        {badgeIcon ? (
          <View className="absolute -right-0.5 -top-0.5 h-8 w-8 items-center justify-center rounded-full border-2 border-surface bg-accent">
            <Ionicons name={badgeIcon} size={14} color={colors.primary[900]} />
          </View>
        ) : null}
      </View>

      <Text variant="heading" className="text-center">
        {title}
      </Text>
      <Text tone="muted" className="max-w-[280px] text-center">
        {message}
      </Text>

      {actionLabel && onAction ? (
        <Button title={actionLabel} onPress={onAction} className="mt-2" />
      ) : null}
    </View>
  );
}
