import '@/global.css';

import { Platform } from 'react-native';

export const Brand = {
  maroon: '#5B1725',
  maroonDeep: '#3E0E19',
  saffron: '#E7A01B',
  saffronSoft: '#F9E7B7',
  cream: '#FBF6ED',
  paper: '#FFFDFC',
  ink: '#352B28',
  muted: '#756863',
  line: '#E7DACA',
  success: '#2F6D52',
  warning: '#8A5A00',
  white: '#FFFFFF',
} as const;

export const Colors = {
  light: {
    text: Brand.ink,
    background: Brand.cream,
    backgroundElement: Brand.paper,
    backgroundSelected: Brand.saffronSoft,
    textSecondary: Brand.muted,
  },
  dark: {
    text: Brand.ink,
    background: Brand.cream,
    backgroundElement: Brand.paper,
    backgroundSelected: Brand.saffronSoft,
    textSecondary: Brand.muted,
  },
} as const;

export type ThemeColor = keyof typeof Colors.light & keyof typeof Colors.dark;

export const Fonts = Platform.select({
  ios: {
    sans: 'system-ui',
    serif: 'ui-serif',
    rounded: 'ui-rounded',
    mono: 'ui-monospace',
  },
  default: {
    sans: 'normal',
    serif: 'serif',
    rounded: 'normal',
    mono: 'monospace',
  },
  web: {
    sans: 'var(--font-display)',
    serif: 'var(--font-serif)',
    rounded: 'var(--font-rounded)',
    mono: 'var(--font-mono)',
  },
});

export const Spacing = {
  half: 2,
  one: 4,
  two: 8,
  three: 12,
  four: 16,
  five: 20,
  six: 24,
  seven: 32,
  eight: 40,
  nine: 56,
} as const;

export const Radius = {
  small: 10,
  medium: 16,
  large: 24,
  pill: 999,
} as const;

export const BottomTabInset = Platform.select({ ios: 68, android: 76, web: 72 }) ?? 72;
export const MaxContentWidth = 760;
