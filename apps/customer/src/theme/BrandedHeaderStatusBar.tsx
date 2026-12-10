import { useIsFocused } from 'expo-router';
import { StatusBar } from 'expo-status-bar';

/** Branded headers use light icons. Unfocused screens leave the mode's default in place. */
export function BrandedHeaderStatusBar() {
  return useIsFocused() ? <StatusBar style="light" /> : null;
}
