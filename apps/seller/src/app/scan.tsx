import Ionicons from '@expo/vector-icons/Ionicons';
import { useQueryClient } from '@tanstack/react-query';
import { CameraView, useCameraPermissions } from 'expo-camera';
import { router } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerBarcodeLookupResponse } from '@sprynt/types';
import { Button, formatPaise, Text } from '@sprynt/ui';

import { api } from '@/lib/api';

export default function ScanBarcode() {
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const [permission, requestPermission] = useCameraPermissions();
  const [manualCode, setManualCode] = useState('');
  const [scanned, setScanned] = useState(false);
  const [loading, setLoading] = useState(false);
  const [result, setResult] = useState<SellerBarcodeLookupResponse | null>(null);
  const [stockInput, setStockInput] = useState('');
  const [error, setError] = useState<string | null>(null);
  // Adding a catalogue product to this store: the store's own MRP, price (in rupees) and stock
  const [mrpInput, setMrpInput] = useState('');
  const [priceInput, setPriceInput] = useState('');
  const [newStock, setNewStock] = useState('');

  const lookup = async (code: string) => {
    const clean = code.trim();
    if (!clean) return;
    setScanned(true);
    setLoading(true);
    setError(null);
    try {
      const res = (await api.request('GET /seller/products/barcode/{code}', { params: { code: clean } })).data;
      setResult(res);
      if (res.listing) setStockInput(String(res.listing.stock));
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Barcode lookup failed.');
    } finally {
      setLoading(false);
    }
  };

  const updateStock = async () => {
    if (!result?.listing) return;
    const next = Number.parseInt(stockInput, 10);
    if (!Number.isFinite(next) || next < 0) {
      setError('Enter a valid stock quantity.');
      return;
    }
    setLoading(true);
    try {
      const updated = (await api.request('PATCH /seller/listings/{id}', {
        params: { id: result.listing.listingId },
        body: { stock: next },
      })).data;
      setResult({ ...result, listing: updated });
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not update stock.');
    } finally {
      setLoading(false);
    }
  };

  const rupees = (v: string) => Math.round(Number.parseFloat(v) * 100);

  const addToStore = async () => {
    const product = result?.catalogProduct;
    if (!product) return;
    const mrp = rupees(mrpInput);
    const price = rupees(priceInput || mrpInput);
    const stock = Number.parseInt(newStock, 10);
    if (!Number.isFinite(mrp) || mrp < 100) return setError('Enter the MRP (at least ₹1).');
    if (!Number.isFinite(price) || price < 100) return setError('Enter your selling price (at least ₹1).');
    if (price > mrp) return setError('Selling price can’t be more than the MRP.');
    if (!Number.isFinite(stock) || stock < 0) return setError('Enter how many you have in stock.');
    setLoading(true);
    setError(null);
    try {
      const listing = (await api.request('POST /seller/listings', { body: { variantId: product.variantId, mrp, price, stock } })).data;
      setResult({ ...result, listing });
      setStockInput(String(listing.stock));
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
    } catch (e) {
      const field = isApiError(e) ? (e.fields?.price?.[0] ?? e.fields?.variantId?.[0]) : undefined;
      setError(field ?? (isApiError(e) ? e.message : 'Could not add this product.'));
    } finally {
      setLoading(false);
    }
  };

  const reset = () => {
    setResult(null);
    setScanned(false);
    setError(null);
    setMrpInput('');
    setPriceInput('');
    setNewStock('');
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="flex-row items-center gap-2 bg-surface px-4 pb-3 border-b border-surface-line" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()}>
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
        </Pressable>
        <Text variant="heading">Scan Barcode</Text>
      </View>

      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 16 }}>
        {!permission ? (
          <ActivityIndicator color={colors.primary.DEFAULT} />
        ) : !permission.granted ? (
          <View className="items-center gap-3 rounded-xl bg-surface p-5">
            <Text className="text-center">Camera permission is needed to scan product barcodes.</Text>
            <Button title="Allow Camera" onPress={requestPermission} />
          </View>
        ) : !scanned ? (
          <View className="h-72 overflow-hidden rounded-2xl bg-black">
            <CameraView
              style={{ flex: 1 }}
              facing="back"
              barcodeScannerSettings={{ barcodeTypes: ['ean13', 'ean8', 'upc_a', 'upc_e', 'code128', 'itf14'] }}
              onBarcodeScanned={({ data }) => {
                if (!scanned && data) void lookup(data);
              }}
            />
          </View>
        ) : null}

        <View className="flex-row gap-2">
          <TextInput
            value={manualCode}
            onChangeText={setManualCode}
            keyboardType="number-pad"
            placeholder="Or enter barcode manually"
            placeholderTextColor={colors.ink.faint}
            className="h-11 flex-1 rounded-lg border border-surface-line bg-surface px-3 text-sm text-ink"
          />
          <Button title="Find" onPress={() => void lookup(manualCode)} />
        </View>

        {loading ? <ActivityIndicator color={colors.primary.DEFAULT} /> : null}
        {error ? (
          <Text variant="caption" tone="danger">
            {error}
          </Text>
        ) : null}

        {result ? (
          <View className="gap-3 rounded-xl border border-surface-line bg-surface p-4">
            <Text variant="caption" tone="muted">
              Barcode: {result.barcode}
            </Text>
            {result.listing ? (
              <>
                <Text variant="heading">{result.listing.title}</Text>
                <Text tone="muted">
                  {result.listing.variantLabel} · {formatPaise(result.listing.price)}
                </Text>
                {result.listing.needsDeclaration ? (
                  <Text variant="caption" tone="warning">
                    Not on sale yet: add the product declaration (origin and licences) on the website.
                  </Text>
                ) : null}
                <View className="flex-row items-center gap-2">
                  <TextInput
                    value={stockInput}
                    onChangeText={setStockInput}
                    keyboardType="number-pad"
                    className="h-11 flex-1 rounded-lg border border-surface-line px-3 text-base text-ink"
                  />
                  <Button title="Update Stock" onPress={updateStock} />
                </View>
              </>
            ) : result.catalogProduct ? (
              <>
                <Text variant="heading">{result.catalogProduct.title}</Text>
                <Text tone="muted">{result.catalogProduct.variantLabel} · in the catalogue, not in your store yet. Set your price and stock to add it.</Text>
                <View className="flex-row gap-2">
                  <View className="flex-1 gap-1">
                    <Text variant="caption" tone="muted">
                      MRP (₹)
                    </Text>
                    <TextInput
                      value={mrpInput}
                      onChangeText={(t) => setMrpInput(t.replace(/[^\d.]/g, ''))}
                      keyboardType="decimal-pad"
                      accessibilityLabel="MRP in rupees"
                      className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
                    />
                  </View>
                  <View className="flex-1 gap-1">
                    <Text variant="caption" tone="muted">
                      Your price (₹)
                    </Text>
                    <TextInput
                      value={priceInput}
                      onChangeText={(t) => setPriceInput(t.replace(/[^\d.]/g, ''))}
                      keyboardType="decimal-pad"
                      placeholder={mrpInput || 'Same as MRP'}
                      placeholderTextColor={colors.ink.faint}
                      accessibilityLabel="Selling price in rupees"
                      className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
                    />
                  </View>
                  <View className="flex-1 gap-1">
                    <Text variant="caption" tone="muted">
                      Stock
                    </Text>
                    <TextInput
                      value={newStock}
                      onChangeText={(t) => setNewStock(t.replace(/\D/g, ''))}
                      keyboardType="number-pad"
                      accessibilityLabel="Stock quantity"
                      className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
                    />
                  </View>
                </View>
                <Button title="Add to my store" look="accent" disabled={loading || !mrpInput || !newStock} onPress={() => void addToStore()} />
              </>
            ) : (
              <View className="gap-2">
                <Text>No product matched barcode {result.barcode}.</Text>
                <Button
                  title="Create Product with This Barcode"
                  look="accent"
                  onPress={() => router.push({ pathname: '/create', params: { barcode: result.barcode } })}
                />
              </View>
            )}
            <Button title="Scan Another" look="outline" onPress={reset} />
          </View>
        ) : null}
      </ScrollView>
    </View>
  );
}
