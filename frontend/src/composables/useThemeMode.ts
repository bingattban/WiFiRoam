import { computed, ref } from 'vue';
import { resolveThemeBackgroundUrl, type ThemeMode } from '../config/brandingAssets';

export type ThemePreference = 'light' | 'dark' | 'system';

const THEME_PREF_STORAGE_KEY = 'wifiroam_theme_preference';
const LEGACY_THEME_STORAGE_KEY = 'wifiroam_theme_mode';

function detectSystemDark(): boolean {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
    return false;
  }
  try {
    return window.matchMedia('(prefers-color-scheme: dark)').matches;
  } catch {
    return false;
  }
}

function readInitialPreference(): ThemePreference {
  if (typeof window === 'undefined') return 'light';
  try {
    const saved = window.localStorage?.getItem(THEME_PREF_STORAGE_KEY);
    if (saved === 'light' || saved === 'dark' || saved === 'system') {
      return saved;
    }
    if (saved != null) return 'system';
    const legacy = window.localStorage?.getItem(LEGACY_THEME_STORAGE_KEY);
    if (legacy === 'night') return 'dark';
    if (legacy === 'day') return 'light';
  } catch {
    // Safely ignore storage access errors in restricted/private browsing contexts.
  }
  return 'system';
}

const themePreference = ref<ThemePreference>(readInitialPreference());
const systemPrefersDark = ref<boolean>(detectSystemDark());

const resolvedThemeMode = computed<ThemeMode>(() => {
  if (themePreference.value === 'system') {
    return systemPrefersDark.value ? 'night' : 'day';
  }
  return themePreference.value === 'dark' ? 'night' : 'day';
});

function applyThemeToDocument(mode: ThemeMode, pref: ThemePreference) {
  if (typeof document === 'undefined') return;
  const root = document.documentElement;
  root.setAttribute('data-theme', mode);
  root.setAttribute('data-theme-preference', pref);
  if (mode === 'night') {
    root.classList.add('dark');
  } else {
    root.classList.remove('dark');
  }
}

function persistPreference(pref: ThemePreference, mode: ThemeMode) {
  if (typeof window === 'undefined') return;
  try {
    window.localStorage?.setItem(THEME_PREF_STORAGE_KEY, pref);
    window.localStorage?.setItem(LEGACY_THEME_STORAGE_KEY, mode);
  } catch {
    // Safely ignore storage quota or private mode errors.
  }
}

let mediaQueryBound = false;
function bindSystemMediaQueryListener() {
  if (mediaQueryBound || typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
    return;
  }
  try {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = (event: MediaQueryListEvent | MediaQueryList) => {
      systemPrefersDark.value = Boolean(event.matches);
      if (themePreference.value === 'system') {
        applyThemeToDocument(resolvedThemeMode.value, 'system');
      }
    };
    if (typeof mq.addEventListener === 'function') {
      mq.addEventListener('change', onChange);
    } else if (typeof mq.addListener === 'function') {
      mq.addListener(onChange);
    }
    mediaQueryBound = true;
  } catch {
    // Ignore unsupported matchMedia implementations.
  }
}

applyThemeToDocument(resolvedThemeMode.value, themePreference.value);
bindSystemMediaQueryListener();

export function useThemeMode() {
  const isNightMode = computed(() => resolvedThemeMode.value === 'night');
  const isDarkMode = isNightMode;
  const themeBackgroundUrl = computed(() => resolveThemeBackgroundUrl(resolvedThemeMode.value));

  function setThemePreference(pref: ThemePreference) {
    const normalized: ThemePreference =
      pref === 'light' || pref === 'dark' || pref === 'system' ? pref : 'system';
    themePreference.value = normalized;
    systemPrefersDark.value = detectSystemDark();
    applyThemeToDocument(resolvedThemeMode.value, normalized);
    persistPreference(normalized, resolvedThemeMode.value);
  }

  function setThemeMode(mode: ThemeMode) {
    setThemePreference(mode === 'night' ? 'dark' : 'light');
  }

  function cycleThemePreference() {
    const order: ThemePreference[] = ['light', 'dark', 'system'];
    const idx = order.indexOf(themePreference.value);
    setThemePreference(order[(idx + 1) % order.length]);
  }

  function toggleThemeMode() {
    setThemePreference(resolvedThemeMode.value === 'day' ? 'dark' : 'light');
  }

  function syncFromStorage() {
    themePreference.value = readInitialPreference();
    systemPrefersDark.value = detectSystemDark();
    applyThemeToDocument(resolvedThemeMode.value, themePreference.value);
  }

  return {
    themePreference,
    themeMode: resolvedThemeMode,
    isNightMode,
    isDarkMode,
    themeBackgroundUrl,
    setThemePreference,
    setThemeMode,
    cycleThemePreference,
    toggleThemeMode,
    syncFromStorage,
  };
}
