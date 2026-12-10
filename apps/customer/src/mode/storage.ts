import { File, Paths } from 'expo-file-system';
import { Platform } from 'react-native';

import type { AppMode } from '@sprynt/api';

const KEY = 'sprynt.app.mode.v1';

export async function readSavedMode(): Promise<AppMode> {
  try {
    const saved = Platform.OS === 'web'
      ? globalThis.localStorage?.getItem(KEY)
      : await new File(Paths.document, KEY).text();
    return saved === 'seller' ? 'seller' : 'customer';
  } catch {
    return 'customer';
  }
}

export function saveMode(mode: AppMode): void {
  try {
    if (Platform.OS === 'web') {
      globalThis.localStorage?.setItem(KEY, mode);
    } else {
      const file = new File(Paths.document, KEY);
      if (!file.exists) file.create();
      file.write(mode);
    }
  } catch {
    // The active mode still works if settings cannot be saved on this device.
  }
}
