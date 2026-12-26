<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    modelValue: string;
    id: string;
    label: string;
    type?: 'text' | 'password' | 'email' | 'number' | 'search' | 'date' | 'tel';
    placeholder?: string;
    hint?: string;
    error?: string | null;
    required?: boolean;
    disabled?: boolean;
    minlength?: number;
    autocomplete?: string;
    hideLabel?: boolean;
    dir?: 'ltr' | 'rtl' | 'auto';
  }>(),
  {
    type: 'text',
    placeholder: '',
    hint: '',
    error: null,
    required: false,
    disabled: false,
    minlength: undefined,
    autocomplete: 'off',
    hideLabel: false,
    dir: 'auto',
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

function onInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}
</script>

<template>
  <div class="flex flex-col gap-1">
    <label :for="id" :class="hideLabel ? 'sr-only' : 'text-xs font-semibold text-slate-700'">
      {{ label }}
      <span v-if="required && !hideLabel" aria-hidden="true" class="text-rose-700">*</span>
    </label>
    <input
      :id="id"
      :type="type"
      :value="modelValue"
      :placeholder="placeholder"
      :required="required"
      :disabled="disabled"
      :minlength="minlength"
      :autocomplete="autocomplete"
      :dir="dir"
      :aria-required="required ? 'true' : undefined"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
      class="w-full rounded-lg border px-3.5 py-2.5 text-sm text-slate-900 transition placeholder:text-slate-500 focus:outline-none focus:ring-2 disabled:cursor-not-allowed disabled:bg-slate-100"
      :class="
        error
          ? 'border-rose-500 focus:border-rose-600 focus:ring-rose-200'
          : 'border-slate-300 focus:border-wr-primary focus:ring-teal-100'
      "
      @input="onInput"
    />
    <p v-if="hint && !error" :id="`${id}-hint`" class="text-xs text-slate-600">
      {{ hint }}
    </p>
    <p v-if="error" :id="`${id}-error`" role="alert" class="text-xs font-medium text-rose-700">
      {{ error }}
    </p>
  </div>
</template>
