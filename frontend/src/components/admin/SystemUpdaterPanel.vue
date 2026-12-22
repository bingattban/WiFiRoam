<script setup lang="ts">
import { onMounted, ref } from 'vue';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import UiAlert from '../ui/UiAlert.vue';
import UiButton from '../ui/UiButton.vue';
import UiForm from '../ui/UiForm.vue';
import UiInput from '../ui/UiInput.vue';
import UiSelect from '../ui/UiSelect.vue';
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

const targetVersion = ref('');
const releaseTag = ref('');
const artifactSha256 = ref('');
const expectedSha256 = ref('');
const provenanceIssuer = ref('https://github.com/bingattban/WiFiRoam');
const dryRun = ref(true);

const rollbackMode = ref<'IMAGE_ROLLBACK' | 'SCHEMA_RECOVERY'>('IMAGE_ROLLBACK');
const rollbackTargetVersion = ref('1.0.0-alpha.1');

const runColumns = [
  { key: 'operation_type', label: 'Operation | العملية' },
  { key: 'from_version', label: 'From | من' },
  { key: 'target_version', label: 'Target | إلى' },
  { key: 'status', label: 'Status | الحالة' },
  { key: 'failure_code', label: 'Code | الرمز' },
];

const rollbackModeOptions = [
  { value: 'IMAGE_ROLLBACK', label: 'Image Rollback (DB preserved) | تراجع صورة التطبيق فقط' },
  {
    value: 'SCHEMA_RECOVERY',
    label: 'Schema Recovery (Approved Procedure) | استرداد قاعدة البيانات',
  },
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

async function submitUpdate(): Promise<void> {
  if (!props.authToken || !props.authorized || !status.value?.host_execution_available) {
    return;
  }
  busy.value = true;
  feedback.value = null;
  error.value = null;
  try {
    const res = await applySystemUpdate(props.authToken, {
      target_version: targetVersion.value.trim(),
      release_tag: releaseTag.value.trim() || `v${targetVersion.value.trim()}`,
      artifact_sha256: artifactSha256.value.trim(),
      expected_sha256: expectedSha256.value.trim(),
      provenance_issuer: provenanceIssuer.value.trim(),
      dry_run: dryRun.value,
    });
    feedback.value = `Update ${res.status}: ${res.from_version ?? ''} -> ${res.target_version ?? ''}`;
    await refreshStatus();
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Update rejected or failed.';
    await refreshStatus();
  } finally {
    busy.value = false;
  }
}

async function submitRollback(): Promise<void> {
  if (!props.authToken || !props.authorized || !status.value?.host_execution_available) {
    return;
  }
  busy.value = true;
  feedback.value = null;
  error.value = null;
  try {
    const res = await executeSystemRollback(props.authToken, {
      mode: rollbackMode.value,
      target_version: rollbackTargetVersion.value.trim(),
      schema_compatible: rollbackMode.value === 'IMAGE_ROLLBACK',
      approved_recovery_procedure: rollbackMode.value === 'SCHEMA_RECOVERY',
    });
    feedback.value = `Rollback (${res.operation_type}): ${res.status}`;
    await refreshStatus();
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Rollback blocked by safety gate.';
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
        <StatusBadge
          tone="info"
          :label="`Version: ${status?.current_version ?? 'Unknown'}`"
        />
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
        message="Host update and rollback execution are not qualified yet. No update can be applied from this panel. | تنفيذ التحديث والتراجع على المضيف غير مؤهل بعد. لا يمكن تطبيق تحديث من هذه اللوحة."
      />
      <UiForm
        v-if="status?.host_execution_available"
        class="grid gap-3 md:grid-cols-2"
        @submit.prevent="submitUpdate"
      >
        <UiInput
          id="updater-target-version"
          v-model="targetVersion"
          dir="ltr"
          label="Target Version (SemVer) | الإصدار المستهدف"
          placeholder="1.0.0-alpha.2"
          required
        />
        <UiInput
          id="updater-provenance"
          v-model="provenanceIssuer"
          dir="ltr"
          label="Provenance Issuer | مصدر الإصدار الموثوق"
          required
        />
        <UiInput
          id="updater-artifact-sha256"
          v-model="artifactSha256"
          dir="ltr"
          label="Artifact SHA-256 | بصمة الحزمة"
          placeholder="64-hex SHA-256"
          required
        />
        <UiInput
          id="updater-expected-sha256"
          v-model="expectedSha256"
          dir="ltr"
          label="Expected SHA-256 | البصمة المتوقعة"
          placeholder="64-hex SHA-256"
          required
        />
        <div class="flex items-center gap-2 md:col-span-2">
          <input id="updater-dry-run" v-model="dryRun" type="checkbox" />
          <label for="updater-dry-run" class="text-sm">
            Dry-run verification only (no mutation) | فحص تجريبي فقط
          </label>
        </div>
        <div class="md:col-span-2">
          <UiButton type="submit" variant="primary" :loading="busy">
            Run Verified Update | تنفيذ تحديث موثق
          </UiButton>
        </div>
      </UiForm>

      <div v-if="status?.host_execution_available" class="mt-5 border-t border-slate-200 pt-4">
        <UiForm class="grid gap-3 md:grid-cols-2" @submit.prevent="submitRollback">
          <UiSelect
            id="rollback-mode"
            v-model="rollbackMode"
            label="Rollback / Recovery Mode | وضع التراجع أو الاسترداد"
            :options="rollbackModeOptions"
          />
          <UiInput
            id="rollback-target-version"
            v-model="rollbackTargetVersion"
            dir="ltr"
            label="Target Rollback Version | إصدار التراجع"
            required
          />
          <div class="md:col-span-2">
            <UiButton type="submit" variant="secondary" :loading="busy">
              Coordinate Rollback / Recovery | تنسيق التراجع الآمن
            </UiButton>
          </div>
        </UiForm>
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
