<script setup lang="ts">
import { Building2, HelpCircle, Search, ShieldCheck, Ticket } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { fetchPublicDiscovery, type PublicDiscoveryNetwork } from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { UiAlert, UiButton, UiInput } from '../components/ui';
import { MESSAGES, type Locale } from '../i18n/messages';

const props = defineProps<{
  locale: Locale;
}>();

const services = computed(() => MESSAGES[props.locale].services);
const discoverySearch = ref('');
const discoveryLoading = ref(false);
const discoveryError = ref<string | null>(null);
const discoveryNetworks = ref<PublicDiscoveryNetwork[]>([]);
const discoveryLoaded = ref(false);

async function searchParticipatingNetworks() {
  discoveryLoading.value = true;
  discoveryError.value = null;
  try {
    const res = await fetchPublicDiscovery(discoverySearch.value);
    discoveryNetworks.value = res.networks;
    discoveryLoaded.value = true;
  } catch (err) {
    discoveryError.value = err instanceof Error ? err.message : services.value.requestFailed;
  } finally {
    discoveryLoading.value = false;
  }
}

const emit = defineEmits<{
  (e: 'open-guest-check'): void;
}>();
</script>

<template>
  <div data-testid="public-website-view" class="space-y-6">
    <BaseCard
      :title="
        locale === 'ar'
          ? 'تجوال واي فاي — شبكة التجوال الموحد للواي فاي المستقل'
          : 'Wi-Fi Roam — Unified Independent Wi-Fi Roaming Platform'
      "
      :subtitle="
        locale === 'ar'
          ? 'كرت واحد يعمل عبر شبكات الشركاء المشاركين بدون إنشاء حساب إلزامي، مع تعايش كامل للشبكات المحلية.'
          : 'One unified voucher across participating independent partner networks with zero mandatory registration and full local coexistence.'
      "
    >
      <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-2">
          <StatusBadge
            tone="success"
            :label="locale === 'ar' ? 'بدون حساب إلزامي' : 'No Account Required'"
          />
          <StatusBadge
            tone="info"
            :label="locale === 'ar' ? '3 أنماط كروت موحدة' : '3 Unified Credential Modes'"
          />
          <StatusBadge
            tone="neutral"
            :label="locale === 'ar' ? 'تعايش محلي كامل' : 'Full Local Coexistence'"
          />
        </div>
        <UiButton
          data-testid="public-check-voucher-cta"
          variant="primary"
          size="md"
          @click="emit('open-guest-check')"
        >
          <Ticket class="h-4 w-4" aria-hidden="true" />
          <span>{{ locale === 'ar' ? 'افحص رصيد كرتك الآن' : 'Check Voucher Balance' }}</span>
        </UiButton>
      </div>

      <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <Ticket class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ locale === 'ar' ? 'للمستخدمين والزوار' : 'For Guests & Roaming Users' }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'استخدم الكرت الموحد مباشرة على أي شبكة شريكة مشاركة وتابع رصيدك بالـ GB العشري والوقت المتبقي بدون تسجيل حساب أو بريد إلكتروني.'
                : 'Connect directly on any participating partner hotspot and inspect remaining decimal-GB allowance and validity with zero account sign-up.'
            }}
          </p>
        </article>

        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <Building2 class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ locale === 'ar' ? 'انضمام شركاء الشبكات' : 'Partner Participation' }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'تبقى كروت شبكتك المحلية وإعدادات MikroTik الخاصة بك دون أي مساس، مع كشوف استحقاق شهرية شفافة وموثقة ببصمة SHA-256.'
                : 'Your existing local MikroTik hotspot cards remain completely untouched while you earn transparent monthly settlements backed by SHA-256 archives.'
            }}
          </p>
        </article>

        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <HelpCircle class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ locale === 'ar' ? 'الدعم والشفافية' : 'Public Support & Privacy' }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'للمساعدة في الكروت أو الانضمام كشريك، تواصل مع فريق دعم تجوال واي فاي عبر القنوات الرسمية المعتمدة. لا تُنشر أي بيانات خاصة للشركاء أو الشبكات هنا.'
                : 'For voucher assistance or partner onboarding, contact official Wi-Fi Roam support channels. No confidential partner or administrative records are exposed publicly.'
            }}
          </p>
        </article>
      </div>

      <UiAlert
        tone="info"
        class="mt-4"
        :message="
          locale === 'ar'
            ? 'موقع المعلومات العام ضمن النطاق المعتمد للإصدار؛ تبقى المزايا التسويقية المتقدمة لاحقة.'
            : 'Public information website within approved release scope; advanced marketing extensions follow in later releases.'
        "
      >
        <ShieldCheck class="h-4 w-4" aria-hidden="true" />
      </UiAlert>
    </BaseCard>

    <BaseCard :title="services.discoveryTitle" :subtitle="services.discoverySubtitle">
      <div class="mb-4 flex flex-wrap items-end gap-3">
        <div class="min-w-[220px] flex-1">
          <UiInput
            id="public-discovery-search-input"
            v-model="discoverySearch"
            data-testid="public-discovery-search"
            :label="services.discoveryTitle"
            :placeholder="services.discoverySearchPlaceholder"
          />
        </div>
        <UiButton
          data-testid="public-discovery-btn"
          variant="primary"
          size="md"
          :loading="discoveryLoading"
          @click="searchParticipatingNetworks"
        >
          <Search class="h-4 w-4" aria-hidden="true" />
          <span>{{ services.discoverySearchButton }}</span>
        </UiButton>
      </div>

      <UiAlert v-if="discoveryError" tone="danger" :message="discoveryError" class="mb-3" />

      <div
        v-if="discoveryNetworks.length > 0"
        data-testid="public-discovery-results"
        class="grid grid-cols-1 gap-3 md:grid-cols-2"
      >
        <article
          v-for="net in discoveryNetworks"
          :key="net.network_code"
          class="rounded-xl border border-slate-200 bg-white p-3 text-xs"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="font-bold text-slate-900">{{ net.network_name }}</span>
            <StatusBadge tone="success" :label="net.network_code" />
          </div>
          <p class="mt-1 text-slate-600">
            {{ locale === 'ar' ? net.partner_name_ar : net.partner_name_en }}
            <span v-if="net.location_label"> — {{ net.location_label }}</span>
          </p>
        </article>
      </div>
      <p v-else class="text-xs text-slate-500">
        {{ discoveryLoaded ? services.emptyAnomalies : services.discoveryEmpty }}
      </p>
    </BaseCard>
  </div>
</template>
