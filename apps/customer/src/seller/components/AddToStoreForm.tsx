import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { TextInput, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { Paise, SellerListingItem } from '@sprynt/types';
import { Button, Text } from '@sprynt/ui';

import { sellerApi } from '@/seller/lib/api';

const rupees = (v: string) => Math.round(Number.parseFloat(v) * 100);
const toRupees = (p: Paise) => String(p / 100);

/**
 * List a catalogue product in this store: the store's own MRP, selling price and stock (in rupees on screen, paise
 * in the API). Used by the barcode scan and the catalogue search.
 */
export function AddToStoreForm({ variantId, mrpHint, onAdded }: { variantId: string; mrpHint?: Paise | null; onAdded: (listing: SellerListingItem) => void }) {
  const qc = useQueryClient();
  const [mrpInput, setMrpInput] = useState(mrpHint ? toRupees(mrpHint) : '');
  const [priceInput, setPriceInput] = useState('');
  const [stockInput, setStockInput] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async () => {
    const mrp = rupees(mrpInput);
    const price = rupees(priceInput || mrpInput);
    const stock = Number.parseInt(stockInput, 10);
    if (!Number.isFinite(mrp) || mrp < 100) return setError('Enter the MRP (at least ₹1).');
    if (!Number.isFinite(price) || price < 100) return setError('Enter your selling price (at least ₹1).');
    if (price > mrp) return setError('Selling price can’t be more than the MRP.');
    if (!Number.isFinite(stock) || stock < 0) return setError('Enter how many you have in stock.');
    setBusy(true);
    setError(null);
    try {
      const listing = (await sellerApi.request('POST /seller/listings', { body: { variantId, mrp, price, stock } })).data;
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
      void qc.invalidateQueries({ queryKey: ['seller-catalogue'] });
      onAdded(listing);
    } catch (e) {
      const field = isApiError(e) ? (e.fields?.price?.[0] ?? e.fields?.variantId?.[0]) : undefined;
      setError(field ?? (isApiError(e) ? e.message : 'Could not add this product.'));
    } finally {
      setBusy(false);
    }
  };

  const field = (label: string, value: string, onChange: (t: string) => void, opts: { decimal?: boolean; placeholder?: string; a11y: string }) => (
    <View className="flex-1 gap-1">
      <Text variant="caption" tone="muted">
        {label}
      </Text>
      <TextInput
        value={value}
        onChangeText={(t) => onChange(t.replace(opts.decimal ? /[^\d.]/g : /\D/g, ''))}
        keyboardType={opts.decimal ? 'decimal-pad' : 'number-pad'}
        placeholder={opts.placeholder}
        placeholderTextColor={colors.ink.faint}
        accessibilityLabel={opts.a11y}
        className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
      />
    </View>
  );

  return (
    <View className="gap-2">
      <View className="flex-row gap-2">
        {field('MRP (₹)', mrpInput, setMrpInput, { decimal: true, a11y: 'MRP in rupees' })}
        {field('Your price (₹)', priceInput, setPriceInput, { decimal: true, placeholder: mrpInput || 'Same as MRP', a11y: 'Selling price in rupees' })}
        {field('Stock', stockInput, setStockInput, { a11y: 'Stock quantity' })}
      </View>
      {mrpHint ? (
        <Text variant="tiny" tone="muted">
          MRP filled from other stores: check it against your pack.
        </Text>
      ) : null}
      {error ? (
        <Text variant="caption" tone="danger">
          {error}
        </Text>
      ) : null}
      <Button title={busy ? 'Adding…' : 'Add to my store'} look="accent" disabled={busy || !mrpInput || !stockInput} onPress={() => void submit()} />
    </View>
  );
}
