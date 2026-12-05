import type { CustomerEndpointKey } from '@sprynt/types';

import type { RawRequest, Transport } from '../client';
import { ApiError, fail } from '../errors';
import { endpointMeta } from '../meta';
import { MockDb, SECOND_STORE_ID, STORE_ID, storeById, STORES, type MockOptions } from './db';
import { handlers, type MockReq } from './handlers';

export { MockDb, SECOND_STORE_ID, STORE_ID, STORES, type MockOptions };

/**
 * The in-memory backend. Same rules for sign-in and store as the real API (from the contract's endpoint table),
 * same error shape, a little network delay. Pass `db` to share or inspect state in tests.
 */
export function mockTransport(options: MockOptions = {}, db = new MockDb(options)): Transport & { db: MockDb } {
  return {
    db,
    async send({ key, params, query, body, session }: RawRequest) {
      const [min, max] = db.opt.latencyMs;
      if (max > 0) await new Promise((r) => setTimeout(r, min + Math.random() * (max - min)));

      const meta = endpointMeta[key];
      const userId = session.token ? (db.tokens.get(session.token) ?? null) : null;
      try {
        // A token that is sent but unknown or expired is always 401, even where signing in is optional
        if (session.token && !userId) fail('unauthenticated', 'Your session has ended. Please sign in again.');
        if (meta.auth === 'required' && !userId) fail('unauthenticated', 'Please sign in to continue.');
        if (meta.store && !storeById(session.storeId)) fail('validation_failed', 'Pick your delivery location first.', { fields: { 'X-Store-Id': ['Missing or unknown store.'] } });

        const handler = handlers[key] as (req: MockReq<CustomerEndpointKey>) => unknown;
        const result = handler({
          params: params as never,
          query: (query ?? {}) as never,
          body: body as never,
          ctx: { db, userId, token: session.token, storeId: session.storeId, deviceId: session.deviceId },
        });
        // A copy, so screens can't change the mock's memory by editing what they got back
        return result === undefined ? undefined : structuredClone(result);
      } catch (e) {
        if (e instanceof ApiError) throw e;
        throw new ApiError(500, { code: 'server_error', message: e instanceof Error ? e.message : 'Mock error' });
      }
    },
  };
}
