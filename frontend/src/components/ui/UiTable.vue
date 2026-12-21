<script setup lang="ts" generic="T extends Record<string, unknown>">
import { computed } from 'vue';

export interface TableColumn {
  key: string;
  label: string;
  align?: 'start' | 'end' | 'center';
  numeric?: boolean;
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
    skeletonRows?: number;
    lastUpdatedAt?: string | null;
    lastUpdatedLabel?: string;
  }>(),
  {
    loading: false,
    loadingLabel: 'Loading...',
    emptyTitle: 'No records',
    emptyDescription: '',
    skeletonRows: 4,
    lastUpdatedAt: null,
    lastUpdatedLabel: '',
  },
);

const formattedAdenTimestamp = computed<string | null>(() => {
  if (!props.lastUpdatedAt) return null;
  const parsed = new Date(props.lastUpdatedAt);
  if (Number.isNaN(parsed.getTime())) return props.lastUpdatedAt;
  try {
    return new Intl.DateTimeFormat('en-GB', {
      timeZone: 'Asia/Aden',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(parsed);
  } catch {
    return props.lastUpdatedAt;
  }
});
</script>

<template>
  <div
    data-responsive-table="true"
    class="w-full overflow-x-auto rounded-xl border border-slate-200 bg-white"
  >
    <!-- Animated Skeleton Loader -->
    <div
      v-if="loading"
      role="status"
      aria-live="polite"
      data-testid="ui-table-skeleton"
      class="space-y-3 p-4"
    >
      <div class="flex items-center gap-2 text-xs font-medium text-slate-500">
        <span
          aria-hidden="true"
          class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-wr-primary border-t-transparent"
        />
        <span>{{ loadingLabel }}</span>
      </div>
      <div class="space-y-2.5">
        <div
          v-for="n in skeletonRows"
          :key="n"
          class="grid gap-3 rounded-lg border border-slate-100 bg-slate-50/70 p-3"
          :style="{ gridTemplateColumns: `repeat(${Math.min(columns.length || 3, 5)}, minmax(0, 1fr))` }"
        >
          <div
            v-for="c in Math.min(columns.length || 3, 5)"
            :key="c"
            class="h-3.5 animate-pulse rounded bg-slate-200/80"
          />
        </div>
      </div>
    </div>

    <div v-else-if="rows.length === 0" class="px-4 py-8 text-center">
      <p class="text-sm font-semibold text-slate-700">{{ emptyTitle }}</p>
      <p v-if="emptyDescription" class="mt-1 text-xs text-slate-500">{{ emptyDescription }}</p>
    </div>

    <template v-else>
      <!-- Mobile Responsive Card Stack (< md) -->
      <div data-testid="ui-table-mobile-cards" class="divide-y divide-slate-200 md:hidden">
        <div
          v-for="(row, index) in rows"
          :key="`card-${String(row[rowKey] ?? index)}`"
          class="space-y-2 p-3.5 text-xs"
        >
          <div
            v-for="col in columns"
            :key="col.key"
            class="flex items-start justify-between gap-3"
          >
            <span class="shrink-0 font-semibold text-slate-500">{{ col.label }}</span>
            <span
              class="text-end text-slate-800"
              :class="col.numeric ? 'wr-num font-medium' : ''"
            >
              <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
                {{ row[col.key] ?? '-' }}
              </slot>
            </span>
          </div>
        </div>
      </div>

      <!-- Desktop Table (>= md) -->
      <table class="hidden w-full divide-y divide-slate-200 text-sm md:table">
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
    </template>

    <div
      v-if="formattedAdenTimestamp"
      data-testid="ui-table-aden-updated"
      class="flex items-center justify-end gap-1.5 border-t border-slate-100 bg-slate-50/60 px-3.5 py-1.5 text-[11px] text-slate-500"
    >
      <span v-if="lastUpdatedLabel">{{ lastUpdatedLabel }}:</span>
      <span class="font-mono" dir="ltr">{{ formattedAdenTimestamp }} (Asia/Aden)</span>
    </div>
  </div>
</template>
