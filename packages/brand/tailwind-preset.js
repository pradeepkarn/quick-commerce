/**
 * Tailwind (NativeWind) preset shared by every Sprynt app: brand colours from brand.json plus type and radius scales.
 * Use in an app's tailwind.config.js: `presets: [require('nativewind/preset'), require('@sprynt/brand/tailwind-preset')]`.
 */
const brand = require('./brand.json');

/** @type {import('tailwindcss').Config} */
module.exports = {
  theme: {
    extend: {
      colors: {
        primary: brand.colors.primary,
        accent: brand.colors.accent,
        ink: brand.colors.ink,
        surface: brand.colors.surface,
        success: brand.colors.success,
        warning: brand.colors.warning,
        danger: brand.colors.danger,
        veg: brand.colors.veg,
        nonveg: brand.colors.nonveg,
      },
      fontSize: {
        // [size, lineHeight]
        '2xs': ['10px', '14px'],
        xs: ['12px', '16px'],
        sm: ['13px', '18px'],
        base: ['15px', '21px'],
        lg: ['17px', '24px'],
        xl: ['20px', '27px'],
        '2xl': ['24px', '31px'],
        '3xl': ['30px', '37px'],
      },
      borderRadius: {
        sm: '6px',
        DEFAULT: '10px',
        lg: '14px',
        xl: '20px',
      },
    },
  },
};
