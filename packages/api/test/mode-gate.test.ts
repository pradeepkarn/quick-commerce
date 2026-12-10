import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { abortAll, createApiClient, getMode, guardedTransport, httpTransport, isSilentApiError, onModeChange, setMode, type AppMode, type Session } from '../src';

const baseUrl = 'http://localhost:8000';
const session: Session = { token: null, storeId: null, deviceId: 'device', appVersion: '0.1.0', platform: 'android' };
const fetchMock = vi.fn<typeof fetch>();

function makeClient(app: AppMode) {
  return createApiClient(guardedTransport(app, httpTransport({ baseUrl, app })), () => session);
}

function pendingResponse(signal: AbortSignal | null | undefined, onReady?: (finish: () => void) => void): Promise<Response> {
  return new Promise((resolve, reject) => {
    signal?.addEventListener('abort', () => reject(new Error('Fetch cancelled')), { once: true });
    onReady?.(() => resolve(Response.json({ data: [] })));
  });
}

describe('app mode gate', () => {
  beforeEach(() => {
    setMode('customer');
    fetchMock.mockReset().mockImplementation(async () => Response.json({ data: [] }));
    vi.stubGlobal('fetch', fetchMock);
  });

  afterEach(() => {
    abortAll('customer');
    abortAll('seller');
    setMode('customer');
    vi.unstubAllGlobals();
  });

  it('notifies subscribers only when the mode changes and supports unsubscribing', () => {
    const listener = vi.fn();
    const unsubscribe = onModeChange(listener);

    setMode('seller');
    setMode('seller');
    unsubscribe();
    setMode('customer');

    expect(getMode()).toBe('customer');
    expect(listener.mock.calls).toEqual([['seller']]);
  });

  it('blocks customer requests in seller mode before fetch', async () => {
    setMode('seller');
    await expect(makeClient('customer').request('GET /stores/nearby', { query: { lat: 1, lng: 2 } }))
      .rejects.toMatchObject({ status: 0, code: 'wrong_mode' });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('blocks seller requests in customer mode before fetch', async () => {
    await expect(makeClient('seller').request('GET /seller/stores'))
      .rejects.toMatchObject({ status: 0, code: 'wrong_mode' });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('sends requests to the matching app URL', async () => {
    await makeClient('customer').request('GET /stores/nearby', { query: { lat: 1, lng: 2 } });
    expect(fetchMock).toHaveBeenCalledExactlyOnceWith(`${baseUrl}/api/v1/customer/stores/nearby?lat=1&lng=2`, expect.objectContaining({ method: 'GET' }));

    fetchMock.mockClear();
    setMode('seller');
    await makeClient('seller').request('GET /seller/stores');
    expect(fetchMock).toHaveBeenCalledExactlyOnceWith(`${baseUrl}/api/v1/seller/stores`, expect.objectContaining({ method: 'GET' }));
  });

  it('routes shared OTP keys according to the transport app', async () => {
    const seller = makeClient('seller');
    const args = { body: { phone: '9876543210' } };

    await expect(seller.request('POST /auth/otp/send', args)).rejects.toMatchObject({ code: 'wrong_mode' });
    expect(fetchMock).not.toHaveBeenCalled();

    setMode('seller');
    await seller.request('POST /auth/otp/send', args);
    expect(fetchMock).toHaveBeenCalledExactlyOnceWith(`${baseUrl}/api/v1/seller/auth/otp/send`, expect.objectContaining({ method: 'POST' }));
  });

  it('aborts pending customer requests while leaving seller requests running', async () => {
    let finishSeller!: () => void;
    fetchMock
      .mockImplementationOnce((_url, init) => pendingResponse(init?.signal))
      .mockImplementationOnce((_url, init) => pendingResponse(init?.signal, (finish) => { finishSeller = finish; }));

    const customer = makeClient('customer').request('GET /stores/nearby', { query: { lat: 1, lng: 2 } });
    const rejected = expect(customer).rejects.toMatchObject({ status: 0, code: 'aborted' });
    const standaloneSeller = createApiClient(httpTransport({ baseUrl, app: 'seller' }), () => session);
    const seller = standaloneSeller.request('GET /seller/stores');
    abortAll('customer');

    await rejected;
    expect(isSilentApiError(await customer.catch((error: unknown) => error))).toBe(true);
    expect(fetchMock.mock.calls[1]?.[1]?.signal?.aborted).toBe(false);
    finishSeller();
    await expect(seller).resolves.toEqual({ data: [] });
  });

  it('automatically aborts the previous mode before notifying subscribers', async () => {
    fetchMock.mockImplementation((_url, init) => pendingResponse(init?.signal));

    const customer = makeClient('customer').request('GET /stores/nearby', { query: { lat: 1, lng: 2 } });
    const customerRejected = expect(customer).rejects.toMatchObject({ code: 'aborted' });
    const customerSignal = fetchMock.mock.calls[0]?.[1]?.signal;
    const unsubscribe = onModeChange((mode) => {
      expect(mode).toBe('seller');
      expect(customerSignal?.aborted).toBe(true);
    });
    try {
      setMode('seller');
    } finally {
      unsubscribe();
    }
    await customerRejected;

    const seller = makeClient('seller').request('GET /seller/stores');
    const sellerRejected = expect(seller).rejects.toMatchObject({ code: 'aborted' });
    const sellerSignal = fetchMock.mock.calls[1]?.[1]?.signal;
    setMode('seller');
    expect(sellerSignal?.aborted).toBe(false);
    setMode('customer');
    expect(sellerSignal?.aborted).toBe(true);
    await sellerRejected;
  });

  it('returns an abort error instead of an authentication error during response-body reading', async () => {
    let finishBody!: (value: unknown) => void;
    const response = new Response(null, { status: 401 });
    const json = vi.spyOn(response, 'json').mockImplementation(() => new Promise((resolve) => { finishBody = resolve; }));
    fetchMock.mockResolvedValueOnce(response);

    const customer = makeClient('customer').request('GET /stores/nearby', { query: { lat: 1, lng: 2 } });
    const rejected = expect(customer).rejects.toMatchObject({ code: 'aborted' });
    await vi.waitFor(() => expect(json).toHaveBeenCalledOnce());
    abortAll('customer');
    finishBody({ error: { code: 'unauthenticated', message: 'Session expired.' } });

    await rejected;
  });

  it('preserves the existing network error for a timeout', async () => {
    fetchMock.mockImplementationOnce((_url, init) => pendingResponse(init?.signal));
    const client = createApiClient(httpTransport({ baseUrl, timeoutMs: 1 }), () => session);
    await expect(client.request('GET /stores/nearby', { query: { lat: 1, lng: 2 } }))
      .rejects.toMatchObject({ status: 0, code: 'server_error' });
  });
});
