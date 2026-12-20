<script setup lang="ts" generic="T extends Record<string, unknown>">
export interface TableColumn {
  key: string;
  label: string;
  align?: 'start' | 'end' | 'center';
  numeric?: boolean;
  hideOnMobile?: boolean;
}

withDefaults(
  defineProps<{
    columns: TableColumn[];
    rows: T[];
    rowKey: string;
    loading?: boolean;
    loadingLabel?: string;
    emptyTitle?: string;
    emptyDescription?: string;
  }>(),
  {
    loading: false,
    loadingLabel: 'Loading...',
    emptyTitle: 'No records',
    emptyDescription: '',
  },
);
</script>

<template>
  <div
    data-responsive-table="true"
    class="w-full overflow-x-auto rounded-xl border border-slate-200 bg-white"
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

    <div v-else-if="rows.length === 0" class="px-4 py-8 text-center">
      <p class="text-sm font-semibold text-slate-700">{{ emptyTitle }}</p>
      <p v-if="emptyDescription" class="mt-1 text-xs text-slate-500">{{ emptyDescription }}</p>
    </div>

    <table v-else class="w-full divide-y divide-slate-200 text-sm">
      <thead class="bg-slate-50">
        <tr>
          <th
            v-for="col in columns"
            :key="col.key"
            scope="col"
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
            {{ col.label }}
          </th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100 bg-white">
        <tr
          v-for="(row, index) in rows"
          :key="String(row[rowKey] ?? index)"
          class="transition hover:bg-slate-50/80"
        >
          <td
            v-for="col in columns"
            :key="col.key"
            class="px-3 py-2.5 text-xs text-slate-800 sm:whitespace-nowrap sm:px-3.5"
            :class="[
              col.align === 'end'
                ? 'text-end'
                : col.align === 'center'
                  ? 'text-center'
                  : 'text-start',
              col.numeric ? 'wr-num font-medium' : '',
              col.hideOnMobile ? 'hidden sm:table-cell' : '',
            ]"
          >
            <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
              {{ row[col.key] ?? '-' }}
            </slot>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
