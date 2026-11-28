import type { BodyOf, CustomerEndpointKey, ParamsOf, QueryOf, ResponseOf } from '@sprynt/types';

/** What a call needs besides the endpoint key; parts the endpoint doesn't take are left out of the type. */
export type RequestArgs<K extends CustomerEndpointKey> = (ParamsOf<K> extends undefined ? { params?: undefined } : { params: ParamsOf<K> }) &
  (QueryOf<K> extends undefined ? { query?: undefined } : { query: QueryOf<K> }) &
  (BodyOf<K> extends undefined ? { body?: undefined } : { body: BodyOf<K> });

type ArgsTuple<K extends CustomerEndpointKey> = object extends RequestArgs<K> ? [args?: RequestArgs<K>] : [args: RequestArgs<K>];

/** Who is calling: read fresh on every request. */
export interface Session {
  token: string | null;
  storeId: string | null;
  deviceId: string;
  appVersion: string;
  platform: 'ios' | 'android';
}

export interface RawRequest {
  key: CustomerEndpointKey;
  params?: Record<string, string>;
  query?: Record<string, string | number | boolean | undefined>;
  body?: unknown;
  session: Session;
}

/** The real API and the mock both implement this. They resolve with the response body or throw `ApiError`. */
export interface Transport {
  send(req: RawRequest): Promise<unknown>;
}

export interface ApiClient {
  request<K extends CustomerEndpointKey>(key: K, ...args: ArgsTuple<K>): Promise<ResponseOf<K>>;
}

export function createApiClient(transport: Transport, getSession: () => Session): ApiClient {
  return {
    async request(key, ...args) {
      const a = (args[0] ?? {}) as { params?: Record<string, string>; query?: RawRequest['query']; body?: unknown };
      const res = await transport.send({ key, params: a.params, query: a.query, body: a.body, session: getSession() });
      return res as never;
    },
  };
}
