<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { fetchLaunchReadiness, type LaunchReadinessResponse } from '../../api/client';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton } from '../ui';
import type { Locale } from '../../i18n/messages';

const props = defineProps<{
  authToken: string;
  locale: Locale;
}>();

const ar = computed(() => props.locale === 'ar');
const loading = ref(false);
const error = ref('');
const readiness = ref<LaunchReadinessResponse | null>(null);

function toneFor(status: 'READY' | 'WARN' | 'BLOCKED'): 'success' | 'warning' | 'danger' {
  if (status === 'READY') return 'success';
  if (status === 'WARN') return 'warning';
  return 'danger';
}

function statusLabel(status: 'READY' | 'WARN' | 'BLOCKED'): string {
  if (status === 'READY') return ar.value ? 'جاهز' : 'READY';
  if (status === 'WARN') return ar.value ? 'يتطلب تهيئة' : 'WARN';
  return ar.value ? 'غير جاهز' : 'BLOCKED';
}

async function refresh() {
  if (loading.value) return;
  loading.value = true;
  error.value = '';
  try {
    readiness.value = await fetchLaunchReadiness(props.authToken);
  } catch {
    error.value = ar.value
      ? 'تعذر تحميل مؤشرات جاهزية الإطلاق.'
      : 'Could not load launch readiness indicators.';
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  void refresh();
});
</script>

<template>
  <BaseCard
    data-testid="launch-readiness-card"
    :title="ar ? 'جاهزية الإطلاق (5 مؤشرات حرجة)' : 'Launch Readiness (5 Critical Indicators)'"
    :subtitle="
      ar
        ? 'نظرة سريعة على النسخ الاحتياطي، Google Drive، عمر Binlog، البريد SMTP، واتصال أجهزة MikroTik.'
        : 'At-a-glance status for local backups, Google Drive sync, binlog RPO, SMTP mail, and MikroTik heartbeats.'
    "
  >
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <StatusBadge
        v-if="readiness"
        :tone="readiness.overall_ready ? 'success' : 'warning'"
        :label="
          readiness.overall_ready
            ? ar
              ? 'جميع المؤشرات جاهزة للإطلاق'
              : 'All 5 indicators ready'
            : ar
              ? 'توجد بنود تتطلب استكمالاً قبل الإطلاق'
              : 'Action needed before launch'
        "
      />
      <UiButton size="sm" variant="secondary" :loading="loading" @click="refresh">
        {{ ar ? 'تحديث المؤشرات' : 'Refresh' }}
      </UiButton>
    </div>

    <UiAlert v-if="error" tone="danger" :message="error" class="mb-3" />

    <div v-if="readiness" class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-5">
      <div
        v-for="item in readiness.indicators"
        :key="item.key"
        class="rounded-xl border border-slate-200 bg-slate-50/70 p-3 text-xs"
      >
        <div class="flex items-start justify-between gap-2">
          <span class="font-semibold text-slate-900">
            {{ ar ? item.label_ar : item.label_en }}
          </span>
          <StatusBadge :tone="toneFor(item.status)" :label="statusLabel(item.status)" />
        </div>
        <p class="mt-2 leading-relaxed text-slate-600">
          {{ ar ? item.detail_ar : item.detail_en }}
        </p>
      </div>
    </div>
  </BaseCard>
</template>
