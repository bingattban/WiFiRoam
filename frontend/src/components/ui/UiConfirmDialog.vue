<script setup lang="ts">
import UiButton from './UiButton.vue';
import UiDialog from './UiDialog.vue';

withDefaults(
  defineProps<{
    open: boolean;
    title: string;
    message: string;
    confirmLabel: string;
    cancelLabel: string;
    tone?: 'primary' | 'danger';
    loading?: boolean;
    error?: string | null;
  }>(),
  {
    tone: 'primary',
    loading: false,
    error: null,
  },
);

const emit = defineEmits<{
  confirm: [];
  cancel: [];
}>();
</script>

<template>
  <UiDialog
    :open="open"
    :title="title"
    :disable-close="loading"
    :close-label="cancelLabel"
    @close="emit('cancel')"
  >
    <p class="text-sm text-slate-700">{{ message }}</p>
    <p
      v-if="error"
      role="alert"
      class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
    >
      {{ error }}
    </p>

    <template #footer>
      <UiButton variant="secondary" :disabled="loading" @click="emit('cancel')">
        {{ cancelLabel }}
      </UiButton>
      <UiButton :variant="tone" :loading="loading" @click="emit('confirm')">
        {{ confirmLabel }}
      </UiButton>
    </template>
  </UiDialog>
</template>
