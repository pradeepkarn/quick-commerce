const brand = require('@sprynt/brand/brand.json');

const SHADES = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', 'DEFAULT'];

function cssVarScale(name) {
  return Object.fromEntries(SHADES.map((shade) => [shade, `var(--color-${name}-${shade})`]));
}

/** @type {import('tailwindcss').Config} */
module.exports = {
  // The app is light-only for now (app.config.ts userInterfaceStyle). 'class' stops NativeWind fighting the browser's dark mode.
  darkMode: 'class',
  content: ['./src/**/*.{ts,tsx}', '../../packages/ui/src/**/*.{ts,tsx}'],
  presets: [require('nativewind/preset'), require('@sprynt/brand/tailwind-preset')],
  theme: {
    extend: {
      colors: {
        ...brand.colors,
        primary: cssVarScale('primary'),
        accent: cssVarScale('accent'),
      },
    },
  },
  plugins: [],
};
