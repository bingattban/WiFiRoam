<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Router, Search, ShieldCheck } from 'lucide-vue-next';
import { formatDateTime, formatNumber } from '../../../../utils/formatters';
import {
  fetchAdminRouters,
  fetchAdminRouterDiagnostics,
  type RouterDiagnosticsResponse,
  fetchPartnerNetworks,
  fetchRouterConnector,
  provisionAdminRouter,
  type PartnerNetworkItem,
  type PartnerRouterItem,
  type RouterConnectorPreview,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import {
  UiAlert,
  UiButton,
  UiForm,
  UiInput,
  UiSelect,
  UiTable,
  type TableColumn,
} from '../../../../components/ui';
import StatusBadge from '../../../../components/StatusBadge.vue';

const props = defineProps<{ authToken: string; locale: 'ar' | 'en' }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const networks = ref<PartnerNetworkItem[]>([]);
const routers = ref<PartnerRouterItem[]>([]);
const busy = ref(false);
const error = ref('');
const feedback = ref('');
const networkId = ref('');
const nasId = ref('');
const address = ref('');
const generation = ref<'V6' | 'V7'>('V7');
const selectedRouterId = ref('');
const hotspotProfile = ref('');
const endpoint = ref('');
const publicKey = ref('');
const ipsecSecret = ref('');
const revealApproved = ref(false);
const secureContext = typeof window !== 'undefined' && window.isSecureContext;
const preview = ref<RouterConnectorPreview | null>(null);
const inventoryLoaded = ref(false);
const inventorySearch = ref('');
const inventoryGeneration = ref('');
const inventoryState = ref('');
const diagnostics = ref<RouterDiagnosticsResponse | null>(null);
const inventoryColumns = computed<TableColumn[]>(() => [
  { key: 'nas_identifier', label: 'NAS' },
  { key: 'network_id', label: t('الشبكة', 'Network') },
  { key: 'routeros_generation', label: 'RouterOS / VPN', hideOnMobile: true },
  { key: 'status', label: t('حالة التسجيل', 'Registry status') },
  { key: 'availability_state', label: t('حالة الرصد', 'Observation') },
  {
    key: 'last_verified_contact_utc',
    label: t('آخر رصد موثق', 'Last verified contact'),
    hideOnMobile: true,
  },
  { key: 'actions', label: '', align: 'end' },
]);
const inventoryRows = computed(() =>
  routers.value.filter((router) => {
    const network = networks.value.find((n) => n.id === router.network_id);
    return (
      (!inventoryGeneration.value || router.routeros_generation === inventoryGeneration.value) &&
      (!inventoryState.value || router.availability_state === inventoryState.value) &&
      [router.nas_identifier, router.nas_vpn_ip, network?.code, network?.name].some((value) =>
        String(value ?? '')
          .toLocaleLowerCase()
          .includes(inventorySearch.value.trim().toLocaleLowerCase()),
      )
    );
  }),
);
function inventoryTone(value: unknown): 'success' | 'danger' | 'warning' | 'neutral' {
  if (value === 'ONLINE') return 'success';
  if (value === 'OFFLINE' || value === 'AUTH_FAILURE') return 'danger';
  if (value === 'ADMINISTRATIVELY_DISABLED') return 'warning';
  return 'neutral';
}
function resetInventoryFilters() {
  inventorySearch.value = '';
  inventoryGeneration.value = '';
  inventoryState.value = '';
}
async function loadDiagnostics(routerId: number) {
  if (busy.value) return;
  busy.value = true;
  selectedRouterId.value = String(routerId);
  diagnostics.value = null;
  error.value = '';
  try {
    const result = await fetchAdminRouterDiagnostics(props.authToken, routerId);
    if (result.router_id !== routerId) throw new Error('ROUTER_DIAGNOSTICS_MISMATCH');
    if (String(routerId) === selectedRouterId.value) diagnostics.value = result;
  } catch {
    error.value = t('تعذر التحقق من بيانات الرصد للجهاز.', 'Unable to verify router diagnostics.');
  } finally {
    busy.value = false;
  }
}

const networkOptions = computed(() =>
  networks.value.map((n) => ({
    value: String(n.id),
    label: `${n.name} (${n.code})`,
  })),
);
const routerOptions = computed(() =>
  routers.value
    .filter((r) => r.status !== 'REVOKED')
    .map((r) => ({
      value: String(r.id),
      label: `${r.nas_identifier} (${r.routeros_generation})`,
    })),
);
const selectedRouter = computed(() =>
  routers.value.find((r) => String(r.id) === selectedRouterId.value),
);
const transport = computed(() => (generation.value === 'V7' ? 'WIREGUARD' : 'IPSEC_IKEV2'));
watch(selectedRouterId, () => {
  diagnostics.value = null;
});
watch([selectedRouterId, hotspotProfile, endpoint, publicKey], () => {
  preview.value = null;
  revealApproved.value = false;
  ipsecSecret.value = '';
});

async function loadInventory() {
  const [networksResult, routersResult] = await Promise.all([
    fetchPartnerNetworks(props.authToken),
    fetchAdminRouters(props.authToken),
  ]);
  if (!Array.isArray(networksResult) || !Array.isArray(routersResult))
    throw new Error('INVENTORY_PAYLOAD_INVALID');
  networks.value = networksResult;
  routers.value = routersResult;
  inventoryLoaded.value = true;
}
async function refresh() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  diagnostics.value = null;
  preview.value = null;
  try {
    await loadInventory();
  } catch {
    networks.value = [];
    routers.value = [];
    inventoryLoaded.value = false;
    preview.value = null;
    error.value = t('تعذر تحميل الأجهزة والشبكات.', 'Unable to load router and network inventory.');
  } finally {
    busy.value = false;
  }
}
async function createRouter() {
  if (
    busy.value ||
    !networks.value.some((n) => String(n.id) === networkId.value) ||
    !/^[A-Za-z0-9._:-]{1,64}$/.test(nasId.value.trim()) ||
    !address.value.trim()
  )
    return;
  busy.value = true;
  feedback.value = '';
  error.value = '';
  preview.value = null;
  try {
    const registered = await provisionAdminRouter(props.authToken, {
      network_id: Number(networkId.value),
      nas_identifier: nasId.value.trim(),
      nas_vpn_ip: address.value.trim(),
      routeros_generation: generation.value,
      vpn_transport_type: transport.value,
    });
    feedback.value = t(
      'تم تسجيل الجهاز. لم يتم تأهيل اتصال الجهاز الفعلي.',
      'Router registered; its physical connection has not been qualified.',
    );
    nasId.value = '';
    address.value = '';
    try {
      await loadInventory();
      selectedRouterId.value = String(registered.id);
    } catch {
      routers.value = [];
      inventoryLoaded.value = false;
      error.value = t(
        'تم التسجيل لكن تعذر تحديث القائمة. أعد المزامنة فقط.',
        'Registration succeeded; inventory refresh failed. Sync only.',
      );
    }
  } catch {
    error.value = t(
      'تعذر تأكيد التسجيل. تحقق من القائمة قبل تكرار الطلب.',
      'Registration could not be confirmed. Check inventory before retrying.',
    );
  } finally {
    busy.value = false;
  }
}
async function generatePreview(includeSecret = false) {
  if (busy.value || !selectedRouter.value) return;
  if (
    includeSecret &&
    (!secureContext ||
      !revealApproved.value ||
      !hotspotProfile.value.trim() ||
      !endpoint.value.trim() ||
      (selectedRouter.value.routeros_generation === 'V7'
        ? !publicKey.value.trim()
        : !ipsecSecret.value.trim()))
  )
    return;
  const id = selectedRouter.value.id;
  busy.value = true;
  preview.value = null;
  error.value = '';
  try {
    const result = await fetchRouterConnector(
      props.authToken,
      id,
      {
        hotspot_profile_name: hotspotProfile.value.trim(),
        vpn_endpoint_host: endpoint.value.trim(),
        ...(selectedRouter.value.routeros_generation === 'V7'
          ? { vpn_server_public_key: publicKey.value.trim() }
          : includeSecret
            ? { ipsec_identity_ref: ipsecSecret.value.trim() }
            : {}),
      },
      includeSecret,
    );
    if (String(id) === selectedRouterId.value) preview.value = result;
  } catch {
    error.value = t('تعذر إنشاء معاينة آمنة.', 'Unable to generate a safe connector preview.');
  } finally {
    ipsecSecret.value = '';
    revealApproved.value = false;
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="router-provisioning-panel"
    :title="t('أجهزة MikroTik', 'MikroTik devices')"
    :subtitle="
      t(
        'ربط إداري آمن؛ لا يتم تنفيذ أوامر على الراوتر تلقائياً.',
        'Administrative preparation only; no commands are applied to a router automatically.',
      )
    "
  >
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-3">
        <span class="grid h-11 w-11 place-items-center rounded-lg bg-teal-50 text-teal-700"
          ><Router aria-hidden="true" :size="22"
        /></span>
        <p class="text-sm text-slate-600">
          {{
            inventoryLoaded
              ? formatNumber(routers.length) +
                ' · ' +
                t('أجهزة مسجلة في الخادم', 'Devices registered in server')
              : t('لم يُحمّل جرد الأجهزة بعد.', 'Device inventory has not been loaded.')
          }}
        </p>
      </div>
      <UiButton
        data-testid="router-inventory-sync"
        variant="secondary"
        :loading="busy"
        @click="refresh"
      >
        {{ t('تحميل الشبكات والأجهزة', 'Load networks and routers') }}
      </UiButton>
    </div>
    <UiAlert v-if="feedback" tone="success" :message="feedback" class="mt-2" />
    <UiAlert v-if="error" tone="danger" :message="error" class="mt-2" />
    <div class="mb-5 space-y-3" data-testid="router-inventory">
      <div
        class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_180px_180px_auto]"
      >
        <UiInput
          id="admin-router-search"
          v-model="inventorySearch"
          type="search"
          :label="t('البحث', 'Search')"
          :placeholder="t('NAS، الشبكة أو عنوان النفق', 'NAS, network or tunnel IP')"
        />
        <UiSelect
          id="admin-router-version"
          v-model="inventoryGeneration"
          label="RouterOS"
          :options="[
            { value: '', label: t('الكل', 'All') },
            { value: 'V6', label: 'v6' },
            { value: 'V7', label: 'v7' },
          ]"
        />
        <UiSelect
          id="admin-router-observation"
          v-model="inventoryState"
          :label="t('حالة الرصد', 'Observation')"
          :options="[
            { value: '', label: t('الكل', 'All') },
            ...['ONLINE', 'OFFLINE', 'AUTH_FAILURE', 'ADMINISTRATIVELY_DISABLED', 'UNKNOWN'].map(
              (value) => ({ value, label: value }),
            ),
          ]"
        />
        <UiButton variant="secondary" @click="resetInventoryFilters"
          ><Search :size="15" aria-hidden="true" /> {{ t('إعادة ضبط', 'Reset') }}</UiButton
        >
      </div>
      <UiTable
        :columns="inventoryColumns"
        :rows="inventoryRows as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="busy"
        :empty-title="
          inventoryLoaded
            ? t('لا توجد نتائج مطابقة.', 'No matching devices.')
            : t('بيانات الأجهزة غير متاحة بعد.', 'Device inventory not available yet.')
        "
      >
        <template #cell-nas_identifier="{ row }"
          ><bdi class="font-semibold">{{ row.nas_identifier }}</bdi>
          <p v-if="row.nas_vpn_ip" class="mt-1 font-mono text-xs text-slate-500" dir="ltr">
            {{ row.nas_vpn_ip }}
          </p></template
        >
        <template #cell-network_id="{ row }">{{
          networks.find((n) => n.id === row.network_id)?.name ?? `#${row.network_id ?? '—'}`
        }}</template>
        <template #cell-routeros_generation="{ row }"
          ><p dir="ltr">{{ row.routeros_generation }}</p>
          <p class="text-xs text-slate-500" dir="ltr">
            {{ row.vpn_transport_type ?? '—' }}
          </p></template
        >
        <template #cell-status="{ row }"
          ><StatusBadge :label="String(row.status ?? 'UNKNOWN')" tone="neutral"
        /></template>
        <template #cell-availability_state="{ row }"
          ><StatusBadge
            :label="String(row.availability_state ?? 'UNKNOWN')"
            :tone="inventoryTone(row.availability_state)"
        /></template>
        <template #cell-last_verified_contact_utc="{ row }">{{
          typeof row.last_verified_contact_utc === 'string'
            ? formatDateTime(row.last_verified_contact_utc, locale)
            : '—'
        }}</template>
        <template #cell-actions="{ row }">
          <UiButton
            :data-testid="`router-inventory-details-${row.id}`"
            variant="secondary"
            size="sm"
            :disabled="busy || row.status === 'REVOKED'"
            @click="loadDiagnostics(Number(row.id))"
            >{{ t('التفاصيل', 'Details') }}</UiButton
          >
        </template>
      </UiTable>
      <div
        v-if="diagnostics"
        data-testid="router-inventory-diagnostics"
        class="rounded-lg border border-teal-200 bg-teal-50/40 p-4"
      >
        <div class="flex flex-wrap items-center justify-between gap-2">
          <bdi class="font-semibold">{{ diagnostics.nas_identifier }}</bdi>
          <StatusBadge
            :label="diagnostics.availability_state"
            :tone="inventoryTone(diagnostics.availability_state)"
          />
          <UiButton variant="secondary" size="sm" @click="diagnostics = null">{{
            t('إغلاق', 'Close')
          }}</UiButton>
        </div>
        <p class="mt-2 text-xs text-slate-600">
          {{ t('آخر اتصال موثق:', 'Last verified contact:') }}
          {{
            diagnostics.last_verified_contact_utc
              ? formatDateTime(diagnostics.last_verified_contact_utc, locale)
              : '—'
          }}
        </p>
        <p class="mt-1 text-xs text-slate-600">
          {{
            t(
              'هذه قراءة للنفق ولا تثبت وصول المشتركين إلى الإنترنت.',
              'Tunnel observation does not prove subscriber internet connectivity.',
            )
          }}
        </p>
      </div>
    </div>
    <h3
      class="mb-3 mt-5 flex items-center gap-2 border-t border-slate-200 pt-4 text-base font-semibold"
    >
      <Router :size="18" aria-hidden="true" />
      {{ t('إضافة جهاز MikroTik', 'Register a MikroTik device') }}
    </h3>
    <UiForm data-testid="router-provision-form" class="mt-4" @submit="createRouter">
      <div class="grid gap-3 sm:grid-cols-2">
        <UiSelect
          id="router-network"
          v-model="networkId"
          :label="t('الشبكة', 'Network')"
          :placeholder="t('اختر شبكة', 'Select a network')"
          :options="networkOptions"
          :disabled="busy"
        />
        <UiInput
          id="router-nas-id"
          v-model="nasId"
          dir="ltr"
          label="NAS Identifier"
          required
          :disabled="busy"
        />
        <UiInput
          id="router-vpn-address"
          v-model="address"
          dir="ltr"
          :label="t('عنوان VPN المحدد للجهاز', 'Assigned VPN IPv4 address')"
          required
          :disabled="busy"
        />
        <UiSelect
          id="router-generation"
          :model-value="generation"
          :label="t('إصدار RouterOS', 'RouterOS generation')"
          :options="[
            { value: 'V7', label: 'v7 / WireGuard' },
            { value: 'V6', label: 'v6 / IPsec IKEv2' },
          ]"
          :disabled="busy"
          @update:model-value="generation = $event as 'V6' | 'V7'"
        />
      </div>
      <UiButton
        type="submit"
        :loading="busy"
        :disabled="!networkId || !nasId.trim() || !address.trim()"
        >{{ t('تسجيل جهاز', 'Register router') }}</UiButton
      >
    </UiForm>
    <div class="mt-4 space-y-3 border-t border-slate-200 pt-4">
      <h3 class="flex items-center gap-2 text-base font-semibold">
        <ShieldCheck :size="18" aria-hidden="true" />
        {{ t('تجهيز الربط الآمن', 'Secure connector configuration') }}
      </h3>
      <UiSelect
        id="router-connector-device"
        v-model="selectedRouterId"
        :label="t('الجهاز المستهدف', 'Target router')"
        :placeholder="t('اختر جهازاً', 'Select a router')"
        :options="routerOptions"
        :disabled="busy"
      />
      <template v-if="selectedRouter">
        <div class="grid gap-3 sm:grid-cols-2">
          <UiInput
            id="router-hotspot-profile"
            v-model="hotspotProfile"
            :label="t('اسم ملف HotSpot الفعلي', 'Actual HotSpot profile name')"
            dir="ltr"
            :disabled="busy"
          />
          <UiInput
            id="router-vpn-endpoint"
            v-model="endpoint"
            :label="t('عنوان VPN المركزي المتحقق منه', 'Verified central VPN endpoint')"
            dir="ltr"
            :disabled="busy"
          />
          <UiInput
            v-if="selectedRouter.routeros_generation === 'V7'"
            id="router-wg-key"
            v-model="publicKey"
            label="WireGuard public key"
            dir="ltr"
            :disabled="busy"
          />
        </div>
        <UiButton
          data-testid="router-connector-preview"
          variant="secondary"
          :loading="busy"
          @click="generatePreview(false)"
        >
          {{ t('إنشاء معاينة من الخادم بدون أسرار', 'Generate server preview without secrets') }}
        </UiButton>
        <div class="space-y-2 rounded-lg border p-3">
          <UiAlert
            tone="warning"
            :message="
              t(
                'الأسرار حساسة. اعرض ملف الربط فقط على اتصال آمن وللمشغّل المفوض، ولا تطبقه قبل مراجعة الراوتر واختبار الاستعادة.',
                'Secrets are sensitive. Reveal only over a secure connection to the authorized operator; do not apply before router review and recovery qualification.',
              )
            "
          />
          <UiInput
            v-if="selectedRouter.routeros_generation === 'V6'"
            id="router-ipsec-psk"
            v-model="ipsecSecret"
            type="password"
            dir="ltr"
            :disabled="busy || !secureContext"
            :label="t('سر IPsec المخصص للجهاز', 'Device-specific IPsec secret')"
          />
          <label class="flex gap-2 text-sm"
            ><input v-model="revealApproved" type="checkbox" :disabled="busy || !secureContext" />{{
              t('أوافق على عرض الأسرار مؤقتاً', 'I authorize temporary secret display')
            }}</label
          >
          <UiButton
            data-testid="router-connector-reveal"
            :disabled="!revealApproved || !secureContext"
            :loading="busy"
            @click="generatePreview(true)"
            >{{ t('إنشاء ملف الربط المحمي', 'Generate protected connector') }}</UiButton
          >
          <UiButton v-if="preview?.secret_included" variant="secondary" @click="preview = null">{{
            t('إخفاء الأسرار', 'Hide secrets')
          }}</UiButton>
        </div>
      </template>
      <template v-if="preview">
        <UiAlert
          tone="warning"
          :message="
            preview.secret_included
              ? t(
                  'ملف محمي يحتوي على أسرار. لا تطبقه قبل التأهيل والمراجعة.',
                  'Protected connector contains secrets. Do not apply without qualification and review.',
                )
              : t(
                  'معاينة غير صالحة للتنفيذ المباشر: الأسرار محجوبة والتأهيل الميداني ومراجعة إعدادات الجهاز لازمان قبل التطبيق.',
                  'Preview is not executable as-is: secrets are redacted, and physical qualification and operator review are required before application.',
                )
          "
        />
        <ul v-if="preview.missing_inputs.length" class="list-inside list-disc text-sm" dir="ltr">
          <li v-for="input in preview.missing_inputs" :key="input">{{ input }}</li>
        </ul>
        <p v-for="reason in preview.global_listener_review_reasons" :key="reason" class="text-xs">
          {{ reason }}
        </p>
        <label for="router-onboarding-script" class="text-sm font-semibold">{{
          t('معاينة أوامر الربط', 'Onboarding command preview')
        }}</label>
        <textarea
          id="router-onboarding-script"
          readonly
          dir="ltr"
          :value="preview.onboarding_script"
          class="w-full rounded-lg border p-3 font-mono text-xs"
          rows="8"
        />
        <label for="router-rollback-script" class="text-sm font-semibold">{{
          t('معاينة التراجع (تتطلب التحقق)', 'Rollback preview (requires verification)')
        }}</label>
        <textarea
          id="router-rollback-script"
          readonly
          dir="ltr"
          :value="preview.rollback_script"
          class="w-full rounded-lg border p-3 font-mono text-xs"
          rows="6"
        />
      </template>
    </div>
  </BaseCard>
</template>
