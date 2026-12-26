<script setup lang="ts">
import { computed } from 'vue';

export type ButtonVariant =
  | 'primary'
  | 'secondary'
  | 'outline'
  | 'text'
  | 'ghost'
  | 'danger'
  | 'icon';
export type ButtonSize = 'sm' | 'md' | 'lg';

const props = withDefaults(
  defineProps<{
    type?: 'button' | 'submit' | 'reset';
    variant?: ButtonVariant;
    size?: ButtonSize;
    loading?: boolean;
    disabled?: boolean;
    block?: boolean;
    ariaLabel?: string;
  }>(),
  {
    type: 'button',
    variant: 'primary',
    size: 'md',
    loading: false,
    disabled: false,
    block: false,
    ariaLabel: undefined,
  },
);

const isDisabled = computed(() => props.disabled || props.loading);

const variantClass = computed(() => {
  switch (props.variant) {
    case 'secondary':
      return 'border border-slate-300 bg-white text-slate-800 hover:bg-slate-50 active:bg-slate-100 focus-visible:ring-slate-400';
    case 'outline':
      return 'border border-wr-primary bg-transparent text-wr-primary hover:bg-wr-primary-soft active:bg-teal-100 focus-visible:ring-teal-600';
    case 'text':
    case 'ghost':
      return 'bg-transparent text-slate-700 hover:bg-slate-100 active:bg-slate-200 focus-visible:ring-slate-400';
    case 'icon':
      return 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100 active:bg-slate-200 focus-visible:ring-teal-600 min-w-11 px-0';
    case 'danger':
      return 'bg-rose-700 text-white hover:bg-rose-800 active:bg-rose-900 focus-visible:ring-rose-500';
    default:
      return 'bg-wr-primary text-white hover:bg-wr-primary-hover active:bg-teal-900 focus-visible:ring-teal-600';
  }
});

const sizeClass = computed(() => {
  if (props.variant === 'icon') {
    return 'h-11 w-11 p-2';
  }
  switch (props.size) {
    case 'sm':
      return 'px-3 py-1.5 text-xs';
    case 'lg':
      return 'px-5 py-3 text-sm';
    default:
      return 'px-4 py-2.5 text-sm';
  }
});
</script>

<template>
  <button
    :type="type"
    :disabled="isDisabled"
    :aria-busy="loading ? 'true' : undefined"
    :aria-label="ariaLabel"
    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg font-semibold transition-colors duration-state-change focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
    :class="[variantClass, sizeClass, block ? 'w-full' : '']"
  >
    <span
      v-if="loading"
      aria-hidden="true"
      class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent"
    />
    <slot />
  </button>
</template>
