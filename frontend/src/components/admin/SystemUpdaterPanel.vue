<script setup lang="ts">
import { onMounted, ref } from 'vue';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import UiAlert from '../ui/UiAlert.vue';
import UiButton from '../ui/UiButton.vue';
import UiTable from '../ui/UiTable.vue';
import {
  applySystemUpdate,
  executeSystemRollback,
  getSystemUpdaterStatus,
  releaseRecoveryGrantHold,
  type SystemUpdaterStatus,
} from '../../api/client';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    authorized: boolean;
    autoLoad?: boolean;
  }>(),
  {
    authToken: undefined,
    autoLoad: false,
  },
);

const status = ref<SystemUpdaterStatus | null>(null);
const busy = ref(false);
const feedback = ref<string | null>(null);
const error = ref<string | null>(null);

const runColumns = [
  { key: 'operation_type', label: 'Operation | العملية' },
  { key: 'from_version', label: 'From | من' },
  { key: 'target_version', label: 'Target | إلى' },
  { key: 'status', label: 'Status | الحالة' },
  { key: 'failure_code', label: 'Code | الرمز' },
];

async function refreshStatus(): Promise<void> {
  if (!props.authToken || !props.authorized) {
    return;
  }
  busy.value = true;
  error.value = null;
  try {
    status.value = await getSystemUpdaterStatus(props.authToken);
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Failed to load updater status.';
  } finally {
    busy.value = false;
  }
}

async function submitHostAction(rollback: boolean): Promise<void> {
  const release = rollback
    ? status.value?.host_releases?.previous
    : status.value?.host_releases?.candidate;
  if (
    !props.authToken ||
    !props.authorized ||
    !status.value?.host_execution_available ||
    !release ||
    status.value.update_in_progress ||
    status.value.recovery_grant_hold_active
  ) {
    return;
  }
  busy.value = true;
  feedback.value = null;
  error.value = null;
  try {
    const selection = {
      target_version: release.version,
      source_sha: release.source_sha,
      artifact_sha256: release.artifact_sha256,
    };
    const result = rollback
      ? await executeSystemRollback(props.authToken, { ...selection, mode: 'IMAGE_ROLLBACK' })
      : await applySystemUpdate(props.authToken, selection);
    feedback.value = `Request ${result.status}: ${release.version} | تم إرسال الطلب، راقب النتيجة الفعلية.`;
    await refreshStatus();
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Host request failed.';
    await refreshStatus();
  } finally {
    busy.value = false;
  }
}

async function submitReleaseHold(): Promise<void> {
  if (!props.authToken || !props.authorized) {
    return;
  }
  busy.value = true;
  feedback.value = null;
  error.value = null;
  try {
    const res = await releaseRecoveryGrantHold(props.authToken);
    feedback.value = res.released
      ? 'Reconciliation passed; recovery grant hold released. | نجحت المطابقة وتم رفع التجميد.'
      : 'Reconciliation failed; hold remains active. | فشلت المطابقة وبقي التجميد مفعلاً.';
    await refreshStatus();
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Failed to release recovery hold.';
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  if (props.autoLoad) {
    void refreshStatus();
  }
});
</script>

<template>
  <BaseCard
    data-testid="system-updater-panel"
    title="Platform Updater & Safe Rollback | تحديثات النظام والاسترداد الآمن"
    subtitle="Narrowly scoped versioned updates with SHA-256 provenance, encrypted backup gate, and recovery reconciliation."
  >
    <UiAlert
      v-if="!authorized"
      tone="warning"
      message="Restricted to super_admin only. | مقتصر على مدير النظام الأعلى فقط."
    />

    <template v-else>
      <div class="mb-4 flex flex-wrap items-center gap-3">
        <StatusBadge tone="info" :label="`Version: ${status?.current_version ?? 'Unknown'}`" />
        <StatusBadge
          :tone="status?.recovery_grant_hold_active ? 'danger' : 'success'"
          :label="
            status?.recovery_grant_hold_active
              ? 'RECOVERY GRANT HOLD ACTIVE | تجميد المنح مفعل'
              : 'Grants Active | المنح متاح'
          "
        />
        <UiButton type="button" variant="secondary" :loading="busy" @click="refreshStatus">
          Refresh | تحديث الحالة
        </UiButton>
        <UiButton
          v-if="status?.recovery_grant_hold_active"
          type="button"
          variant="primary"
          :loading="busy"
          @click="submitReleaseHold"
        >
          Verify & Release Hold | مطابقة ورفع التجميد
        </UiButton>
      </div>

      <UiAlert
        v-if="status && !status.host_execution_available"
        tone="warning"
        message="Host executor is not available or not qualified yet. | منفّذ التحديث غير متاح أو غير مؤهل بعد."
      />
      <div v-if="status?.host_execution_available" class="grid gap-3 md:grid-cols-2">
        <div v-if="status.host_releases?.candidate" class="rounded border p-3">
          <p>Verified update | تحديث موثّق</p>
          <p id="updater-target-version" dir="ltr">{{ status.host_releases.candidate.version }}</p>
          <p class="break-all text-xs" dir="ltr">{{ status.host_releases.candidate.source_sha }}</p>
          <UiButton
            type="button"
            variant="primary"
            :loading="busy"
            :disabled="status.update_in_progress || status.recovery_grant_hold_active"
            @click="submitHostAction(false)"
          >
            Request Update | طلب التحديث
          </UiButton>
        </div>
        <div v-if="status.host_releases?.previous" class="rounded border p-3">
          <p>Compatible prior image | الصورة السابقة المتوافقة</p>
          <p id="rollback-mode" dir="ltr">{{ status.host_releases.previous.version }}</p>
          <p class="break-all text-xs" dir="ltr">{{ status.host_releases.previous.source_sha }}</p>
          <UiButton
            type="button"
            variant="secondary"
            :loading="busy"
            :disabled="status.update_in_progress || status.recovery_grant_hold_active"
            @click="submitHostAction(true)"
          >
            Request Image Rollback | طلب تراجع التطبيق
          </UiButton>
        </div>
        <p v-if="!status.host_releases?.candidate && !status.host_releases?.previous">
          No verified eligible release | لا يوجد إصدار موثّق مؤهل
        </p>
      </div>

      <UiAlert v-if="feedback" tone="success" :message="feedback" class="mt-4" />
      <UiAlert v-if="error" tone="danger" :message="error" class="mt-4" />

      <div class="mt-4">
        <UiTable
          :columns="runColumns"
          :rows="(status?.recent_runs ?? []) as unknown as Record<string, unknown>[]"
          row-key="run_uuid"
          :loading="busy"
          loading-label="Loading..."
          empty-title="No update or rollback runs recorded yet. | لا توجد عمليات تحديث مسجلة بعد."
        />
      </div>
    </template>
  </BaseCard>
</template>
