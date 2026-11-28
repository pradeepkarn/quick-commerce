import { router } from 'expo-router';
import { create } from 'zustand';

import type { PlaceOrderResponse } from '@sprynt/types';

import { USE_MOCK } from './api';

type RazorpayDetails = NonNullable<PlaceOrderResponse['razorpay']>;

export type PaymentResult = { ok: true; razorpayPaymentId: string; razorpaySignature: string } | { ok: false; reason: 'cancelled' | 'failed' };

interface PendingPay {
  details: RazorpayDetails | null;
  resolve: ((r: PaymentResult) => void) | null;
}

/** The payment waiting on the test payment screen (mock mode). */
export const usePendingPay = create<PendingPay>(() => ({ details: null, resolve: null }));

/**
 * Opens the payment sheet and waits for the customer.
 * Mock: Sprynt's own test screen (/pay) with "Pay" and "Fail" buttons.
 * Real: Razorpay Checkout (react-native-razorpay), which needs a development build: added with the EAS builds (step 8).
 */
export function startPayment(details: RazorpayDetails): Promise<PaymentResult> {
  if (!USE_MOCK) return Promise.reject(new Error('Online payment needs the Sprynt app build (Razorpay SDK). Use cash on delivery for now.'));
  return new Promise((resolve) => {
    usePendingPay.setState({ details, resolve });
    router.push('/pay');
  });
}

export function finishPayment(result: PaymentResult): void {
  const { resolve } = usePendingPay.getState();
  usePendingPay.setState({ details: null, resolve: null });
  resolve?.(result);
}
