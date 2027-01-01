<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  changeFieldText,
  partnerChanges,
  requestUuid,
  statusText,
  submitChange,
  type Change,
  type ChangeField,
} from '../../../api/onboarding';
import type { Locale } from '../../../i18n/messages';

const props = defineProps<{ authToken: string; locale: Locale }>();
const ar = computed(() => props.locale === 'ar');
const t = (a: string, e: string) => (ar.value ? a : e);
const busy = ref(false);
const error = ref('');
const message = ref('');
const requests = ref<Change[]>([]);
const partners = ref<Awaited<ReturnType<typeof partnerChanges>>['partners']>([]);
const networks = ref<Awaited<ReturnType<typeof partnerChanges>>['networks']>([]);
const loaded = ref(false);
const page = ref(1);
const lastPage = ref(1);
const form = reactive<{
  partner_id: number | null;
  network_id: number | null;
  field: ChangeField;
  proposed_value: string;
  reason: string;
}>({
  partner_id: null,
  network_id: null,
  field: 'display_name_ar',
  proposed_value: '',
  reason: '',
});
const availableNetworks = computed(() =>
  networks.value.filter((n) => n.partner_id === form.partner_id),
);
const fields = computed<ChangeField[]>(() =>
  form.network_id === null ? ['display_name_ar', 'display_name_en'] : ['name', 'location_label'],
);
watch(
  () => form.partner_id,
  () => {
    form.network_id = null;
    form.field = 'display_name_ar';
  },
);
watch(
  () => form.network_id,
  () => {
    form.field = fields.value[0]!;
  },
);
let idempotency = '';
async function run(operation: () => Promise<void>) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  message.value = '';
  try {
    await operation();
  } catch {
    error.value = t(
      'تعذر تنفيذ الطلب. تحقق من الصلاحيات والبيانات والطلبات المعلقة.',
      'Request failed. Check permissions, details and existing pending requests.',
    );
  } finally {
    busy.value = false;
  }
}
async function refresh(target = 1) {
  const result = await partnerChanges(props.authToken, target);
  requests.value = result.requests;
  partners.value = result.partners;
  networks.value = result.networks;
  page.value = result.page;
  lastPage.value = result.last_page;
  loaded.value = true;
}
const load = (target = 1) => run(() => refresh(target));
const submit = () =>
  run(async () => {
    if (form.partner_id === null) return;
    idempotency ||= requestUuid();
    await submitChange(props.authToken, {
      ...form,
      partner_id: form.partner_id,
      request_id: idempotency,
    });
    idempotency = '';
    form.proposed_value = '';
    form.reason = '';
    message.value = t(
      'تم تسجيل طلب للمراجعة. لم تتغير أي بيانات للشبكة.',
      'Request submitted for review. No network data changed.',
    );
    await refresh();
  });
watch(
  () => props.authToken,
  () => {
    requests.value = [];
    partners.value = [];
    networks.value = [];
    loaded.value = false;
    form.partner_id = null;
    form.proposed_value = '';
    form.reason = '';
    idempotency = '';
    error.value = '';
    message.value = '';
  },
);
</script>

<template>
  <section
    data-testid="partner-change-requests-panel"
    class="space-y-4 rounded-xl border bg-white p-5"
  >
    <h2 class="text-xl font-semibold">
      {{ t('طلبات تعديل بيانات الشريك والشبكة', 'Partner and network change requests') }}
    </h2>
    <p class="text-sm text-slate-600">
      {{
        t(
          'لا تعدّل هذه الطلبات البيانات مباشرة. تراجعها الإدارة ثم تنفذ التغيير المصرح به بشكل منفصل.',
          'Requests do not modify data directly. Administration reviews them and separately performs any authorized change.',
        )
      }}
    </p>
    <button
      type="button"
      :disabled="busy"
      class="rounded border px-4 py-2 disabled:opacity-50"
      @click="load()"
    >
      {{ t('عرض الطلبات والخيارات', 'Load requests and options') }}
    </button>
    <form
      v-if="loaded && partners.length"
      class="grid gap-3 md:grid-cols-2"
      @submit.prevent="submit"
    >
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('الشريك', 'Partner') }}
        <select v-model="form.partner_id" required class="rounded border p-2">
          <option disabled :value="null">{{ t('اختر', 'Select') }}</option>
          <option v-for="partner in partners" :key="partner.id" :value="partner.id">
            {{ ar ? partner.display_name_ar : partner.display_name_en }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('الشبكة (اختياري)', 'Network (optional)') }}
        <select v-model="form.network_id" class="rounded border p-2">
          <option :value="null">{{ t('بيانات الشريك', 'Partner details') }}</option>
          <option v-for="network in availableNetworks" :key="network.id" :value="network.id">
            {{ network.name }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('الحقل', 'Field') }}
        <select v-model="form.field" required class="rounded border p-2">
          <option v-for="field in fields" :key="field" :value="field">
            {{ changeFieldText(field, ar) }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('القيمة المقترحة', 'Proposed value')
        }}<input
          v-model.trim="form.proposed_value"
          required
          maxlength="160"
          class="rounded border p-2"
      /></label>
      <label class="flex flex-col gap-1 text-sm md:col-span-2"
        >{{ t('السبب', 'Reason')
        }}<textarea
          v-model.trim="form.reason"
          required
          maxlength="1000"
          class="rounded border p-2"
        />
      </label>
      <button
        type="submit"
        :disabled="busy || form.partner_id === null"
        class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
      >
        {{ t('إرسال للمراجعة', 'Submit for review') }}
      </button>
    </form>
    <p v-else-if="loaded" class="text-sm text-slate-600">
      {{ t('لا توجد صلاحيات شريك نشطة.', 'No active partner scope.') }}
    </p>
    <ul v-if="requests.length" class="space-y-2">
      <li v-for="item in requests" :key="item.id" class="space-y-1 rounded border p-3 text-sm">
        <p class="font-semibold">
          {{ changeFieldText(item.field, ar) }} — {{ statusText(item.status, ar) }}
        </p>
        <p>
          {{ t('الشريك', 'Partner') }} #{{ item.partner_id
          }}<span v-if="item.network_id">
            · {{ t('الشبكة', 'Network') }} #{{ item.network_id }}</span
          >
        </p>
        <p>{{ t('القيمة السابقة', 'Previous value') }}: {{ item.old_value || '—' }}</p>
        <p>{{ t('المقترحة', 'Proposed') }}: {{ item.proposed_value }}</p>
        <p>{{ item.reason }}</p>
      </li>
    </ul>
    <p v-else-if="loaded" role="status">{{ t('لا توجد طلبات.', 'No change requests.') }}</p>
    <div v-if="loaded && lastPage > 1" class="flex gap-2">
      <button
        type="button"
        :disabled="busy || page <= 1"
        class="rounded border px-3 py-2 disabled:opacity-50"
        @click="load(page - 1)"
      >
        {{ t('السابق', 'Previous') }}
      </button>
      <span class="self-center">{{ page }} / {{ lastPage }}</span>
      <button
        type="button"
        :disabled="busy || page >= lastPage"
        class="rounded border px-3 py-2 disabled:opacity-50"
        @click="load(page + 1)"
      >
        {{ t('التالي', 'Next') }}
      </button>
    </div>
    <p v-if="busy" role="status">{{ t('جاري التحميل…', 'Loading…') }}</p>
    <p v-if="message" role="status" class="rounded bg-teal-50 p-2 text-teal-900">{{ message }}</p>
    <p v-if="error" role="alert" class="rounded bg-red-50 p-2 text-red-800">{{ error }}</p>
  </section>
</template>
