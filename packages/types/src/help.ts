import type { Id, Image, IsoDateTime, Ulid } from './common';

// GET /help/topics   (optionally ?orderId= for order-specific topics like "Item missing")
export interface HelpTopic {
  id: Id;
  title: string;
  /** Answer shown straight away; the customer can still raise a ticket after it. */
  answer: string | null;
  /** Ask for photos (damaged or wrong item). */
  needsPhotos: boolean;
  /** Ask the customer to pick items from the order. */
  needsItems: boolean;
}

export type TicketStatus = 'open' | 'awaiting_customer' | 'resolved' | 'closed';

export interface Ticket {
  id: Id;
  number: string;
  topicTitle: string;
  orderId: Ulid | null;
  status: TicketStatus;
  createdAt: IsoDateTime;
  updatedAt: IsoDateTime;
  messages: TicketMessage[];
}

export interface TicketMessage {
  id: Id;
  from: 'customer' | 'support';
  body: string;
  photos: Image[];
  at: IsoDateTime;
}

// POST /tickets   (multipart when photos are attached: photos[] up to 4 images, 5 MB each)
export interface CreateTicketRequest {
  topicId: Id;
  orderId?: Ulid;
  /** Variant ids picked from the order, for missing/damaged items. */
  variantIds?: Id[];
  message: string;
}

// POST /tickets/{id}/messages   (multipart, same photo rules)
export interface ReplyTicketRequest {
  body: string;
}
