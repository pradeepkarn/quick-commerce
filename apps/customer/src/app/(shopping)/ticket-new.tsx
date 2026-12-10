import { useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Pressable, ScrollView, TextInput, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import { Button, cn, Text } from '@sprynt/ui';

import { ScreenHeader } from '@/components/ScreenHeader';
import { useHelpTopics, useOrder } from '@/lib/account';
import { api } from '@/lib/api';
import { toast } from '@/lib/toast';

/** Start a support conversation. For missing or damaged items the customer ticks which ones. Photos come later. */
export default function TicketNew() {
  const { topicId, orderId } = useLocalSearchParams<{ topicId: string; orderId?: string }>();
  const qc = useQueryClient();
  const topic = useHelpTopics(orderId).data?.find((t) => t.id === topicId);
  const order = useOrder(orderId ?? '').data;
  const [picked, setPicked] = useState<string[]>([]);
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const send = async () => {
    setBusy(true);
    try {
      const t = (await api.request('POST /tickets', { body: { topicId, orderId: orderId || undefined, variantIds: picked.length ? picked : undefined, message } })).data;
      void qc.invalidateQueries({ queryKey: ['tickets'] });
      router.replace({ pathname: '/ticket/[id]', params: { id: t.id } });
    } catch (e) {
      toast(isApiError(e) ? e.message : 'Couldn’t send. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title={topic?.title ?? 'Message us'} subtitle={order ? `Order ${order.number}` : null} />
      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 12, gap: 12 }}>
        {topic?.needsItems && order && (
          <View className="gap-1 rounded-lg bg-surface p-3">
            <Text variant="label" className="mb-1">
              Which items?
            </Text>
            {order.items.map((i) => {
              const on = picked.includes(i.variant.id);
              return (
                <Pressable
                  key={i.variant.id}
                  accessibilityRole="checkbox"
                  accessibilityState={{ checked: on }}
                  onPress={() => setPicked((p) => (on ? p.filter((x) => x !== i.variant.id) : [...p, i.variant.id]))}
                  className="flex-row items-center gap-2 py-2"
                >
                  <View className={cn('h-5 w-5 items-center justify-center rounded border-2', on ? 'border-primary bg-primary' : 'border-surface-line')}>
                    {on && <Text className="text-xs font-bold text-ink-inverse">✓</Text>}
                  </View>
                  <Text variant="label" className="flex-1">
                    {i.product.name} · {i.variant.label}
                  </Text>
                </Pressable>
              );
            })}
          </View>
        )}
        {topic?.needsPhotos && (
          <Text variant="caption" tone="primary" className="px-1">
            Photo upload comes with the real backend. For now, describe what you see.
          </Text>
        )}
        <TextInput
          autoFocus
          multiline
          value={message}
          onChangeText={setMessage}
          placeholder="Tell us what happened"
          placeholderTextColor={colors.ink.faint}
          accessibilityLabel="Your message"
          maxLength={1000}
          textAlignVertical="top"
          className="min-h-[140px] rounded-lg border border-surface-line bg-surface p-3 text-base text-ink"
        />
        <Button title="Send" size="lg" fullWidth loading={busy} disabled={!message.trim()} onPress={send} />
      </ScrollView>
    </View>
  );
}
