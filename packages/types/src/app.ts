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
  };
  /** Links shown in the profile screen. */
  legal: { terms: string; privacy: string; refunds: string };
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
