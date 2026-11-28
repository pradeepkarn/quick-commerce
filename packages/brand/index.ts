import brandJson from './brand.json';

/** The brand, from `brand.json` (the only place the name, app ids and colours are set). */
export const brand = brandJson;

export type Brand = typeof brandJson;
export type AppKey = keyof Brand['apps'];
export const colors = brandJson.colors;
