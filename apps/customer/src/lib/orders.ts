import type { OrderStatus, PaymentMethod } from '@sprynt/types';
import type { BadgeProps } from '@sprynt/ui';

export function statusTone(s: OrderStatus): NonNullable<BadgeProps['tone']> {
  if (s === 'delivered') return 'success';
  if (s === 'cancelled' || s === 'refunded') return 'danger';
  if (s === 'placed') return 'warning';
  return 'primary';
}

export const paymentLabel: Record<PaymentMethod, string> = {
  upi: 'UPI',
  card: 'Card',
  netbanking: 'Net banking',
  wallet: 'Wallet',
  cod: 'Cash on delivery',
};

/** "28 Nov, 4:05 PM" in India time. */
export function shortDateTime(iso: string): string {
  return new Date(iso).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });
}
