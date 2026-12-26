<script setup lang="ts">
import { computed, ref } from 'vue';
import { Languages, Monitor, Moon, Sun } from 'lucide-vue-next';
import {
  BRANDING_ASSETS,
  resolveThemeLogoUrl,
  type ThemeMode,
} from '../../config/brandingAssets';
import type { ThemePreference } from '../../composables/useThemeMode';

const props = withDefaults(
  defineProps<{
    brand: string;
    subtitle: string;
    toggleLocaleLabel: string;
    dir: 'rtl' | 'ltr';
    skipToContentLabel?: string;
    workspace?: boolean;
    themeMode?: ThemeMode;
    themePreference?: ThemePreference;
    toggleThemeLabel?: string;
  }>(),
  {
    skipToContentLabel: 'Skip to main content',
    workspace: false,
    themeMode: 'day',
    themePreference: undefined,
    toggleThemeLabel: '',
  },
);

const emit = defineEmits<{
  (e: 'toggle-locale'): void;
  (e: 'toggle-theme'): void;
  (e: 'cycle-theme'): void;
}>();

const logoFallback = ref(false);
const logoSrc = computed(() =>
  logoFallback.value ? BRANDING_ASSETS.logoFallback : resolveThemeLogoUrl(props.themeMode),
);

const effectivePref = computed<ThemePreference>(() => {
  if (props.themePreference) return props.themePreference;
  return props.themeMode === 'night' ? 'dark' : 'light';
});

const themeButtonText = computed(() => {
  if (props.toggleThemeLabel) return props.toggleThemeLabel;
  if (props.dir === 'rtl') {
    if (effectivePref.value === 'system') return 'النظام';
    return effectivePref.value === 'dark' ? 'ليلي' : 'نهاري';
  }
  if (effectivePref.value === 'system') return 'System';
  return effectivePref.value === 'dark' ? 'Dark' : 'Light';
});

const themeAriaLabel = computed(() => {
  if (props.toggleThemeLabel) return props.toggleThemeLabel;
  if (props.dir === 'rtl') {
    return `تغيير مظهر الواجهة (الحالي: ${themeButtonText.value})`;
  }
  return `Change appearance mode (current: ${themeButtonText.value})`;
});

function onThemeClick() {
  if (props.themePreference !== undefined) {
    emit('cycle-theme');
  } else {
    emit('toggle-theme');
  }
}
</script>

<template>
  <div :dir="dir" class="min-h-screen bg-slate-50 text-slate-900">
    <a
      href="#main-content"
      data-testid="skip-to-content"
      class="wr-no-print sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-wr-primary focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-white focus:shadow-lg focus:outline-none focus:ring-2 focus:ring-white"
    >
      {{ skipToContentLabel }}
    </a>

    <header class="sticky top-0 z-30 border-b border-slate-200 bg-white">
      <div
        class="mx-auto flex min-h-16 flex-wrap items-center justify-between gap-3 px-4 py-2 sm:px-6"
        :class="workspace ? 'max-w-[100rem]' : 'max-w-6xl'"
      >
        <div class="flex min-w-0 items-center gap-3">
          <div
            class="wr-logo-frame flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-slate-200 p-0.5 shadow-sm"
          >
            <img
              :src="logoSrc"
              :alt="brand"
              width="44"
              height="44"
              data-testid="brand-logo"
              class="h-full w-full object-contain"
              @error="logoFallback = true"
            />
          </div>
          <div class="min-w-0">
            <h1 class="truncate text-base font-semibold text-slate-900 sm:text-lg">{{ brand }}</h1>
            <p class="truncate text-xs text-slate-600">{{ subtitle }}</p>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2">
          <slot name="header-actions" />
          <button
            type="button"
            data-testid="theme-toggle"
            :data-theme-pref="effectivePref"
            :aria-label="themeAriaLabel"
            class="wr-no-print inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
            @click="onThemeClick"
          >
            <Monitor
              v-if="effectivePref === 'system'"
              class="h-4 w-4 text-wr-primary"
              aria-hidden="true"
            />
            <Sun
              v-else-if="effectivePref === 'dark'"
              class="h-4 w-4 text-amber-400"
              aria-hidden="true"
            />
            <Moon v-else class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span class="hidden sm:inline">{{ themeButtonText }}</span>
          </button>
          <button
            type="button"
            data-testid="locale-toggle"
            class="wr-no-print inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
            @click="emit('toggle-locale')"
          >
            <Languages class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ toggleLocaleLabel }}</span>
          </button>
        </div>
      </div>
    </header>

    <main
      id="main-content"
      tabindex="-1"
      class="mx-auto px-4 py-6 focus:outline-none sm:px-6"
      :class="workspace ? 'max-w-[100rem]' : 'max-w-6xl'"
    >
      <slot />
    </main>
  </div>
</template>
