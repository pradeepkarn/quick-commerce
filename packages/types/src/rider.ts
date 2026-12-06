import type { Id, LatLng, Paise } from './common';

export interface RiderProfile {
  id: Id;
  name: string;
  phone: string;
  vehicleType: string;
  payType: 'commission' | 'salary';
  isOnline: boolean;
  deliveredCount: number;
  earningsPaise: Paise;
  codCashInHandPaise: Paise;
}

export interface RiderOrder {
  id: Id;
  orderNumber: string;
  status: string;
  paymentMethod: string;
  paymentStatus: string;
  grandTotal: Paise;
  itemCount: number;
  customerName: string;
  customerPhone: string;
  addressLine: string;
  destination: LatLng;
  /** Where to collect the order. */
  pickup: { name: string; addressLine: string; location: LatLng | null };
  /** Customer name, phone, house details and instructions are filled in only for the rider who took the job. */
  deliveryInstructions: string | null;
  items: { name: string; variantLabel: string; qty: number }[];
  placedAt: string;
}
