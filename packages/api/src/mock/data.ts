/**
 * Sample catalogue for the mock API. Grocery is a placeholder until the owner decides what sells first;
 * the shapes are what matter. Images are placeholders from placehold.co.
 */
import type { Category, Image, NetQuantityUnit } from '@sprynt/types';

function img(text: string, bg: string, fg: string): Image {
  const t = encodeURIComponent(text);
  return {
    url: `https://placehold.co/600x600/${bg}/${fg}.png?text=${t}`,
    thumbUrl: `https://placehold.co/240x240/${bg}/${fg}.png?text=${t}`,
    width: 600,
    height: 600,
    alt: text,
  };
}

interface CatSeed {
  id: string;
  name: string;
  bg: string;
  fg: string;
  subs: { id: string; name: string }[];
}

export const categorySeeds: CatSeed[] = [
  { id: 'c-fruits-veg', name: 'Fruits & Vegetables', bg: 'E3F6EC', fg: '1E9E5A', subs: [{ id: 'c-veg', name: 'Fresh Vegetables' }, { id: 'c-fruits', name: 'Fresh Fruits' }] },
  { id: 'c-dairy', name: 'Dairy, Bread & Eggs', bg: 'F3EEFD', fg: '6C2BD9', subs: [{ id: 'c-milk', name: 'Milk & Curd' }, { id: 'c-bread-eggs', name: 'Bread & Eggs' }, { id: 'c-butter-cheese', name: 'Butter & Cheese' }] },
  { id: 'c-snacks', name: 'Snacks & Munchies', bg: 'FDF3DE', fg: 'B87500', subs: [{ id: 'c-chips', name: 'Chips & Namkeen' }, { id: 'c-biscuits', name: 'Biscuits & Cookies' }] },
  { id: 'c-drinks', name: 'Cold Drinks & Juices', bg: 'E6F1FD', fg: '1F5FAF', subs: [{ id: 'c-soft', name: 'Soft Drinks' }, { id: 'c-juices', name: 'Juices' }] },
  { id: 'c-staples', name: 'Atta, Rice & Dal', bg: 'F8FDE6', fg: '637E0F', subs: [{ id: 'c-atta-rice', name: 'Atta & Rice' }, { id: 'c-dal', name: 'Dal & Pulses' }, { id: 'c-oil', name: 'Oil & Ghee' }] },
  { id: 'c-home', name: 'Cleaning & Household', bg: 'FBE6E6', fg: 'B5341E', subs: [{ id: 'c-cleaning', name: 'Cleaners' }, { id: 'c-paper', name: 'Tissues & Foils' }] },
];

export function buildCategories(): Category[] {
  return categorySeeds.map((c) => ({
    id: c.id,
    name: c.name,
    image: img(c.name.split(' ')[0] ?? c.name, c.bg, c.fg),
    children: c.subs.map((s) => ({ id: s.id, name: s.name, image: img(s.name.split(' ')[0] ?? s.name, c.bg, c.fg), children: [] })),
  }));
}

/** [label, netQuantity, unit, mrp paise, price paise, stock] */
type VariantSeed = [string, number, NetQuantityUnit, number, number, number];

export interface ProductSeed {
  id: string;
  sub: string;
  name: string;
  brand: string | null;
  isVeg: boolean | null;
  badge: string | null;
  variants: VariantSeed[];
  shelfLife: string | null;
}

const p = (id: string, sub: string, name: string, brand: string | null, isVeg: boolean | null, badge: string | null, shelfLife: string | null, ...variants: VariantSeed[]): ProductSeed => ({
  id,
  sub,
  name,
  brand,
  isVeg,
  badge,
  shelfLife,
  variants,
});

