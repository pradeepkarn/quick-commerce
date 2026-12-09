import type { ExpoConfig } from 'expo/config';

import brand from '../../packages/brand/brand.json';

const app = brand.apps.rider;

const config: ExpoConfig = {
  name: app.displayName,
  slug: app.slug,
  owner: 'pkarn',
  version: '0.1.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  scheme: 'sprynt-rider',
  userInterfaceStyle: 'light',
  ios: { bundleIdentifier: app.appId, supportsTablet: false },
  android: {
    package: app.appId,
    adaptiveIcon: {
      backgroundColor: brand.colors.primary.DEFAULT,
      foregroundImage: './assets/images/android-icon-foreground.png',
      backgroundImage: './assets/images/android-icon-background.png',
      monochromeImage: './assets/images/android-icon-monochrome.png',
    },
    predictiveBackGestureEnabled: false,
  },
  web: { output: 'single', bundler: 'metro', favicon: './assets/images/favicon.png' },
  plugins: [
    'expo-router',
    'expo-secure-store',
    ['expo-location', { locationWhenInUsePermission: `${app.displayName} shares live delivery location.` }],
    ['expo-splash-screen', { backgroundColor: brand.splashBackground, image: './assets/images/splash-icon.png', imageWidth: 76 }],
  ],
  extra: {
    eas: { projectId: '70f85fd6-d82e-4597-8adc-73c0ff7673a1' },
  },
};

export default config;
