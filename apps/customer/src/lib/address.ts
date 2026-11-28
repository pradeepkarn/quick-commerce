import type { Address } from '@sprynt/types';

export const addressLabel = (a: Address) => (a.label === 'other' ? (a.customLabel ?? 'Other') : a.label === 'home' ? 'Home' : 'Work');
export const addressLine = (a: Address) => [a.houseDetails, a.area, a.landmark, a.city].filter(Boolean).join(', ');
