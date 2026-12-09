import type { ExpoConfig } from 'expo/config';

import brand from '../../packages/brand/brand.json';

const app = brand.apps.seller;

const config: ExpoConfig = {
  name: app.displayName,
  slug: app.slug,
  owner: 'pkarn',
  version: '0.1.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  scheme: 'sprynt-seller',
  userInterfaceStyle: 'light',
  ios: {
    bundleIdentifier: app.appId,
    supportsTablet: false,
  },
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
  web: {
    output: 'single',
    bundler: 'metro',
    favicon: './assets/images/favicon.png',
  },
  plugins: [
    'expo-router',
    'expo-secure-store',
    [
      'expo-camera',
      {
        cameraPermission: `${app.displayName} uses your camera to scan product barcodes and photograph product packs.`,
      },
    ],
    [
      'expo-image-picker',
      {
        cameraPermission: `${app.displayName} uses your camera to photograph product packs for your listings.`,
        photosPermission: `${app.displayName} lets you pick photos of product packs for your listings.`,
        microphonePermission: false,
      },
    ],
    [
      'expo-splash-screen',
      {
        backgroundColor: brand.splashBackground,
        image: './assets/images/splash-icon.png',
        imageWidth: 76,
      },
    ],
  ],
  extra: {
    eas: { projectId: 'b8923d51-9509-47d7-b132-494a66ae0ca7' },
  },
};

export default config;
