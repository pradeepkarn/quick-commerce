import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation } from '@tanstack/react-query';
import { File } from 'expo-file-system';
import { Image } from 'expo-image';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';
import { useState } from 'react';
import { ActivityIndicator, Platform, Pressable, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerBarcodeLookupResponse, SellerPackRead } from '@sprynt/types';
import { Button, Text } from '@sprynt/ui';

import { BarcodeScanButton } from '@/seller/components/BarcodeScanButton';
import { sellerApi } from '@/seller/lib/api';

/** Photos go up at about this size: enough for small print on the back label, small enough to send fast. */
const LONG_SIDE = 1600;

interface Photo {
  uri: string;
}

/** Shrink to LONG_SIDE on the long side and save as JPEG. */
async function shrink(asset: ImagePicker.ImagePickerAsset): Promise<Photo> {
  const long = Math.max(asset.width, asset.height);
  const ctx = ImageManipulator.manipulate(asset.uri);
  if (long > LONG_SIDE) {
    ctx.resize(asset.width >= asset.height ? { width: LONG_SIDE } : { height: LONG_SIDE });
  }
  const image = await ctx.renderAsync();
  const saved = await image.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });
  return { uri: saved.uri };
}

async function toForm(photos: Photo[], barcode?: string): Promise<FormData> {
  const form = new FormData();
  if (barcode && barcode.trim()) {
    form.append('barcode', barcode.trim());
  }
  for (const [i, p] of photos.entries()) {
    const name = `pack-${i + 1}.jpg`;
    if (Platform.OS === 'web') {
      const blob = await (await fetch(p.uri)).blob();
      form.append('photos[]', blob, name);
    } else {
      // Expo's fetch (the app's global fetch) cannot send React Native's { uri, name, type } file parts: it fails
      // before the request leaves the phone. It sends any part that has bytes(), so read the photo with
      // expo-file-system and hand over its bytes with the file name and type.
      const file = new File(p.uri);
      const part = { name, type: 'image/jpeg', bytes: () => file.bytes() };
      form.append('photos[]', part as unknown as Blob);
    }
  }
  return form;
}

/**
 * Snap to add: up to `maxPhotos` photos of the pack (front, back label, the side with net quantity / FSSAI / MRP),
 * read on the server; `onRead` gets the fields to fill the form with.
 */
export function SnapToAdd({
  maxPhotos,
  remainingToday,
  barcode,
  onBarcodeScanned,
  onBarcodeMatch,
  onRead,
}: {
  maxPhotos: number;
  remainingToday: number;
  barcode?: string;
  onBarcodeScanned?: (code: string) => void;
  onBarcodeMatch?: (match: SellerBarcodeLookupResponse) => void;
  onRead: (read: SellerPackRead) => void;
}) {
  const [photos, setPhotos] = useState<Photo[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const read = useMutation({
    mutationFn: async () => (await sellerApi.request('POST /seller/products/read-photos', { body: await toForm(photos, barcode) })).data,
    onSuccess: (data) => onRead(data),
    onError: (e) => {
      if (isApiError(e) && e.code === 'barcode_exists' && e.data && onBarcodeMatch) {
        onBarcodeMatch(e.data as SellerBarcodeLookupResponse);
        return;
      }
      setError(isApiError(e) ? e.message : 'Could not read the photos. Fill the form yourself.');
    },
  });

  const add = async (from: 'camera' | 'gallery') => {
    setError(null);
    const room = maxPhotos - photos.length;
    if (busy || room < 1) return;
    setBusy(true);
    try {
      if (from === 'camera' && Platform.OS !== 'web') {
        const perm = await ImagePicker.requestCameraPermissionsAsync();
        if (!perm.granted) {
          setError('Camera access is off. You can still add product photos from your gallery.');
          return;
        }
      }
      const options: ImagePicker.ImagePickerOptions = { mediaTypes: ['images'], quality: 1 };
      const result =
        from === 'camera'
          ? await ImagePicker.launchCameraAsync(options)
          : await ImagePicker.launchImageLibraryAsync({ ...options, allowsMultipleSelection: true, selectionLimit: room });
      if (result.canceled) return;
      const shrunk = await Promise.all(result.assets.slice(0, room).map(shrink));
      setPhotos((p) => [...p, ...shrunk].slice(0, maxPhotos));
    } catch {
      setError(from === 'camera'
        ? 'Could not open the camera. You can still add product photos from your gallery.'
        : 'Could not open that photo. Try another.');
    } finally {
      setBusy(false);
    }
  };

  const reading = read.isPending;
  const noneLeft = remainingToday < 1;

  return (
    <View className="gap-3 rounded-xl border border-primary bg-primary-50 p-3">
      <View className="flex-row items-center gap-2">
        <Ionicons name="sparkles" size={18} color={colors.primary.DEFAULT} />
        <Text variant="label">Snap to add</Text>
      </View>
      <Text variant="caption" tone="muted">
        Scan the barcode first so you don&apos;t spend a read on a product already in the catalogue. Then take photos of the
        front, back label, and net quantity / MRP / FSSAI.
      </Text>

      {onBarcodeScanned ? (
        <View className="flex-row items-center justify-between rounded-lg border border-surface-line bg-surface px-3 py-2">
          <View className="flex-1 pr-2">
            <Text variant="caption" tone="muted">
              {barcode?.trim() ? `Barcode: ${barcode.trim()}` : 'Scan the barcode first (optional)'}
            </Text>
          </View>
          <BarcodeScanButton onScanned={onBarcodeScanned} size={38} />
        </View>
      ) : null}

      {photos.length ? (
        <View className="flex-row flex-wrap gap-2">
          {photos.map((p, i) => (
            <View key={p.uri} className="relative">
              <Image source={{ uri: p.uri }} style={{ width: 72, height: 72, borderRadius: 8 }} contentFit="cover" />
              {!reading ? (
                <Pressable
                  onPress={() => setPhotos((all) => all.filter((_, j) => j !== i))}
                  className="absolute -right-2 -top-2 rounded-full bg-surface"
                  accessibilityLabel="Remove photo"
                >
                  <Ionicons name="close-circle" size={22} color={colors.ink.muted} />
                </Pressable>
              ) : null}
            </View>
          ))}
        </View>
      ) : null}

      {noneLeft ? (
        <Text variant="caption" tone="danger">
          You have used today&apos;s photo reads. Fill the form yourself, or try again tomorrow.
        </Text>
      ) : reading ? (
        <View className="flex-row items-center gap-2 py-2">
          <ActivityIndicator color={colors.primary.DEFAULT} />
          <Text variant="caption">Reading the pack… this takes about 10 seconds.</Text>
        </View>
      ) : (
        <>
          {photos.length < maxPhotos ? (
            <View className="flex-row gap-2">
              <View className="flex-1">
                <Button title={busy ? 'Adding…' : 'Take photo'} look="outline" disabled={busy} onPress={() => void add('camera')} />
              </View>
              <View className="flex-1">
                <Button title="From gallery" look="outline" disabled={busy} onPress={() => void add('gallery')} />
              </View>
            </View>
          ) : null}
          {photos.length ? (
            <Button
              title={`Read ${photos.length === 1 ? 'the photo' : `${photos.length} photos`}`}
              onPress={() => {
                setError(null);
                read.mutate();
              }}
            />
          ) : null}
        </>
      )}

      {error ? (
        <Text variant="caption" tone="danger">
          {error}
        </Text>
      ) : null}
    </View>
  );
}
