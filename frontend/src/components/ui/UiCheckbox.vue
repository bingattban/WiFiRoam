<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    modelValue: boolean;
    id: string;
    label: string;
    hint?: string;
    error?: string | null;
    required?: boolean;
    disabled?: boolean;
  }>(),
  {
    hint: '',
    error: null,
    required: false,
    disabled: false,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: boolean];
}>();

const describedBy = computed(() => {
  const ids: string[] = [];
  if (props.hint) ids.push(`${props.id}-hint`);
  if (props.error) ids.push(`${props.id}-error`);
  return ids.length > 0 ? ids.join(' ') : undefined;
});

function onChange(event: Event) {
  emit('update:modelValue', (event.target as HTMLInputElement).checked);
}
</script>

<template>
  <div class="flex flex-col gap-1">
    <label
      :for="id"
      class="inline-flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-medium text-slate-800"
      :class="disabled ? 'cursor-not-allowed opacity-60' : ''"
    >
      <input
        :id="id"
        type="checkbox"
        :checked="modelValue"
        :required="required"
        :disabled="disabled"
        :aria-required="required ? 'true' : undefined"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="describedBy"
        class="h-5 w-5 rounded border-slate-300 text-wr-primary focus:ring-2 focus:ring-wr-primary focus:ring-offset-1"
        @change="onChange"
      />
      <span>
        {{ label }}
        <span v-if="required" aria-hidden="true" class="text-rose-700">*</span>
      </span>
    </label>
    <p v-if="hint" :id="`${id}-hint`" class="ps-7 text-xs text-slate-500">{{ hint }}</p>
    <p v-if="error" :id="`${id}-error`" role="alert" class="ps-7 text-xs font-medium text-rose-700">
      {{ error }}
    </p>
  </div>
</template>