export const productSeeds: ProductSeed[] = [
  p('p1', 'c-veg', 'Onion', null, true, 'Bestseller', '7 days', ['1 kg', 1, 'kg', 4500, 3600, 80], ['2 kg', 2, 'kg', 9000, 6900, 40]),
  p('p2', 'c-veg', 'Tomato (Hybrid)', null, true, null, '4 days', ['500 g', 500, 'g', 3000, 2400, 60]),
  p('p3', 'c-veg', 'Potato', null, true, null, '10 days', ['1 kg', 1, 'kg', 4000, 3500, 90]),
  p('p4', 'c-veg', 'Coriander Bunch', null, true, null, '2 days', ['100 g', 100, 'g', 1500, 1200, 4]),
  p('p5', 'c-fruits', 'Banana (Robusta)', null, true, 'Fresh', '3 days', ['6 pcs', 6, 'pc', 6000, 4900, 50]),
  p('p6', 'c-fruits', 'Apple (Shimla)', null, true, null, '10 days', ['4 pcs', 4, 'pc', 18000, 14900, 30]),
  p('p7', 'c-fruits', 'Pomegranate', null, true, null, '7 days', ['2 pcs', 2, 'pc', 16000, 13500, 0]),
  p('p8', 'c-milk', 'Toned Milk', 'Morning Farm', true, 'Daily', '2 days', ['500 ml', 500, 'ml', 2900, 2800, 120], ['1 l', 1, 'l', 5800, 5600, 80]),
  p('p9', 'c-milk', 'Fresh Curd', 'Morning Farm', true, null, '5 days', ['400 g', 400, 'g', 4500, 4200, 40]),
  p('p10', 'c-milk', 'Full Cream Milk', 'Morning Farm', true, null, '2 days', ['500 ml', 500, 'ml', 3400, 3300, 70]),
  p('p11', 'c-bread-eggs', 'Brown Bread', 'Oven Story', true, null, '4 days', ['400 g', 400, 'g', 5500, 4500, 3]),
  p('p12', 'c-bread-eggs', 'White Sandwich Bread', 'Oven Story', true, null, '4 days', ['350 g', 350, 'g', 4000, 3800, 25]),
  p('p13', 'c-bread-eggs', 'Farm Eggs', 'Hen House', false, null, '10 days', ['Pack of 6', 6, 'pc', 6000, 6000, 30], ['Pack of 12', 12, 'pc', 11500, 10800, 20]),
  p('p14', 'c-butter-cheese', 'Salted Butter', 'Creamline', true, null, '6 months', ['100 g', 100, 'g', 6200, 6000, 40]),
  p('p15', 'c-butter-cheese', 'Cheese Slices', 'Creamline', true, null, '6 months', ['200 g', 200, 'g', 15500, 13900, 25]),
  p('p16', 'c-chips', 'Classic Salted Chips', 'Crunchy Co', true, 'Bestseller', '4 months', ['52 g', 52, 'g', 2000, 2000, 100], ['115 g', 115, 'g', 5000, 4500, 60]),
  p('p17', 'c-chips', 'Masala Peanuts', 'Crunchy Co', true, null, '5 months', ['200 g', 200, 'g', 6000, 5200, 40]),
  p('p18', 'c-chips', 'Aloo Bhujia', 'Desi Bites', true, null, '6 months', ['400 g', 400, 'g', 11000, 9500, 35]),
  p('p19', 'c-biscuits', 'Butter Cookies', 'Bake House', true, null, '9 months', ['250 g', 250, 'g', 9000, 7500, 30]),
  p('p20', 'c-biscuits', 'Digestive Biscuits', 'Bake House', true, null, '9 months', ['250 g', 250, 'g', 6500, 6000, 45]),
  p('p21', 'c-soft', 'Cola', 'Fizzup', true, null, '6 months', ['750 ml', 750, 'ml', 4000, 3800, 60], ['2.25 l', 2.25, 'l', 10000, 9000, 25]),
  p('p22', 'c-soft', 'Lemon Soda', 'Fizzup', true, null, '6 months', ['600 ml', 600, 'ml', 3500, 3500, 40]),
  p('p23', 'c-juices', 'Mixed Fruit Juice', 'Orchard', true, null, '9 months', ['1 l', 1, 'l', 13000, 11000, 30]),
  p('p24', 'c-juices', 'Coconut Water', 'Orchard', true, 'New', '6 months', ['200 ml', 200, 'ml', 5000, 4500, 50]),
  p('p25', 'c-atta-rice', 'Whole Wheat Atta', 'Golden Field', true, 'Bestseller', '3 months', ['5 kg', 5, 'kg', 32000, 26500, 30], ['10 kg', 10, 'kg', 62000, 51000, 15]),
  p('p26', 'c-atta-rice', 'Basmati Rice', 'Golden Field', true, null, '12 months', ['1 kg', 1, 'kg', 18000, 14500, 40]),
  p('p27', 'c-dal', 'Toor Dal', 'Golden Field', true, null, '9 months', ['1 kg', 1, 'kg', 19000, 16500, 35]),
  p('p28', 'c-dal', 'Moong Dal', 'Golden Field', true, null, '9 months', ['500 g', 500, 'g', 9000, 8200, 30]),
  p('p29', 'c-oil', 'Mustard Oil', 'Pure Press', true, null, '9 months', ['1 l', 1, 'l', 21000, 17900, 25]),
  p('p30', 'c-oil', 'Cow Ghee', 'Creamline', true, null, '9 months', ['500 ml', 500, 'ml', 36000, 32500, 20]),
  p('p31', 'c-cleaning', 'Dishwash Liquid', 'Sparkle', null, null, '24 months', ['500 ml', 500, 'ml', 11000, 9900, 30]),
  p('p32', 'c-cleaning', 'Floor Cleaner', 'Sparkle', null, null, '24 months', ['1 l', 1, 'l', 21500, 18900, 25]),
  p('p33', 'c-paper', 'Kitchen Towels', 'SoftLeaf', null, null, null, ['2 rolls', 2, 'pack', 18000, 14900, 20]),
  p('p34', 'c-paper', 'Aluminium Foil', 'SoftLeaf', null, null, null, ['9 m', 9, 'pack', 12000, 9900, 15]),
];

