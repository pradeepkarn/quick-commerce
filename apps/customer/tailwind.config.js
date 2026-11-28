/** @type {import('tailwindcss').Config} */
module.exports = {
  // The app is light-only for now (app.config.ts userInterfaceStyle). 'class' stops NativeWind fighting the browser's dark mode.
  darkMode: 'class',
  content: ['./src/**/*.{ts,tsx}', '../../packages/ui/src/**/*.{ts,tsx}'],
  presets: [require('nativewind/preset'), require('@sprynt/brand/tailwind-preset')],
  plugins: [],
};
