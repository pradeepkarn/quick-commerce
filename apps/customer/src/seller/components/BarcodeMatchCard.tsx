import { router } from 'expo-router';
import { useState } from 'react';
import { TextInput, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerBarcodeLookupResponse, SellerListingItem } from '@sprynt/types';
import { Button, formatPaise, Text } from '@sprynt/ui';

import { AddToStoreForm } from '@/seller/components/AddToStoreForm';
import { SomethingWrong } from '@/seller/components/SomethingWrong';
import { sellerApi } from '@/seller/lib/api';

/**
 * Shows what a scanned barcode means for this store:
 * - approved: edit stock or add to store
 * - pending: "Waiting for approval" (submitter, with missing details if any) or "Being checked by our team" (other store), still listable
 * - rejected (submitter): rejection reason + fix/resubmit guidance (Part C)
 */
export function BarcodeMatchCard({
  match,
  onListingChange,
}: {
  match: SellerBarcodeLookupResponse;
  onListingChange?: (listing: SellerListingItem) => void;
}) {
  const [stockInput, setStockInput] = useState(match.listing ? String(match.listing.stock) : '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const updateStock = async () => {
    if (!match.listing) return;
    const next = Number.parseInt(stockInput, 10);
    if (!Number.isFinite(next) || next < 0) {
      setError('Enter a valid stock quantity.');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      const updated = (
        await sellerApi.request('PATCH /seller/listings/{id}', {
          params: { id: match.listing.listingId },
          body: { stock: next },
        })
      ).data;
      setStockInput(String(updated.stock));
      onListingChange?.(updated);
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not update stock.');
    } finally {
      setSaving(false);
    }
  };

  if (match.state === 'rejected' && match.mine) {
    return (
      <View className="gap-2">
        <Text variant="heading">{match.catalogProduct?.title ?? 'Rejected product'}</Text>
        <View className="rounded-lg border border-danger bg-surface-sunken p-3 gap-1">
          <Text variant="label" tone="danger">
            Rejected by QC
          </Text>
          <Text variant="caption" tone="muted">
            {match.rejectionReason ? `Reason: ${match.rejectionReason}` : 'Check the details and resubmit for approval.'}
          </Text>
          {match.catalogProduct ? (
            <Button
              title="Fix and resubmit"
              look="accent"
              onPress={() => router.push({ pathname: '/seller/product/[id]', params: { id: match.catalogProduct!.productId } })}
            />
          ) : null}
        </View>
      </View>
    );
  }

  return (
    <View className="gap-3">
      {match.state === 'pending' ? (
        <View className="rounded-lg border border-warning bg-surface-sunken p-3 gap-1">
          <Text variant="label" tone="warning">
            {match.mine ? 'Waiting for approval' : 'Being checked by our team'}
          </Text>
          <Text variant="caption" tone="muted">
            {match.mine
              ? 'You can still update your price and stock. Customers will see it once approved.'
              : 'You can add your price and stock now; your listing will go live automatically on approval.'}
          </Text>
          {match.mine && match.missingDetails.length > 0 && match.catalogProduct ? (
            <View className="gap-2 pt-1">
              <Text variant="caption" tone="warning">
                Needs details ({match.missingDetails.join(', ')})
              </Text>
              <Button
                title="Fix details"
                look="outline"
                onPress={() => router.push({ pathname: '/seller/product/[id]', params: { id: match.catalogProduct!.productId } })}
              />
            </View>
          ) : null}
        </View>
      ) : null}

      {match.listing ? (
        <>
          <Text variant="heading">{match.listing.title}</Text>
          <Text tone="muted">
            {match.listing.variantLabel} · {formatPaise(match.listing.price)}
          </Text>
          {match.listing.needsDeclaration ? (
            <Text variant="caption" tone="warning">
              Not on sale yet: add the product declaration (origin and licences) on the website.
            </Text>
          ) : null}
          <View className="flex-row items-center gap-2">
            <TextInput
              value={stockInput}
              onChangeText={setStockInput}
              keyboardType="number-pad"
              placeholderTextColor={colors.ink.faint}
              className="h-11 flex-1 rounded-lg border border-surface-line px-3 text-base text-ink"
            />
            <Button title={saving ? 'Saving...' : 'Update Stock'} disabled={saving} onPress={() => void updateStock()} />
          </View>
          {error ? (
            <Text variant="caption" tone="danger">
              {error}
            </Text>
          ) : null}
        </>
      ) : match.catalogProduct ? (
        <>
          <Text variant="heading">{match.catalogProduct.title}</Text>
          <Text tone="muted">
            {match.catalogProduct.variantLabel} ·{' '}
            {match.state === 'pending'
              ? 'waiting for approval. Add your price and stock to list it as soon as it is approved.'
              : 'in the catalogue, not in your store yet. Set your price and stock to add it.'}
          </Text>
          <AddToStoreForm
            variantId={match.catalogProduct.variantId}
            onAdded={(listing) => {
              setStockInput(String(listing.stock));
              onListingChange?.(listing);
            }}
          />
        </>
      ) : null}

      {/* Another store's product: its details are shared, so a wrong one is reported, not edited (T5) */}
      {match.catalogProduct && !match.mine ? (
        <SomethingWrong productId={match.catalogProduct.productId} variantId={match.catalogProduct.variantId} title={match.catalogProduct.title} />
      ) : null}
    </View>
  );
}
