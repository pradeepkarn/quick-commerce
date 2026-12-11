export type ThemeShadeScale = {
  50: string;
  100: string;
  200: string;
  300: string;
  400: string;
  500: string;
  600: string;
  700: string;
  800: string;
  900: string;
  DEFAULT: string;
};

export type ThemeHeaderStyle = 'solid' | 'gradient' | 'pattern';

export interface AppThemeConfig {
  version: number;
  colors: {
    primary: ThemeShadeScale;
    accent: ThemeShadeScale;
  };
  headerStyle: ThemeHeaderStyle;
  logo: {
    url: string | null;
    darkUrl: string | null;
  } | null;
}

// GET /app/config   (first call on launch, no sign-in needed)
export interface AppConfig {
  brand: {
    name: string;
    tagline: string;
    supportPhone: string;
    supportEmail: string;
  };
  /** Below this the app must update (blocking screen). */
  minVersion: string;
  /** Below this the app suggests an update. */
  latestVersion: string;
  features: {
    cod: boolean;
    tipping: boolean;
    coupons: boolean;
    guestBrowsing: boolean;
    /** Mobile-number (SMS code) sign-in is offered. Off until an SMS provider is set; email and Google stay. */
    phoneLogin: boolean;
  };
  /** Links shown in the profile screen. */
  legal: { terms: string; privacy: string; refunds: string };
  /** Published customer app theme, or null when using default brand.json. */
  theme: AppThemeConfig | null;
}

// POST /devices   (after sign-in and whenever the Expo push token changes)
export interface RegisterDeviceRequest {
  expoPushToken: string;
  platform: 'ios' | 'android';
  appVersion: string;
}
// DELETE /devices/{expoPushToken}   (on sign-out)

/** Data inside a push notification, so a tap opens the right screen. */
export type PushData =
  | { type: 'order_status'; orderId: string }
  | { type: 'ticket_reply'; ticketId: string }
  | { type: 'promo'; link: string };
