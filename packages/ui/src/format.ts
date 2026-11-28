import type { Paise } from '@sprynt/types';

/** `14900` → "₹149", `14950` → "₹149.50". Indian digit grouping: `1234500` → "₹12,345". */
export function formatPaise(paise: Paise): string {
  const rupees = Math.floor(Math.abs(paise) / 100);
  const rest = Math.abs(paise) % 100;
  const grouped = rupees.toLocaleString('en-IN');
  const sign = paise < 0 ? '−' : '';
  return `${sign}₹${grouped}${rest ? `.${String(rest).padStart(2, '0')}` : ''}`;
}

/** Joins class names, skipping empty ones. */
export function cn(...parts: (string | false | null | undefined)[]): string {
  return parts.filter(Boolean).join(' ');
}
