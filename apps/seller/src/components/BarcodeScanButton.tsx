import Ionicons from '@expo/vector-icons/Ionicons';
import { CameraView, useCameraPermissions } from 'expo-camera';
import { useRef, useState } from 'react';
import { Modal, Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

const BARCODE_TYPES = ['ean13', 'ean8', 'upc_a', 'upc_e', 'code128', 'itf14'] as const;

/**
 * A camera icon beside a barcode field: opens the camera, reads the barcode and hands back its digits, so nobody has
 * to type them. Place it next to the TextInput.
 */
export function BarcodeScanButton({ onScanned, size = 44 }: { onScanned: (code: string) => void; size?: number }) {
  const insets = useSafeAreaInsets();
  const [open, setOpen] = useState(false);
  const [permission, requestPermission] = useCameraPermissions();
  // The camera reports the same code many times a second; take the first one only
  const done = useRef(false);

  const start = () => {
    done.current = false;
    setOpen(true);
  };

  return (
    <>
      <Pressable
        onPress={start}
        accessibilityLabel="Scan barcode with camera"
        className="items-center justify-center rounded-lg border border-primary bg-primary-50"
        style={{ width: size, height: size }}
      >
        <Ionicons name="barcode-outline" size={22} color={colors.primary.DEFAULT} />
      </Pressable>

      <Modal visible={open} animationType="slide" onRequestClose={() => setOpen(false)}>
        <View className="flex-1 bg-black">
          <View className="flex-row items-center justify-between px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
            <Text variant="heading" tone="inverse">
              Scan barcode
            </Text>
            <Pressable onPress={() => setOpen(false)} accessibilityLabel="Close camera" className="p-1">
              <Ionicons name="close" size={26} color="#FFFFFF" />
            </Pressable>
          </View>

          {!permission ? null : !permission.granted ? (
            <View className="flex-1 items-center justify-center gap-4 p-6">
              <Text tone="inverse" className="text-center">
                Allow the camera to read barcodes.
              </Text>
              <Button title="Allow Camera" onPress={() => void requestPermission()} />
            </View>
          ) : (
            <View className="flex-1">
              <CameraView
                style={{ flex: 1 }}
                facing="back"
                barcodeScannerSettings={{ barcodeTypes: [...BARCODE_TYPES] }}
                onBarcodeScanned={({ data }) => {
                  const code = (data ?? '').replace(/\s+/g, '');
                  if (done.current || !code) return;
                  done.current = true;
                  onScanned(code);
                  setOpen(false);
                }}
              />
              <View className="absolute inset-x-0 bottom-0 items-center p-4" style={{ paddingBottom: insets.bottom + 20 }}>
                <Text tone="inverse" className="text-center opacity-90">
                  Point the camera at the barcode on the pack.
                </Text>
              </View>
            </View>
          )}
        </View>
      </Modal>
    </>
  );
}
