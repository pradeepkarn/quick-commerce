import { brand } from '@sprynt/brand';
import type { ApiError as ApiErrorBody, AppName } from '@sprynt/types';

import type { RawRequest, Transport } from './client';
import { ApiError } from './errors';
import { splitKey } from './meta';

export interface HttpOptions {
  /** e.g. "https://api.example.com" (no trailing slash). Requests go to `${baseUrl}/api/v1/${app}/...`. */
  baseUrl: string;
  app?: AppName;
  timeoutMs?: number;
}

const inFlight: Record<AppName, Set<() => void>> = {
  customer: new Set(),
  seller: new Set(),
  rider: new Set(),
};

export function abortAll(app: AppName): void {
  for (const abort of [...inFlight[app]]) abort();
}

/** The real backend. */
export function httpTransport({ baseUrl, app = 'customer', timeoutMs = 15000 }: HttpOptions): Transport {
  return {
    async send({ key, params, query, body, session }: RawRequest) {
      const { method, path } = splitKey(key, params, app);
      const qs = new URLSearchParams();
      for (const [k, v] of Object.entries(query ?? {})) if (v !== undefined) qs.set(k, String(v));
      const url = `${baseUrl}/api/v1/${app}${path}${qs.size ? `?${qs}` : ''}`;

      const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Device-Id': session.deviceId,
        'X-App-Version': session.appVersion,
        'X-Platform': session.platform,
      };
      if (session.token) headers.Authorization = `Bearer ${session.token}`;
      if (session.storeId) headers['X-Store-Id'] = session.storeId;
      // A form (photo upload) sets its own multipart boundary; everything else is JSON
      const isForm = typeof FormData !== 'undefined' && body instanceof FormData;
      if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';

      let fetchMethod = method;
      if (isForm && method !== 'POST') {
        (body as FormData).append('_method', method);
        fetchMethod = 'POST';
      }

      const controller = new AbortController();
      let cancelled = false;
      const abort = () => {
        cancelled = true;
        controller.abort();
      };
      inFlight[app].add(abort);
      try {
        // Uploads (and the AI read behind Snap to add) take longer than a JSON call
        const timer = setTimeout(() => controller.abort(), isForm ? Math.max(timeoutMs, 90000) : timeoutMs);
        let res: Response;
        try {
          res = await fetch(url, { method: fetchMethod, headers, body: body === undefined ? undefined : isForm ? (body as FormData) : JSON.stringify(body), signal: controller.signal });
        } catch {
          throw new ApiError(0, { code: 'server_error', message: `Can't reach ${brand.name}. Check your internet and try again.` });
        } finally {
          clearTimeout(timer);
        }

        if (res.status === 204) return undefined;
        const json: unknown = await res.json().catch(() => undefined);
        if (!res.ok) {
          const parsed = json as (ApiErrorBody & { data?: unknown }) | undefined;
          throw new ApiError(res.status, parsed?.error ?? { code: 'server_error', message: 'Something went wrong. Please try again.' }, parsed?.data);
        }
        return json;
      } finally {
        inFlight[app].delete(abort);
        // An explicit cancellation wins even if headers or a response body already arrived.
        if (cancelled) throw new ApiError(0, { code: 'aborted', message: 'The request was cancelled.' });
      }
    },
  };
}
