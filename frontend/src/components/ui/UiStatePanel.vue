<script setup lang="ts">
import UiButton from './UiButton.vue';

withDefaults(
  defineProps<{
    state: 'loading' | 'empty' | 'error' | 'success';
    title: string;
    description?: string;
    actionLabel?: string;
  }>(),
  {
    description: '',
    actionLabel: '',
  },
);

const emit = defineEmits<{
  action: [];
}>();
</script>

<template>
  <div
    :role="state === 'error' ? 'alert' : 'status'"
    :aria-live="state === 'error' ? 'assertive' : 'polite'"
    class="rounded-xl border px-4 py-6 text-center"
    :class="
      state === 'error'
        ? 'border-rose-200 bg-rose-50/70'
        : state === 'success'
          ? 'border-emerald-200 bg-emerald-50/70'
          : 'border-slate-200 bg-slate-50/70'
    "
  >
    <div v-if="state === 'loading'" class="mb-2 flex justify-center">
      <span
        aria-hidden="true"
        class="inline-block h-5 w-5 animate-spin rounded-full border-2 border-wr-primary border-t-transparent"
      />
    </div>
    <p
      class="text-sm font-semibold"
      :class="
        state === 'error'
          ? 'text-rose-900'
          : state === 'success'
            ? 'text-emerald-900'
            : 'text-slate-800'
      "
    >
      {{ title }}
    </p>
    <p
      v-if="description"
      class="mt-1 text-xs"
      :class="
        state === 'error'
          ? 'text-rose-700'
          : state === 'success'
            ? 'text-emerald-800'
            : 'text-slate-500'
      "
    >
      {{ description }}
    </p>
    <div v-if="actionLabel" class="mt-3 flex justify-center">
      <UiButton
        :variant="state === 'error' ? 'danger' : 'secondary'"
        size="sm"
        @click="emit('action')"
      >
        {{ actionLabel }}
      </UiButton>
    </div>
  </div>
</template>
