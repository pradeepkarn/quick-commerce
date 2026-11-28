import type { LatLng, Page } from '@sprynt/types';

const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/** A ULID: 10 time characters + 16 random ones. */
export function ulid(now: number): string {
  let time = '';
  let t = now;
  for (let i = 0; i < 10; i++) {
    time = CROCKFORD[t % 32] + time;
    t = Math.floor(t / 32);
  }
  let rand = '';
  for (let i = 0; i < 16; i++) rand += CROCKFORD[Math.floor(Math.random() * 32)];
  return time + rand;
}

export function randomToken(): string {
  let s = '';
  for (let i = 0; i < 40; i++) s += CROCKFORD[Math.floor(Math.random() * 32)];
  return s.toLowerCase();
}

export function digits(n: number): string {
  let s = '';
  for (let i = 0; i < n; i++) s += String(Math.floor(Math.random() * 10));
  return s;
}

/** Straight-line distance in km. */
export function distanceKm(a: LatLng, b: LatLng): number {
  const R = 6371;
  const rad = (d: number) => (d * Math.PI) / 180;
  const dLat = rad(b.lat - a.lat);
  const dLng = rad(b.lng - a.lng);
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2;
  return 2 * R * Math.asin(Math.sqrt(h));
}

export function lerp(a: LatLng, b: LatLng, f: number): LatLng {
  const k = Math.min(1, Math.max(0, f));
  return { lat: a.lat + (b.lat - a.lat) * k, lng: a.lng + (b.lng - a.lng) * k };
}

/** Offset-based cursor pages. */
export function paginate<T>(all: T[], cursor: string | undefined, size = 20): Page<T> {
  const start = cursor ? Number(cursor) || 0 : 0;
  const data = all.slice(start, start + size);
  const next = start + size;
  return { data, nextCursor: next < all.length ? String(next) : null };
}

export function iso(ms: number): string {
  return new Date(ms).toISOString().replace(/\.\d{3}Z$/, 'Z');
}

/** Hour of the day in India time (UTC+5:30). */
export function indiaHour(ms: number): number {
  return new Date(ms + 5.5 * 3600_000).getUTCHours();
}
