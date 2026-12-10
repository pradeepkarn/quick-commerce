import Ionicons from '@expo/vector-icons/Ionicons';
import { useIsFocused } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useState } from 'react';
import { Modal, Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Text } from '@sprynt/ui';

import { sellerThemeVars } from '../lib/brandTheme';
import { BarcodeCamera } from './BarcodeCamera';

/**
 * A camera icon beside a barcode field: opens the camera, reads the barcode and hands back its digits, so nobody has
 * to type them. Place it next to the TextInput.
 */
export function BarcodeScanButton({ onScanned, size = 44 }: { onScanned: (code: string) => void; size?: number }) {
  const insets = useSafeAreaInsets();
  const focused = useIsFocused();
  const [open, setOpen] = useState(false);
  const visible = open && focused;

  return (
    <>
      <Pressable
        onPress={() => setOpen(true)}
        accessibilityRole="button"
        accessibilityLabel="Scan barcode with camera"
        className="items-center justify-center rounded-lg border border-primary bg-primary-50"
        style={{ width: size, height: size }}
      >
        <Ionicons name="barcode-outline" size={22} color={colors.primary.DEFAULT} />
      </Pressable>

      {visible && (
        <Modal visible animationType="slide" onRequestClose={() => setOpen(false)}>
          <StatusBar style="light" />
          <View className="flex-1 bg-black" style={sellerThemeVars}>
            <View className="flex-row items-center justify-between px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
              <Text variant="heading" tone="inverse">
                Scan barcode
              </Text>
              <Pressable onPress={() => setOpen(false)} accessibilityRole="button" accessibilityLabel="Close camera" className="p-1">
                <Ionicons name="close" size={26} color={colors.ink.inverse} />
              </Pressable>
            </View>

            <BarcodeCamera
              fullScreen
              onScanned={(code) => {
                setOpen(false);
                onScanned(code);
              }}
            />
          </View>
        </Modal>
      )}
    </>
  );
}
