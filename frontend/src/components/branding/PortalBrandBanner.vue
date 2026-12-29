<script setup lang="ts">
import { computed, ref } from 'vue';
import { useThemeMode } from '../../composables/useThemeMode';
import {
  BRANDING_ASSETS,
  resolveScreenBackground,
  resolveThemeLogoUrl,
  type BrandingScreenId,
} from '../../config/brandingAssets';
import type { Locale } from '../../i18n/messages';

const props = withDefaults(
  defineProps<{
    title: string;
    subtitle?: string;
    eyebrow?: string;
    locale?: Locale;
    testId?: string;
    screen?: BrandingScreenId;
    eager?: boolean;
  }>(),
  {
    subtitle: '',
    eyebrow: '',
    locale: 'ar',
    testId: 'portal-brand-banner',
    screen: 'partner_dashboard',
    eager: false,
  },
);

const { themeMode, isNightMode } = useThemeMode();
const logoFallbackActive = ref(false);

const bgResolution = computed(() => resolveScreenBackground(props.screen, themeMode.value));
const logoUrl = computed(() =>
  logoFallbackActive.value ? BRANDING_ASSETS.logoFallback : resolveThemeLogoUrl(themeMode.value),
);

function handleLogoError() {
  logoFallbackActive.value = true;
}
</script>

<template>
  <div
    :data-testid="testId"
    :data-screen-policy="bgResolution.mode"
    class="relative overflow-hidden rounded-2xl border border-slate-200 p-5 shadow-sm"
    :class="!bgResolution.allowPhoto ? (isNightMode ? 'bg-slate-900' : 'bg-white') : ''"
  >
    <picture v-if="bgResolution.allowPhoto && bgResolution.desktopUrl">
      <source
        v-if="bgResolution.mobileUrl"
        media="(max-width: 767px)"
        :srcset="bgResolution.mobileUrl"
        type="image/webp"
      />
      <img
        :src="bgResolution.desktopUrl"
        :alt="locale === 'ar' ? 'خلفية تجوال واي فاي' : 'Wi-Fi Roam backdrop'"
        :loading="eager ? 'eager' : 'lazy'"
        decoding="async"
        class="pointer-events-none absolute inset-0 h-full w-full object-cover"
        :style="{ objectPosition: bgResolution.focalPoint }"
      />
    </picture>
    <div
      v-if="bgResolution.allowPhoto && bgResolution.overlayRequired"
      class="pointer-events-none absolute inset-0"
      :class="
        isNightMode
          ? 'bg-gradient-to-t from-slate-950/92 via-slate-950/80 to-slate-900/60'
          : 'bg-gradient-to-t from-white/95 via-white/88 to-teal-50/65'
      "
    />
    <div class="relative z-10 flex flex-wrap items-center justify-between gap-3">
      <div class="flex min-w-0 items-center gap-3">
        <div
          class="wr-logo-frame hidden h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-teal-200 p-1 shadow-xs sm:flex"
        >
          <img
            :src="logoUrl"
            :alt="locale === 'ar' ? 'شعار تجوال واي فاي' : 'Wi-Fi Roam Logo'"
            width="48"
            height="48"
            class="h-full w-full object-contain"
            @error="handleLogoError"
          />
        </div>
        <div class="min-w-0">
          <div
            v-if="eyebrow"
            class="mb-1 text-xs font-semibold"
            :class="isNightMode ? 'text-teal-300' : 'text-teal-700'"
          >
            {{ eyebrow }}
          </div>
          <h1
            class="text-xl font-bold sm:text-2xl"
            :class="isNightMode ? 'text-white' : 'text-slate-900'"
          >
            {{ title }}
          </h1>
          <p
            v-if="subtitle"
            class="mt-1 text-sm"
            :class="isNightMode ? 'text-slate-200' : 'text-slate-600'"
          >
            {{ subtitle }}
          </p>
        </div>
      </div>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
        <slot name="actions" />
      </div>
    </div>
  </div>
</template>
