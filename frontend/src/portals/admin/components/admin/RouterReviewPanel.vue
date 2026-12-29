<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { fetchAdminRouters, type PartnerRouterItem } from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import { UiButton, UiSelect, UiAlert } from '../../../../components/ui';

const props = defineProps<{ authToken: string; locale: 'ar' | 'en' }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
type Review = { id: number; goal: string; status: string; evidence_json: string | null };
type Revision = {
  id: number;
  version: number;
  sha256: string;
  created_at: string;
  desired_json: string;
};
type Profile = {
  id: number;
  profile_name: string;
  external_drift_detected: boolean | number;
  last_verified_at_utc: string | null;
  desired_release_id: number | null;
  observed_release_id: number | null;
  deployment_status: string;
};
type State = {
  revision_state: string;
  desired: Record<string, string | number>;
  revisions: Revision[];
  reviews: Review[];
  evidence: {
    contact: { availability_state: string; last_verified_contact_utc: string | null };
    hotspot_profiles: Profile[];
  };
};
const routers = ref<PartnerRouterItem[]>([]);
const selected = ref('');
const state = ref<State | null>(null);
const busy = ref(false);
const error = ref('');
const message = ref('');
const goal = ref('RECONNECT');
let pendingRequest: { router: string; goal: string; id: string } | null = null;
const options = computed(() =>
  routers.value.map((r) => ({ value: String(r.id), label: r.nas_identifier })),
);
async function call<T>(path: string, body?: object): Promise<T> {
  const result = await fetch('/api/v1/admin/' + path, {
    method: body ? 'POST' : 'GET',
    headers: {
      Accept: 'application/json',
      Authorization: 'Bearer ' + props.authToken,
      'Content-Type': 'application/json',
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  if (!result.ok) throw new Error(String(result.status));
  return (await result.json()).data as T;
}
async function run(action: () => Promise<void>) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  message.value = '';
  try {
    await action();
  } catch {
    error.value = t(
      'تعذر إتمام العملية. أعد المحاولة أو راجع صلاحياتك.',
      'Operation failed. Retry or verify your permissions.',
    );
  } finally {
    busy.value = false;
  }
}
async function loadState() {
  const id = selected.value;
  state.value = null;
  if (id) {
    const result = await call<State>('routers/' + id + '/configuration-review');
    if (selected.value === id) state.value = result;
  }
}
async function inventory() {
  await run(async () => {
    routers.value = await fetchAdminRouters(props.authToken);
  });
}
watch(selected, () => {
  state.value = null;
  pendingRequest = null;
  void run(loadState);
});
function capture() {
  void run(async () => {
    await call('routers/' + selected.value + '/configuration-revisions', {});
    await loadState();
    message.value = t(
      'تم حفظ لقطة الإعداد المطلوب مركزياً.',
      'Desired configuration snapshot recorded.',
    );
  });
}
function requestReview() {
  void run(async () => {
    if (
      !pendingRequest ||
      pendingRequest.router !== selected.value ||
      pendingRequest.goal !== goal.value
    ) {
      pendingRequest = { router: selected.value, goal: goal.value, id: crypto.randomUUID() };
    }
    await call('routers/' + selected.value + '/recovery-reviews', {
      request_id: pendingRequest.id,
      goal: goal.value,
    });
    pendingRequest = null;
    await loadState();
    message.value = t(
      'سُجل طلب المراجعة فقط؛ لم يُرسل أي أمر للراوتر.',
      'Review requested; no router command was sent.',
    );
  });
}
function review(id: number, action: string) {
  void run(async () => {
    await call('routers/' + selected.value + '/recovery-reviews/' + id, { action });
    await loadState();
  });
}
function downloadCatalog() {
  void run(async () => {
    const result = await call<{ filename: string; html: string }>(
      'hotspot/catalog?locale=' + props.locale,
    );
    const url = URL.createObjectURL(new Blob([result.html], { type: 'text/html;charset=utf-8' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = result.filename;
    anchor.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    message.value = t(
      'تم إنشاء نسخة دليل للمراجعة. لم تُنشر إلى الميكروتك.',
      'Catalog snapshot created. Not deployed to MikroTik.',
    );
  });
}
void inventory();
</script>

<template>
  <BaseCard
    :title="
      t(
        'إصدارات إعدادات الراوتر ومراجعة الاستعادة',
        'Router configuration revisions and recovery review',
      )
    "
  >
    <p class="text-sm text-slate-600">
      {{
        t(
          'لقطات الإعداد المركزي منفصلة عن حالة الجهاز. لا يتم إصلاح الانحراف أو استعادة الإعدادات تلقائياً.',
          'Central desired snapshots are separate from device observations. Drift and recovery do not trigger automatic changes.',
        )
      }}
    </p>
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiAlert v-if="message" tone="success" :message="message" />
    <div class="flex flex-wrap items-end gap-3">
      <UiSelect
        id="router-review-device"
        v-model="selected"
        :label="t('الجهاز', 'Router')"
        :options="options"
        :disabled="busy"
      />
      <UiButton variant="secondary" :disabled="busy" @click="inventory">{{
        t('تحديث الأجهزة', 'Refresh routers')
      }}</UiButton>
      <UiButton variant="secondary" :disabled="busy || !selected" @click="run(loadState)">{{
        t('إعادة تحميل الأدلة', 'Reload evidence')
      }}</UiButton>
    </div>
    <template v-if="state">
      <div class="space-y-2 rounded-lg border p-3">
        <h3 class="font-semibold">
          {{ t('الإعداد المطلوب مركزياً', 'Central desired configuration') }}
        </h3>
        <p>{{ state.revision_state }}</p>
        <dl class="grid gap-2 sm:grid-cols-2">
          <div v-for="(value, key) in state.desired" :key="key" class="break-words text-sm">
            <dt>{{ key }}</dt>
            <dd class="font-medium">{{ value }}</dd>
          </div>
        </dl>
        <UiButton :disabled="busy" @click="capture">{{
          t('حفظ إصدار', 'Capture revision')
        }}</UiButton>
        <details v-for="revision in state.revisions" :key="revision.id" class="break-all text-sm">
          <summary>
            {{ t('الإصدار', 'Revision') }} {{ revision.version }} · {{ revision.created_at }}
          </summary>
          <p>SHA-256: {{ revision.sha256 }}</p>
          <pre class="overflow-auto whitespace-pre-wrap">{{
            JSON.stringify(JSON.parse(revision.desired_json), null, 2)
          }}</pre>
        </details>
      </div>
      <div class="space-y-2 rounded-lg border p-3">
        <h3 class="font-semibold">
          {{ t('أدلة الرصد المسجلة', 'Recorded observation evidence') }}
        </h3>
        <p>
          {{ state.evidence.contact.availability_state }} ·
          {{ state.evidence.contact.last_verified_contact_utc ?? '—' }}
        </p>
        <p class="text-sm">
          {{
            t(
              'لا يثبت الرصد اتصال المشترك أو تطابق إعداد الراوتر بالكامل.',
              'Contact does not establish subscriber connectivity or complete router configuration equality.',
            )
          }}
        </p>
        <p v-if="!state.evidence.hotspot_profiles.length">
          {{ t('لا توجد أدلة HotSpot مسجلة.', 'No recorded HotSpot evidence.') }}
        </p>
        <div
          v-for="profile in state.evidence.hotspot_profiles"
          :key="profile.id"
          class="border-t py-2 text-sm"
        >
          <strong>{{ profile.profile_name }}</strong>
          <p>{{ profile.deployment_status }} · {{ profile.last_verified_at_utc ?? '—' }}</p>
          <p>
            {{ t('الإصدار المطلوب / المرصود', 'Desired / observed release') }}:
            {{ profile.desired_release_id ?? '—' }} / {{ profile.observed_release_id ?? '—' }}
          </p>
          <p v-if="profile.external_drift_detected">
            {{ t('انحراف مرصود مسجل', 'Recorded observed drift') }}
          </p>
        </div>
      </div>
      <div class="space-y-2 rounded-lg border p-3">
        <h3 class="font-semibold">{{ t('طلبات مراجعة الاستعادة', 'Recovery review requests') }}</h3>
        <UiSelect
          id="router-review-goal"
          v-model="goal"
          :label="t('هدف المراجعة', 'Review goal')"
          :options="[
            { value: 'RECONNECT', label: t('إعادة الاتصال', 'Reconnect') },
            { value: 'RESTORE_REVIEW', label: t('مراجعة الاستعادة', 'Restore review') },
          ]"
          :disabled="busy"
        />
        <UiButton :disabled="busy" @click="requestReview">{{
          t('تسجيل طلب مراجعة', 'Record review request')
        }}</UiButton>
        <div
          v-for="job in state.reviews"
          :key="job.id"
          class="flex flex-wrap items-center gap-2 border-t py-2"
        >
          <p>#{{ job.id }} · {{ job.goal }} · {{ job.status }}</p>
          <UiButton
            variant="secondary"
            :disabled="busy || job.status === 'CANCELLED'"
            @click="review(job.id, 'REFRESH_EVIDENCE')"
            >{{ t('جمع الأدلة المسجلة', 'Refresh recorded evidence') }}</UiButton
          >
          <UiButton
            variant="secondary"
            :disabled="busy || job.status === 'CANCELLED'"
            @click="review(job.id, 'CANCEL')"
            >{{ t('إلغاء', 'Cancel') }}</UiButton
          >
        </div>
      </div>
    </template>
    <p v-else-if="!busy">
      {{ t('اختر جهازاً لعرض السجل.', 'Select a router to view its records.') }}
    </p>
    <section class="space-y-2 rounded-lg border p-3">
      <h3 class="font-semibold">{{ t('دليل HotSpot المحلي', 'Local HotSpot catalog') }}</h3>
      <p class="text-sm">
        {{
          t(
            'تصدير قائمة الشبكات والباقات المعتمدة ومواقع البيع المنشورة للمراجعة فقط. لا يعدل صفحة الدخول الأصلية.',
            'Export participating networks, approved packages and published sales locations for review only. The original login page is unchanged.',
          )
        }}
      </p>
      <UiButton variant="secondary" :disabled="busy" @click="downloadCatalog">{{
        t('تنزيل دليل HTML', 'Download HTML catalog')
      }}</UiButton>
    </section>
  </BaseCard>
</template>
