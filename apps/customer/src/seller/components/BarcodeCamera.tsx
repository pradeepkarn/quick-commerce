import { CameraView, useCameraPermissions } from 'expo-camera';
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

const BARCODE_TYPES = ['ean13', 'ean8', 'upc_a', 'upc_e', 'code128', 'itf14'] as const;

interface BarcodeCameraProps {
  onScanned: (code: string) => void;
  fullScreen?: boolean;
}

/** Mount only on the active scanner so no other screen holds or requests the camera. */
export function BarcodeCamera({ onScanned, fullScreen = false }: BarcodeCameraProps) {
  const insets = useSafeAreaInsets();
  const [permission, requestPermission, getPermission] = useCameraPermissions({ get: false });
  const [unavailable, setUnavailable] = useState(false);
  const [requesting, setRequesting] = useState(false);
  const scanned = useRef(false);

  useEffect(() => {
    let mounted = true;
    void getPermission().catch(() => {
      if (mounted) setUnavailable(true);
    });
    return () => { mounted = false; };
  }, [getPermission]);

  const ask = async () => {
    setRequesting(true);
    try {
      await requestPermission();
    } catch {
      setUnavailable(true);
    } finally {
      setRequesting(false);
    }
  };

  if (!permission && !unavailable) return <ActivityIndicator color={colors.primary.DEFAULT} />;

  if (unavailable || !permission?.granted) {
    const canAsk = !unavailable && permission?.canAskAgain;
    let message = 'Allow camera access to scan a barcode.';
    if (unavailable) message = 'The camera is unavailable.';
    else if (permission?.status === 'denied') {
      message = canAsk ? 'Camera access was denied.' : 'Camera access was denied. You can enable it in your settings.';
    }

    return (
      <View className={fullScreen ? 'flex-1 items-center justify-center gap-4 p-6' : 'items-center gap-3 rounded-xl bg-surface p-5'}>
        <Text tone={fullScreen ? 'inverse' : 'default'} className="text-center" accessibilityLiveRegion="polite">
          {message} {fullScreen ? 'Close the scanner to enter the barcode manually.' : 'You can enter the barcode below.'}
        </Text>
        {canAsk ? <Button title="Allow camera" disabled={requesting} onPress={() => void ask()} /> : null}
      </View>
    );
  }

  return (
    <View className={fullScreen ? 'flex-1' : 'h-72 overflow-hidden rounded-2xl bg-black'}>
      <CameraView
        style={{ flex: 1 }}
        facing="back"
        barcodeScannerSettings={{ barcodeTypes: [...BARCODE_TYPES] }}
        onMountError={() => setUnavailable(true)}
        onBarcodeScanned={({ data }) => {
          const code = data?.replace(/\s+/g, '');
          if (scanned.current || !code) return;
          scanned.current = true;
          onScanned(code);
        }}
      />
      {fullScreen && (
        <View className="absolute inset-x-0 bottom-0 items-center p-4" style={{ paddingBottom: insets.bottom + 20 }}>
          <Text tone="inverse" className="text-center opacity-90">Point the camera at the barcode on the pack.</Text>
        </View>
      )}
    </View>
  );
}
