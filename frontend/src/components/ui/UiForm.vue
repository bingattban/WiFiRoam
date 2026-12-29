<script setup lang="ts">
withDefaults(
  defineProps<{
    disabled?: boolean;
    errorSummary?: string | null;
  }>(),
  {
    disabled: false,
    errorSummary: null,
  },
);

const emit = defineEmits<{
  submit: [];
}>();
</script>

<template>
  <form class="space-y-4" novalidate @submit.prevent="emit('submit')">
    <div
      v-if="errorSummary"
      role="alert"
      class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-800"
    >
      {{ errorSummary }}
    </div>
    <fieldset :disabled="disabled" class="space-y-4">
      <slot />
    </fieldset>
  </form>
</template>
