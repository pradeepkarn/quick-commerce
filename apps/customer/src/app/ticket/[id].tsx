import Ionicons from '@expo/vector-icons/Ionicons';
import { useQueryClient } from '@tanstack/react-query';
import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, KeyboardAvoidingView, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand } from '@sprynt/brand';
import { cn, Text } from '@sprynt/ui';

import { ScreenHeader } from '@/components/ScreenHeader';
import { useTicket } from '@/lib/account';
import { api } from '@/lib/api';
import { shortDateTime } from '@/lib/orders';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

/** A support conversation, newest at the bottom, with a reply box. */
export default function TicketScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const qc = useQueryClient();
  const uid = useSession((s) => s.user?.id ?? null);
  const { data: t } = useTicket(id);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);

  const send = async () => {
    if (!text.trim()) return;
    setBusy(true);
    try {
      const next = (await api.request('POST /tickets/{id}/messages', { params: { id }, body: { body: text } })).data;
      qc.setQueryData(['ticket', uid, id], next);
      void qc.invalidateQueries({ queryKey: ['tickets'] });
      setText('');
    } catch (e) {
      toast(isApiError(e) ? e.message : 'Couldn’t send.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} className="flex-1 bg-surface-sunken">
      <ScreenHeader title={t ? `${t.number} · ${t.topicTitle}` : 'Conversation'} subtitle={t?.status.replace('_', ' ')} />
      {!t ? (
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 12, gap: 8 }}>
          {t.messages.map((m) => {
            const mine = m.from === 'customer';
            return (
              <View key={m.id} className={cn('max-w-[85%] gap-1 rounded-lg px-3 py-2', mine ? 'self-end bg-primary' : 'self-start bg-surface')}>
                <Text variant="body" tone={mine ? 'inverse' : 'default'}>
                  {m.body}
                </Text>
                <Text variant="tiny" tone={mine ? 'accent' : 'muted'}>
                  {mine ? 'You' : `${brand.name} support`} · {shortDateTime(m.at)}
                </Text>
              </View>
            );
          })}
        </ScrollView>
      )}
      <View className="flex-row items-end gap-2 border-t border-surface-line bg-surface px-3 pt-2" style={{ paddingBottom: insets.bottom + 8 }}>
        <TextInput
          multiline
          value={text}
          onChangeText={setText}
          placeholder="Write a reply"
          placeholderTextColor={colors.ink.faint}
          accessibilityLabel="Reply"
          className="max-h-28 min-h-[44px] flex-1 rounded-lg border border-surface-line px-3 py-2.5 text-base text-ink"
        />
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Send"
          disabled={busy || !text.trim()}
          onPress={send}
          className={cn('h-11 w-11 items-center justify-center rounded-full bg-primary', (busy || !text.trim()) && 'opacity-40')}
        >
          {busy ? <ActivityIndicator color="#fff" /> : <Ionicons name="send" size={18} color={colors.accent.DEFAULT} />}
        </Pressable>
      </View>
    </KeyboardAvoidingView>
  );
}
