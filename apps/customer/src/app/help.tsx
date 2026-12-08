import Ionicons from '@expo/vector-icons/Ionicons';
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, View } from 'react-native';

import { Badge, Button, Text } from '@sprynt/ui';

import { ScreenHeader } from '@/components/ScreenHeader';
import { useHelpTopics, useTickets } from '@/lib/account';
import { shortDateTime } from '@/lib/orders';
import { useTheme } from '@/lib/theme';

/** Help topics (order-specific ones first when opened from an order) and past conversations. */
export default function Help() {
  const { orderId } = useLocalSearchParams<{ orderId?: string }>();
  const { colors } = useTheme();
  const topics = useHelpTopics(orderId);
  const tickets = useTickets();
  const [open, setOpen] = useState<string | null>(null);

  const write = (topicId: string) => router.push({ pathname: '/ticket-new', params: { topicId, ...(orderId ? { orderId } : {}) } });

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title="Help and support" subtitle={orderId ? 'About this order' : null} />
      <ScrollView contentContainerStyle={{ padding: 12, gap: 12, paddingBottom: 40 }}>
        <View className="rounded-lg bg-surface">
          {topics.isPending && <ActivityIndicator className="py-8" color={colors.primary.DEFAULT} />}
          {(topics.data ?? []).map((t) => {
            const expanded = open === t.id;
            return (
              <View key={t.id} className="border-b border-surface-line">
                <Pressable
                  accessibilityRole="button"
                  accessibilityState={{ expanded }}
                  onPress={() => (t.answer ? setOpen(expanded ? null : t.id) : write(t.id))}
                  className="flex-row items-center gap-3 px-4 py-3.5 active:bg-surface-sunken"
                >
                  <Text variant="label" className="flex-1">
                    {t.title}
                  </Text>
                  <Ionicons name={t.answer ? (expanded ? 'chevron-up' : 'chevron-down') : 'chevron-forward'} size={18} color={colors.ink.faint} />
                </Pressable>
                {expanded && t.answer && (
                  <View className="gap-3 px-4 pb-4">
                    <Text variant="caption" tone="default">
                      {t.answer}
                    </Text>
                    <Button title="Still need help? Message us" look="outline" size="sm" onPress={() => write(t.id)} />
                  </View>
                )}
              </View>
            );
          })}
        </View>

        {(tickets.data?.length ?? 0) > 0 && (
          <View className="gap-2">
            <Text variant="label" tone="muted" className="px-1">
              Your conversations
            </Text>
            {tickets.data!.map((t) => (
              <Pressable
                key={t.id}
                accessibilityRole="button"
                onPress={() => router.push({ pathname: '/ticket/[id]', params: { id: t.id } })}
                className="gap-1 rounded-lg bg-surface p-3 active:opacity-80"
              >
                <View className="flex-row items-center justify-between">
                  <Text variant="label">{t.number}</Text>
                  <Badge label={t.status.replace('_', ' ')} tone={t.status === 'resolved' || t.status === 'closed' ? 'success' : 'primary'} />
                </View>
                <Text variant="caption" numberOfLines={1}>
                  {t.messages.at(-1)?.body}
                </Text>
                <Text variant="tiny">Updated {shortDateTime(t.updatedAt)}</Text>
              </Pressable>
            ))}
          </View>
        )}
      </ScrollView>
    </View>
  );
}
