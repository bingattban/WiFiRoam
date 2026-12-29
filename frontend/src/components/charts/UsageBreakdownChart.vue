<script setup lang="ts">
import {
  BarController,
  BarElement,
  CategoryScale,
  Chart,
  Legend,
  LinearScale,
  Tooltip,
  type ChartConfiguration,
} from 'chart.js';
import { BarChart3 } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { formatNumber } from '../../utils/formatters';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Tooltip, Legend);

const props = withDefaults(
  defineProps<{
    title: string;
    subtitle?: string;
    labels: string[];
    values: number[];
    colors?: string[];
  }>(),
  {
    subtitle: '',
    colors: () => ['#0f766e', '#d97706', '#0284c7', '#64748b'],
  },
);

const canvasRef = ref<HTMLCanvasElement | null>(null);
let chartInstance: Chart<'bar'> | null = null;

function buildConfig(): ChartConfiguration<'bar'> {
  return {
    type: 'bar',
    data: {
      labels: [...props.labels],
      datasets: [
        {
          label: props.title,
          data: [...props.values],
          backgroundColor: props.labels.map((_, idx) => props.colors[idx % props.colors.length]),
          borderRadius: 6,
          maxBarThickness: 44,
        },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: {
          display: false,
        },
      },
      scales: {
        y: {
          beginAtZero: true,
          ticks: {
            precision: 0,
            callback: (value) => formatNumber(Number(value)),
          },
        },
      },
    },
  };
}

function renderOrUpdateChart() {
  const canvas = canvasRef.value;
  if (!canvas) {
    return;
  }

  let ctx: CanvasRenderingContext2D | null = null;
  try {
    ctx = canvas.getContext('2d');
  } catch {
    ctx = null;
  }
  if (!ctx) {
    return;
  }

  if (chartInstance) {
    chartInstance.data.labels = [...props.labels];
    chartInstance.data.datasets[0].label = props.title;
    chartInstance.data.datasets[0].data = [...props.values];
    chartInstance.update();
    return;
  }

  chartInstance = new Chart(ctx, buildConfig());
}

onMounted(() => {
  renderOrUpdateChart();
});

watch(
  () => [props.title, props.labels, props.values],
  () => {
    renderOrUpdateChart();
  },
  { deep: true },
);

onBeforeUnmount(() => {
  if (chartInstance) {
    chartInstance.destroy();
    chartInstance = null;
  }
});
</script>

<template>
  <div data-testid="usage-breakdown-chart" class="rounded-xl border border-slate-200 bg-white p-4">
    <div class="mb-3 flex items-start justify-between gap-2">
      <div>
        <h4 class="flex items-center gap-1.5 text-sm font-semibold text-slate-900">
          <BarChart3 class="h-4 w-4 text-wr-primary" />
          <span>{{ title }}</span>
        </h4>
        <p v-if="subtitle" class="mt-0.5 text-xs text-slate-500">{{ subtitle }}</p>
      </div>
    </div>

    <div class="relative h-48 w-full">
      <canvas ref="canvasRef" :aria-label="title" role="img" />
    </div>

    <dl class="mt-3 grid grid-cols-2 gap-2 border-t border-slate-100 pt-3 sm:grid-cols-4">
      <div
        v-for="(label, idx) in labels"
        :key="`${label}-${idx}`"
        class="rounded-lg bg-slate-50 px-2.5 py-1.5"
      >
        <dt class="truncate text-[11px] text-slate-500">{{ label }}</dt>
        <dd class="wr-num text-sm font-semibold text-slate-900">
          {{ formatNumber(values[idx] ?? 0) }}
        </dd>
      </div>
    </dl>
  </div>
</template>
