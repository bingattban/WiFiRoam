<script setup lang="ts">
import { Languages, Wifi } from 'lucide-vue-next';

withDefaults(
  defineProps<{
    brand: string;
    subtitle: string;
    toggleLocaleLabel: string;
    dir: 'rtl' | 'ltr';
    skipToContentLabel?: string;
  }>(),
  {
    skipToContentLabel: 'Skip to main content',
  },
);

const emit = defineEmits<{
  (e: 'toggle-locale'): void;
}>();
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

    <header class="border-b border-slate-200 bg-white">
      <div
        class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-3.5 sm:px-6 lg:px-8"
      >
        <div class="flex min-w-0 items-center gap-3">
          <div
            aria-hidden="true"
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-wr-primary text-white shadow-sm"
          >
            <Wifi class="h-5 w-5" />
          </div>
          <div class="min-w-0">
            <h1 class="truncate text-lg font-bold text-slate-900 sm:text-xl">{{ brand }}</h1>
            <p class="truncate text-xs text-slate-600">{{ subtitle }}</p>
          </div>
        </div>

        <button
          type="button"
          data-testid="locale-toggle"
          class="wr-no-print inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
          @click="emit('toggle-locale')"
        >
          <Languages class="h-4 w-4 text-wr-primary" aria-hidden="true" />
          <span>{{ toggleLocaleLabel }}</span>
        </button>
      </div>
    </header>

    <main
      id="main-content"
      tabindex="-1"
      class="mx-auto max-w-6xl space-y-5 px-4 py-5 focus:outline-none sm:px-6 sm:py-6 lg:px-8"
    >
      <slot />
    </main>
  </div>
</template>
