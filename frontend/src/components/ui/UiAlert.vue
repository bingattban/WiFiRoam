<script setup lang="ts">
import { computed } from 'vue';
import type { SemanticTone } from '../../design/tokens';

const props = withDefaults(
  defineProps<{
    tone?: SemanticTone;
    title?: string;
    message: string;
    dismissible?: boolean;
    dismissLabel?: string;
  }>(),
  {
    tone: 'info',
    title: '',
    dismissible: false,
    dismissLabel: 'Dismiss',
  },
);

const emit = defineEmits<{
  dismiss: [];
}>();

const ariaRole = computed(() =>
  props.tone === 'danger' || props.tone === 'warning' ? 'alert' : 'status',
);

const toneClass = computed(() => {
  switch (props.tone) {
    case 'success':
      return 'border-emerald-200 bg-emerald-50 text-emerald-900';
    case 'warning':
      return 'border-amber-200 bg-amber-50 text-amber-900';
    case 'danger':
      return 'border-rose-200 bg-rose-50 text-rose-900';
    case 'neutral':
      return 'border-slate-200 bg-slate-50 text-slate-800';
    default:
      return 'border-sky-200 bg-sky-50 text-sky-900';
  }
});
</script>

<template>
  <div
    :role="ariaRole"
    :aria-live="ariaRole === 'alert' ? 'assertive' : 'polite'"
    class="flex items-start justify-between gap-3 rounded-lg border px-3.5 py-2.5 text-xs"
    :class="toneClass"
  >
    <div class="space-y-0.5">
      <p v-if="title" class="font-semibold">{{ title }}</p>
      <p class="font-medium">{{ message }}</p>
    </div>
    <button
      v-if="dismissible"
      type="button"
      :aria-label="dismissLabel"
      class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-md p-2 opacity-70 hover:opacity-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-current"
      @click="emit('dismiss')"
    >
      <span aria-hidden="true">✕</span>
    </button>
  </div>
</template>
