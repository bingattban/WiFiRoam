<script setup lang="ts" generic="T extends Record<string, unknown>">
import UiButton from './UiButton.vue';

export interface TableColumn {
  key: string;
  label: string;
  align?: 'start' | 'end' | 'center';
  numeric?: boolean;
  sortable?: boolean;
  hideOnMobile?: boolean;
}

const props = withDefaults(
  defineProps<{
    columns: TableColumn[];
    rows: T[];
    rowKey: string;
    loading?: boolean;
    loadingLabel?: string;
    emptyTitle?: string;
    emptyDescription?: string;
    error?: string | null;
    errorRetryLabel?: string;
    sortKey?: string;
    sortDirection?: 'asc' | 'desc';
    caption?: string;
  }>(),
  {
    loading: false,
    loadingLabel: 'Loading...',
    emptyTitle: 'No records',
    emptyDescription: '',
    error: null,
    errorRetryLabel: '',
    sortKey: '',
    sortDirection: 'asc',
    caption: '',
  },
);

const emit = defineEmits<{
  sort: [key: string];
  retry: [];
}>();

function ariaSortFor(col: TableColumn): 'ascending' | 'descending' | 'none' | undefined {
  if (!col.sortable) return undefined;
  if (props.sortKey !== col.key) return 'none';
  return props.sortDirection === 'desc' ? 'descending' : 'ascending';
}
</script>

<template>
  <div
    data-responsive-table="true"
    role="region"
    tabindex="0"
    :aria-label="caption || emptyTitle"
    class="w-full overflow-x-auto rounded-xl border border-slate-200 bg-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
  >
    <div
      v-if="loading"
      role="status"
      aria-live="polite"
      class="flex items-center justify-center gap-2 px-4 py-8 text-xs font-medium text-slate-500"
    >
      <span
        aria-hidden="true"
        class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-wr-primary border-t-transparent"
      />
      <span>{{ loadingLabel }}</span>
    </div>

    <div v-else-if="error" role="alert" class="px-4 py-8 text-center">
      <p class="text-sm font-semibold text-rose-800">{{ error }}</p>
      <div v-if="errorRetryLabel" class="mt-3 flex justify-center">
        <UiButton variant="secondary" size="sm" @click="emit('retry')">
          {{ errorRetryLabel }}
        </UiButton>
      </div>
    </div>

    <div v-else-if="rows.length === 0" class="px-4 py-8 text-center">
      <p class="text-sm font-semibold text-slate-700">{{ emptyTitle }}</p>
      <p v-if="emptyDescription" class="mt-1 text-xs text-slate-500">{{ emptyDescription }}</p>
    </div>

    <table v-else class="w-full divide-y divide-slate-200 text-sm">
      <caption v-if="caption" class="sr-only">
        {{
          caption
        }}
      </caption>
      <thead class="bg-slate-50">
        <tr>
          <th
            v-for="col in columns"
            :key="col.key"
            scope="col"
            :aria-sort="ariaSortFor(col)"
            class="px-3 py-2.5 text-xs font-semibold text-slate-600 sm:px-3.5"
            :class="[
              col.align === 'end'
                ? 'text-end'
                : col.align === 'center'
                  ? 'text-center'
                  : 'text-start',
              col.hideOnMobile ? 'hidden sm:table-cell' : '',
            ]"
          >
            <button
              v-if="col.sortable"
              type="button"
              class="inline-flex items-center gap-1 rounded font-semibold hover:text-wr-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
              @click="emit('sort', col.key)"
            >
              <span>{{ col.label }}</span>
              <span aria-hidden="true" class="text-[10px]">
                {{ sortKey === col.key ? (sortDirection === 'desc' ? '▼' : '▲') : '⇅' }}
              </span>
            </button>
            <span v-else>{{ col.label }}</span>
          </th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100 bg-white">
        <tr
          v-for="(row, index) in rows"
          :key="String(row[rowKey] ?? index)"
          class="transition-colors hover:bg-slate-50/70"
        >
          <td
            v-for="col in columns"
            :key="col.key"
            class="px-3 py-2.5 text-slate-800 sm:px-3.5"
            :class="[
              col.align === 'end'
                ? 'text-end'
                : col.align === 'center'
                  ? 'text-center'
                  : 'text-start',
              col.numeric ? 'wr-num font-mono text-xs' : '',
              col.hideOnMobile ? 'hidden sm:table-cell' : '',
            ]"
          >
            <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
              {{ row[col.key] ?? '—' }}
            </slot>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
