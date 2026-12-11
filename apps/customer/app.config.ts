import type { ExpoConfig } from 'expo/config';

import brand from '../../packages/brand/brand.json';

const app = brand.apps.customer;
const sellerCameraPermission = `${app.displayName} uses the camera to scan barcodes and photograph products in seller mode.`;

// Android maps need a Google Maps key. Set GOOGLE_MAPS_ANDROID_API_KEY as an EAS environment variable (never in git);
// without it the location picker and order tracking maps are blank on Android builds.
const googleMapsAndroidKey = process.env.GOOGLE_MAPS_ANDROID_API_KEY;
// "Sign in with Google" works on Android with no config plugin. iOS needs its OAuth client's reversed ID as a URL
// scheme: set GOOGLE_IOS_URL_SCHEME (com.googleusercontent.apps....) when an iOS build is made.
const googleIosUrlScheme = process.env.GOOGLE_IOS_URL_SCHEME;

const config: ExpoConfig = {
  name: app.displayName,
  slug: app.slug,
  owner: 'pkarn',
  version: '0.1.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  scheme: brand.scheme,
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
    ['react-native-maps', googleMapsAndroidKey ? { androidGoogleMapsApiKey: googleMapsAndroidKey } : {}],
    'expo-secure-store',
    ...(googleIosUrlScheme ? [['@react-native-google-signin/google-signin', { iosUrlScheme: googleIosUrlScheme }] as [string, object]] : []),
    [
      'expo-camera',
      { cameraPermission: sellerCameraPermission, microphonePermission: false, recordAudioAndroid: false },
    ],
    [
      'expo-image-picker',
      {
        cameraPermission: sellerCameraPermission,
        photosPermission: `${app.displayName} lets you pick product photos in seller mode.`,
        microphonePermission: false,
      },
    ],
    'expo-file-system',
    [
      'expo-build-properties',
      {
        android: {
          // Release builds shrink Java code (R8). It removed WorkManager's generated database
          // (pulled in by react-native-maps), so the app crashed on start. Keep it.
          extraProguardRules: [
            '-keep class * extends androidx.room.RoomDatabase { <init>(); }',
            '-keep class androidx.work.impl.** { *; }',
          ].join('\n'),
        },
      },
    ],
    [
      'expo-location',
      {
        locationWhenInUsePermission: `${app.displayName} uses your location to find the nearest store and deliver to you.`,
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
    eas: { projectId: '002d55b2-d8df-4906-945b-8b144f993b3e' },
  },
  experiments: {
    typedRoutes: true,
    reactCompiler: true,
  },
};

export default config;
