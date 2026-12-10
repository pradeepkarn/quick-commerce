import { Platform } from 'react-native';

import { createApiClient, guardedTransport, httpTransport, isApiError, type Transport } from '@sprynt/api';

import { useSession } from './session';

const API_URL = process.env.EXPO_PUBLIC_API_URL ?? 'http://192.168.1.2:8000';
const live = httpTransport({ baseUrl: API_URL, app: 'seller' });

const transport: Transport = {
  async send(req) {
    try {
      return await live.send(req);
    } catch (e) {
      if (isApiError(e) && e.code === 'unauthenticated' && req.session.token) {
        useSession.getState().signOut();
      }
      throw e;
    }
  },
};

export const sellerApi = createApiClient(guardedTransport('seller', transport), () => {
  const s = useSession.getState();
  return {
    token: s.token,
    storeId: s.storeId,
    deviceId: s.deviceId,
    appVersion: '0.1.0',
    platform: Platform.OS === 'ios' ? 'ios' : 'android',
  };
});
