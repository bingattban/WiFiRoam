<script setup lang="ts">
import { computed } from 'vue';

export type BadgeTone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';

const props = withDefaults(
  defineProps<{
    label?: string;
    tone?: BadgeTone;
    variant?: BadgeTone;
  }>(),
  {
    label: '',
    tone: undefined,
    variant: 'neutral',
  },
);

const resolvedTone = computed<BadgeTone>(() => props.tone ?? props.variant);

const toneClasses: Record<BadgeTone, string> = {
  success: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  warning: 'bg-amber-50 text-amber-800 border-amber-200',
  danger: 'bg-rose-50 text-rose-800 border-rose-200',
  info: 'bg-sky-50 text-sky-800 border-sky-200',
  neutral: 'bg-slate-100 text-slate-700 border-slate-200',
};
</script>

<template>
  <span
    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold"
    :class="toneClasses[resolvedTone]"
  >
    <slot>{{ label }}</slot>
  </span>
</template>
