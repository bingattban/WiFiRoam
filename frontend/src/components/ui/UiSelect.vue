<script setup lang="ts">
import { computed } from 'vue';

export interface SelectOption {
  value: string;
  label: string;
  disabled?: boolean;
}

const props = withDefaults(
  defineProps<{
    modelValue: string;
    id: string;
    label: string;
    options: SelectOption[];
    placeholder?: string;
    hint?: string;
    error?: string | null;
    disabled?: boolean;
    hideLabel?: boolean;
  }>(),
  {
    placeholder: '',
    hint: '',
    error: null,
    disabled: false,
    hideLabel: false,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
}>();

const describedBy = computed(() => {
  const ids: string[] = [];
  if (props.hint) ids.push(`${props.id}-hint`);
  if (props.error) ids.push(`${props.id}-error`);
  return ids.length > 0 ? ids.join(' ') : undefined;
});

function onChange(event: Event) {
  emit('update:modelValue', (event.target as HTMLSelectElement).value);
}
</script>

<template>
  <div class="flex flex-col gap-1">
    <label :for="id" :class="hideLabel ? 'sr-only' : 'text-xs font-semibold text-slate-700'">
      {{ label }}
    </label>
    <select
      :id="id"
      :value="modelValue"
      :disabled="disabled"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
      class="w-full rounded-lg border bg-white px-3 py-2.5 text-sm text-slate-900 transition focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:bg-slate-100"
      :class="
        error
          ? 'border-rose-400 focus:border-rose-500 focus-visible:ring-rose-200'
          : 'border-slate-300 focus:border-wr-primary focus-visible:ring-teal-100'
      "
      @change="onChange"
    >
      <option v-if="placeholder" value="">{{ placeholder }}</option>
      <option v-for="opt in options" :key="opt.value" :value="opt.value" :disabled="opt.disabled">
        {{ opt.label }}
      </option>
    </select>
    <p v-if="hint && !error" :id="`${id}-hint`" class="text-xs text-slate-500">
      {{ hint }}
    </p>
    <p v-if="error" :id="`${id}-error`" role="alert" class="text-xs font-medium text-rose-700">
      {{ error }}
    </p>
  </div>
</template>