export function productImage(seed: ProductSeed): Image {
  const cat = categorySeeds.find((c) => c.subs.some((s) => s.id === seed.sub));
  return img(seed.name.split(' ')[0] ?? seed.name, cat?.bg ?? 'F6F5F9', cat?.fg ?? '6C2BD9');
}

export function parentCategoryOf(subId: string): string {
  return categorySeeds.find((c) => c.subs.some((s) => s.id === subId))?.id ?? subId;
}

export const bannerImages = [
  img('Fresh in 10 mins', '6C2BD9', 'C6F432'),
  img('Snack attack: up to 25% off', 'C6F432', '250E4B'),
  img('Monthly staples', '250E4B', 'C6F432'),
];

export const places = [
  { placeId: 'pl-1', title: 'Sector 18', subtitle: 'Noida, Uttar Pradesh', lat: 28.5708, lng: 77.3261, postalCode: '201301' },
  { placeId: 'pl-2', title: 'Connaught Place', subtitle: 'New Delhi, Delhi', lat: 28.6315, lng: 77.2167, postalCode: '110001' },
  { placeId: 'pl-3', title: 'Indiranagar', subtitle: 'Bengaluru, Karnataka', lat: 12.9784, lng: 77.6408, postalCode: '560038' },
  { placeId: 'pl-4', title: 'Bandra West', subtitle: 'Mumbai, Maharashtra', lat: 19.0596, lng: 72.8295, postalCode: '400050' },
  { placeId: 'pl-5', title: 'Salt Lake Sector V', subtitle: 'Kolkata, West Bengal', lat: 22.5726, lng: 88.4339, postalCode: '700091' },
  { placeId: 'pl-6', title: 'Gachibowli', subtitle: 'Hyderabad, Telangana', lat: 17.4401, lng: 78.3489, postalCode: '500032' },
];
