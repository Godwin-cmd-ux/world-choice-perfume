/**
 * The only screens allowed to show an update modal.
 *
 * World Choice Perfume's public area is a six-tab group
 * (app/(tabs)/_layout.tsx). These four are the ones an update gate is mounted
 * on — the customer's primary browsing screens. The shared logic
 * (lib/update/store.ts) may run anywhere, but presentation is restricted to
 * these routes, and a mandatory update detected on any other route sends the
 * customer to the home screen instead of showing a modal there.
 *
 * Changing this list is the only edit needed to move the gate to another set
 * of screens: the gate component, the mandatory redirect and the docs all read
 * it from here.
 */
import { useSegments } from 'expo-router';

export interface AuthorizedUpdateRoute {
  /** Route path, as expo-router expects it. */
  path: string;
  /** Leaf segment inside the (tabs) group ('' for the index screen). */
  segment: string;
  label: string;
}

export const UPDATE_AUTHORIZED_ROUTES: readonly AuthorizedUpdateRoute[] = [
  { path: '/(tabs)', segment: '', label: 'Home' },
  { path: '/(tabs)/shop', segment: 'shop', label: 'Shop' },
  { path: '/(tabs)/track', segment: 'track', label: 'Track Orders' },
  { path: '/(tabs)/news', segment: 'news', label: 'News' },
] as const;

/** Where a mandatory update sends a customer found on an unauthorized route. */
export const UPDATE_HOME_ROUTE = '/(tabs)';

const AUTHORIZED_SEGMENTS = new Set(UPDATE_AUTHORIZED_ROUTES.map((route) => route.segment));

/** True when the active route may present the update modal. */
export function isAuthorizedUpdateRoute(segments: readonly string[]): boolean {
  if (segments[0] !== '(tabs)') return false;

  const leaf = segments[1] ?? '';
  // The index screen is addressed as either nothing or an explicit "index".
  if (leaf === 'index') return AUTHORIZED_SEGMENTS.has('');

  return AUTHORIZED_SEGMENTS.has(leaf);
}

/** Hook wrapper: is the screen currently on top one of the four? */
export function useIsAuthorizedUpdateRoute(): boolean {
  return isAuthorizedUpdateRoute(useSegments());
}
