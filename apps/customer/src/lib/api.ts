import { Platform } from 'react-native';

import { createApiClient, httpTransport, isApiError, mockTransport, type Transport } from '@sprynt/api';

import { useSession } from './session';

/**
 * The one API client for the app.
 * EXPO_PUBLIC_USE_MOCK=false + EXPO_PUBLIC_API_URL=https://... uses the real backend; anything else uses the mock.
 */
export const USE_MOCK = process.env.EXPO_PUBLIC_USE_MOCK !== 'false';
const API_URL = process.env.EXPO_PUBLIC_API_URL ?? '';
const CATALOG_PREVIEW = process.env.EXPO_PUBLIC_CATALOG_PREVIEW === 'true';

if ((!USE_MOCK || CATALOG_PREVIEW) && !API_URL) throw new Error('EXPO_PUBLIC_API_URL is required for the Laravel API');

const mock = mockTransport({ orderSpeed: Number(process.env.EXPO_PUBLIC_MOCK_ORDER_SPEED ?? 1) });
const live = httpTransport({ baseUrl: API_URL, app: 'customer' });
// Catalogue preview: stores come from Laravel; only the map lookups stay on the demo data
const previewLocationEndpoints = ['GET /geo/reverse', 'GET /geo/autocomplete', 'GET /geo/place/{placeId}'];

/** A 401 means the token is gone (expired, or the mock restarted): sign out so screens ask again. */
const transport: Transport = {
  async send(req) {
    try {
      // Preview keeps demo map lookups until the Laravel maps API is available
      const useDemo = CATALOG_PREVIEW ? previewLocationEndpoints.includes(req.key) : USE_MOCK;
      return await (useDemo ? mock : live).send(useDemo && CATALOG_PREVIEW ? { ...req, session: { ...req.session, token: null } } : req);
    } catch (e) {
      if (isApiError(e) && e.code === 'unauthenticated' && req.session.token) useSession.getState().signOut();
      throw e;
    }
  },
};

export const api = createApiClient(transport, () => {
  const s = useSession.getState();
  return {
    token: s.token,
    storeId: s.spot?.storeId || null,
    deviceId: s.deviceId,
    appVersion: '0.1.0',
    platform: Platform.OS === 'ios' ? 'ios' : 'android',
  };
});
