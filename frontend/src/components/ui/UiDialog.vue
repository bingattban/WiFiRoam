<script setup lang="ts">
import { X } from 'lucide-vue-next';
import { nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue';

const props = withDefaults(
  defineProps<{
    open: boolean;
    title: string;
    description?: string;
    closeLabel?: string;
    disableClose?: boolean;
  }>(),
  {
    description: '',
    closeLabel: 'Close',
    disableClose: false,
  },
);

const emit = defineEmits<{
  close: [];
}>();

const dialogUid = useId();
const titleId = `wr-dialog-title-${dialogUid}`;
const descriptionId = `wr-dialog-desc-${dialogUid}`;

const dialogRef = ref<HTMLElement | null>(null);
let previouslyFocused: HTMLElement | null = null;

function getFocusableElements(container: HTMLElement): HTMLElement[] {
  const selector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
  ].join(',');
  return Array.from(container.querySelectorAll<HTMLElement>(selector));
}

function focusDialog() {
  const panel = dialogRef.value;
  if (!panel) return;
  const focusables = getFocusableElements(panel);
  if (focusables.length > 0) {
    focusables[0].focus();
  } else {
    panel.focus();
  }
}

function restoreFocus() {
  if (previouslyFocused && typeof previouslyFocused.focus === 'function') {
    previouslyFocused.focus();
  }
  previouslyFocused = null;
}

function handleKeydown(event: KeyboardEvent) {
  if (!props.open) return;

  if (event.key === 'Escape' && !props.disableClose) {
    event.preventDefault();
    emit('close');
    return;
  }

  if (event.key === 'Tab' && dialogRef.value) {
    const focusables = getFocusableElements(dialogRef.value);
    if (focusables.length === 0) {
      event.preventDefault();
      return;
    }
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement as HTMLElement | null;

    if (event.shiftKey && (active === first || !dialogRef.value.contains(active))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && (active === last || !dialogRef.value.contains(active))) {
      event.preventDefault();
      first.focus();
    }
  }
}

watch(
  () => props.open,
  async (isOpen, wasOpen) => {
    if (typeof document === 'undefined') return;
    if (isOpen && !wasOpen) {
      previouslyFocused = document.activeElement as HTMLElement | null;
      await nextTick();
      focusDialog();
    } else if (!isOpen && wasOpen) {
      await nextTick();
      restoreFocus();
    }
  },
);

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('keydown', handleKeydown);
  }
  if (props.open && typeof document !== 'undefined') {
    previouslyFocused = document.activeElement as HTMLElement | null;
    void nextTick().then(() => focusDialog());
  }
});

onUnmounted(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', handleKeydown);
  }
  restoreFocus();
});
</script>

<template>
  <div
    v-if="open"
    class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-xs"
    @click.self="!disableClose && emit('close')"
  >
    <div
      ref="dialogRef"
      role="dialog"
      aria-modal="true"
      tabindex="-1"
      :aria-labelledby="titleId"
      :aria-describedby="description ? descriptionId : undefined"
      class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-5 shadow-xl focus:outline-none"
    >
      <div class="flex items-start justify-between gap-3">
        <div>
          <h2 :id="titleId" class="text-base font-bold text-slate-900">{{ title }}</h2>
          <p v-if="description" :id="descriptionId" class="mt-1 text-xs text-slate-600">
            {{ description }}
          </p>
        </div>
        <button
          v-if="!disableClose"
          type="button"
          :aria-label="closeLabel"
          class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md p-2 text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
          @click="emit('close')"
        >
          <X class="h-4 w-4" aria-hidden="true" />
        </button>
      </div>

      <div class="mt-4">
        <slot />
      </div>

      <div v-if="$slots.footer" class="mt-5 flex flex-wrap justify-end gap-2">
        <slot name="footer" />
      </div>
    </div>
  </div>
</template>
