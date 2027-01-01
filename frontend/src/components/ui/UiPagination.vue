<script setup lang="ts">
import { computed } from 'vue';
import UiButton from './UiButton.vue';

const props = withDefaults(
  defineProps<{
    page: number;
    pageSize: number;
    totalItems: number;
    previousLabel?: string;
    nextLabel?: string;
    pageLabel?: string;
    ofLabel?: string;
    navLabel?: string;
  }>(),
  {
    previousLabel: 'Previous',
    nextLabel: 'Next',
    pageLabel: 'Page',
    ofLabel: 'of',
    navLabel: 'Pagination',
  },
);

const emit = defineEmits<{
  'update:page': [page: number];
}>();

const totalPages = computed(() =>
  Math.max(1, Math.ceil(props.totalItems / Math.max(1, props.pageSize))),
);
const canPrev = computed(() => props.page > 1);
const canNext = computed(() => props.page < totalPages.value);

function goTo(target: number) {
  const clamped = Math.min(totalPages.value, Math.max(1, target));
  if (clamped !== props.page) {
    emit('update:page', clamped);
  }
}
</script>

<template>
  <nav
    :aria-label="navLabel"
    class="flex flex-wrap items-center justify-between gap-3 text-xs text-slate-600"
  >
    <span class="wr-num font-medium">
      {{ pageLabel }} {{ page }} {{ ofLabel }} {{ totalPages }} ({{ totalItems }})
    </span>
    <div class="flex items-center gap-2">
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!canPrev"
        data-testid="pagination-prev"
        @click="goTo(page - 1)"
      >
        {{ previousLabel }}
      </UiButton>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!canNext"
        data-testid="pagination-next"
        @click="goTo(page + 1)"
      >
        {{ nextLabel }}
      </UiButton>
    </div>
  </nav>
</template>
