import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Modal, Pressable, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerCatalogueReportField } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { sellerApi } from '@/seller/lib/api';
import { useSheetLift } from '@/seller/lib/keyboard';

export const REPORT_FIELDS: { key: SellerCatalogueReportField; label: string }[] = [
  { key: 'name', label: 'Name' },
  { key: 'size', label: 'Size' },
  { key: 'photo', label: 'Photo' },
  { key: 'barcode', label: 'Barcode' },
  { key: 'veg_mark', label: 'Veg mark' },
  { key: 'other', label: 'Other' },
];

/**
 * "Something wrong?" (docs/prompts/catalogue-templates.md, T5): a small link that opens a sheet to tell admin a shared
 * product's name, size, photo, barcode or veg mark is wrong. Admin fixes it once for every store; the outcome shows
 * in My reports.
 */
export function SomethingWrong({ productId, variantId, title }: { productId: string; variantId?: string | null; title: string }) {
  const insets = useSafeAreaInsets();
  const { ref: sheetRef, lift } = useSheetLift();
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const [field, setField] = useState<SellerCatalogueReportField | null>(null);
  const [message, setMessage] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent] = useState(false);

  const close = () => {
    setOpen(false);
    setField(null);
    setMessage('');
    setError(null);
    setSent(false);
  };

  const send = async () => {
    if (!field) {
      setError('Pick what is wrong.');
      return;
    }
    if (message.trim().length < 3) {
      setError('Write a line about what is wrong.');
      return;
    }
    setSending(true);
    setError(null);
    try {
      await sellerApi.request('POST /seller/catalogue/{productId}/reports', {
        params: { productId },
        body: { field, message: message.trim(), variantId: variantId ?? null },
      });
      setSent(true);
      void queryClient.invalidateQueries({ queryKey: ['seller-catalogue-reports'] });
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not send the report. Try again.');
    } finally {
      setSending(false);
    }
  };

  return (
    <>
      <Pressable accessibilityRole="button" onPress={() => setOpen(true)} hitSlop={8} className="self-start py-1">
        <Text variant="caption" tone="muted" className="underline">
          Something wrong?
        </Text>
      </Pressable>

      <Modal visible={open} transparent animationType="slide" onRequestClose={close}>
        <View className="flex-1 justify-end bg-black/40">
          <View ref={sheetRef} className="gap-4 rounded-t-2xl bg-surface p-5" style={{ paddingBottom: insets.bottom + 20 + lift }}>
            {sent ? (
              <>
                <Text variant="heading">Thanks, we&apos;ll check it</Text>
                <Text tone="muted">
                  Our team fixes the product once for every store. You&apos;ll see the outcome in My reports.
                </Text>
                <Button title="Done" size="lg" onPress={close} />
              </>
            ) : (
              <>
                <View className="gap-1">
                  <Text variant="heading">Something wrong?</Text>
                  <Text variant="caption" tone="muted" numberOfLines={2}>
                    {title}
                  </Text>
                </View>
                <View className="gap-2">
                  <Text variant="caption" tone="muted">
                    What is wrong?
                  </Text>
                  <View className="flex-row flex-wrap gap-2">
                    {REPORT_FIELDS.map((f) => {
                      const on = field === f.key;
                      return (
                        <Pressable
                          key={f.key}
                          accessibilityRole="button"
                          accessibilityState={{ selected: on }}
                          onPress={() => setField(f.key)}
                          className={cn('rounded-full border px-3 py-1.5', on ? 'border-primary bg-primary-100' : 'border-surface-line bg-surface')}
                        >
                          <Text variant="caption" tone={on ? 'primary' : 'default'}>
                            {f.label}
                          </Text>
                        </Pressable>
                      );
                    })}
                  </View>
                </View>
                <View className="gap-1">
                  <View className="flex-row items-center justify-between">
                    <Text variant="caption" tone="muted">
                      Tell us more
                    </Text>
                    <Text variant="tiny" tone="muted">
                      {message.length}/300
                    </Text>
                  </View>
                  <TextInput
                    value={message}
                    onChangeText={setMessage}
                    maxLength={300}
                    multiline
                    placeholder='e.g. "The pack says 52 g, not 50 g"'
                    placeholderTextColor={colors.ink.faint}
                    className="min-h-20 rounded-lg border border-surface-line px-3 py-2 text-sm text-ink"
                  />
                </View>
                {error ? (
                  <Text variant="caption" tone="danger">
                    {error}
                  </Text>
                ) : null}
                <Button title={sending ? 'Sending...' : 'Send'} size="lg" disabled={sending} onPress={() => void send()} />
                <Button title="Cancel" look="ghost" onPress={close} />
              </>
            )}
          </View>
        </View>
      </Modal>
    </>
  );
}
