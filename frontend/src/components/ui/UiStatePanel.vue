<script setup lang="ts">
import {
  AlertTriangle,
  CheckCircle2,
  Inbox,
  Lock,
  WifiOff,
  XCircle,
} from 'lucide-vue-next';
import UiButton from './UiButton.vue';

export type OperationalPanelState =
  | 'loading'
  | 'empty'
  | 'error'
  | 'success'
  | 'warning'
  | 'offline'
  | 'unauthorized';

withDefaults(
  defineProps<{
    state: OperationalPanelState;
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
    :role="state === 'error' || state === 'unauthorized' ? 'alert' : 'status'"
    :aria-live="state === 'error' || state === 'unauthorized' ? 'assertive' : 'polite'"
    class="rounded-xl border px-4 py-6 text-center"
    :class="
      state === 'error' || state === 'unauthorized'
        ? 'border-rose-200 bg-rose-50/70'
        : state === 'warning' || state === 'offline'
          ? 'border-amber-200 bg-amber-50/70'
          : state === 'success'
            ? 'border-emerald-200 bg-emerald-50/70'
            : 'border-slate-200 bg-slate-50/70'
    "
  >
    <div class="mb-2 flex justify-center" aria-hidden="true">
      <span
        v-if="state === 'loading'"
        class="inline-block h-5 w-5 animate-spin rounded-full border-2 border-wr-primary border-t-transparent"
      />
      <CheckCircle2 v-else-if="state === 'success'" class="h-5 w-5 text-emerald-700" />
      <XCircle v-else-if="state === 'error'" class="h-5 w-5 text-rose-700" />
      <Lock v-else-if="state === 'unauthorized'" class="h-5 w-5 text-rose-700" />
      <AlertTriangle v-else-if="state === 'warning'" class="h-5 w-5 text-amber-700" />
      <WifiOff v-else-if="state === 'offline'" class="h-5 w-5 text-amber-700" />
      <Inbox v-else class="h-5 w-5 text-slate-500" />
    </div>
    <p
      class="text-sm font-semibold"
      :class="
        state === 'error' || state === 'unauthorized'
          ? 'text-rose-900'
          : state === 'warning' || state === 'offline'
            ? 'text-amber-900'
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
        state === 'error' || state === 'unauthorized'
          ? 'text-rose-700'
          : state === 'warning' || state === 'offline'
            ? 'text-amber-800'
            : state === 'success'
              ? 'text-emerald-800'
              : 'text-slate-500'
      "
    >
      {{ description }}
    </p>
    <div v-if="actionLabel" class="mt-3 flex justify-center">
      <UiButton
        :variant="state === 'error' || state === 'unauthorized' ? 'danger' : 'secondary'"
        size="sm"
        @click="emit('action')"
      >
        {{ actionLabel }}
      </UiButton>
    </div>
  </div>
</template>
