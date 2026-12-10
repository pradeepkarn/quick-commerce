import type { ApiError as ApiErrorBody, ErrorCode } from '@sprynt/types';

/** Thrown by every transport for an error response, so screens handle mock and real errors the same way. */
export class ApiError extends Error {
  readonly code: ErrorCode;
  readonly status: number;
  readonly fields?: Record<string, string[]>;
  readonly retryAfterSec?: number;
  readonly data?: unknown;

  constructor(status: number, body: ApiErrorBody['error'], data?: unknown) {
    super(body.message);
    this.name = 'ApiError';
    this.status = status;
    this.code = body.code;
    this.fields = body.fields;
    this.retryAfterSec = body.retryAfterSec;
    this.data = data;
  }

  toBody(): ApiErrorBody {
    return { error: { code: this.code, message: this.message, fields: this.fields, retryAfterSec: this.retryAfterSec } };
  }
}

const statusFor: Partial<Record<ErrorCode, number>> = {
  unauthenticated: 401,
  forbidden: 403,
  not_found: 404,
  validation_failed: 422,
  app_update_required: 426,
  rate_limited: 429,
  otp_throttled: 429,
  server_error: 500,
};

/** Shortcut for the mock and tests: `fail('out_of_stock', 'Only 2 left')`. Business errors default to 422. */
export function fail(code: ErrorCode, message: string, extra?: { fields?: Record<string, string[]>; retryAfterSec?: number }): never {
  throw new ApiError(statusFor[code] ?? 422, { code, message, ...extra });
}

export function isApiError(e: unknown): e is ApiError {
  return e instanceof ApiError;
}

/** Mode changes can stop requests without requiring any user action. */
export function isSilentApiError(e: unknown): boolean {
  return isApiError(e) && (e.code === 'wrong_mode' || e.code === 'aborted');
}
