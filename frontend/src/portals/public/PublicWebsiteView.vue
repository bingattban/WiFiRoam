<script setup lang="ts">
import { Building2, HelpCircle, MapPin, Search, ShieldCheck, Ticket } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { fetchPublicDiscovery, type PublicDiscoveryNetwork } from '../../api/client';
import PublicPackageCatalog from '../../features/onboarding/components/PublicPackageCatalog.vue';
import OnboardingPublicPanel from '../../features/onboarding/components/OnboardingPublicPanel.vue';
import BaseCard from '../../components/BaseCard.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { UiButton, UiInput, UiStatePanel } from '../../components/ui';
import { useThemeMode } from '../../composables/useThemeMode';
import { BRANDING_ASSETS } from '../../config/brandingAssets';
import { MESSAGES, type Locale } from '../../i18n/messages';

const props = defineProps<{
  locale: Locale;
}>();

const { isNightMode, themeBackgroundUrl } = useThemeMode();
const services = computed(() => MESSAGES[props.locale].services);
const discoverySearch = ref('');
const discoveryLoading = ref(false);
const discoveryError = ref<string | null>(null);
const discoveryNetworks = ref<PublicDiscoveryNetwork[]>([]);
const discoveryLoaded = ref(false);

async function searchParticipatingNetworks() {
  if (discoveryLoading.value) return;
  discoveryLoading.value = true;
  discoveryError.value = null;
  discoveryLoaded.value = false;
  discoveryNetworks.value = [];
  try {
    const res = await fetchPublicDiscovery(discoverySearch.value);
    discoveryNetworks.value = res.networks;
    discoveryLoaded.value = true;
  } catch {
    discoveryError.value = services.value.requestFailed;
  } finally {
    discoveryLoading.value = false;
  }
}

function clearDiscovery() {
  if (discoveryLoading.value) return;
  discoverySearch.value = '';
  discoveryNetworks.value = [];
  discoveryError.value = null;
  discoveryLoaded.value = false;
}

const emit = defineEmits<{
  (e: 'open-guest-check'): void;
}>();
</script>

<template>
  <div
    data-testid="public-website-view"
    :lang="locale"
    :dir="locale === 'ar' ? 'rtl' : 'ltr'"
    class="mx-auto max-w-6xl space-y-6"
  >
    <!-- Hero section with official Day/Night themed skyline banner and brand emblem -->
    <section
      class="relative overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"
      data-testid="public-hero-banner"
    >
      <img
        :src="themeBackgroundUrl"
        :alt="locale === 'ar' ? 'خلفية تجوال واي فاي' : 'Wi-Fi Roam skyline backdrop'"
        data-testid="hero-theme-image"
        class="pointer-events-none absolute inset-0 h-full w-full object-cover object-center"
      />
      <div
        class="pointer-events-none absolute inset-0"
        :class="
          isNightMode
            ? 'bg-gradient-to-t from-slate-950/92 via-slate-950/75 to-slate-900/55'
            : 'bg-gradient-to-t from-white/95 via-white/85 to-teal-50/60'
        "
      />
      <div class="relative z-10 grid items-center gap-6 p-5 sm:p-8 md:grid-cols-[1fr_auto]">
        <div class="space-y-4">
          <h1
            class="text-2xl font-bold leading-tight sm:text-3xl"
            :class="isNightMode ? 'text-white' : 'text-slate-900'"
          >
            {{
              locale === 'ar'
                ? 'تجوال واي فاي — كرت واحد، شبكات متعددة'
                : 'Wi-Fi Roam — One voucher, many networks'
            }}
          </h1>
          <p
            class="max-w-2xl text-sm leading-relaxed sm:text-base"
            :class="isNightMode ? 'text-slate-100' : 'text-slate-800'"
          >
            {{
              locale === 'ar'
                ? 'استخدم كرت التجوال الموحد عبر الشبكات المحلية المستقلة المشاركة، مع احتساب الاستخدام الفعلي والحفاظ على استقلال كل شبكة.'
                : 'Use a unified roaming voucher across participating independent Wi-Fi networks, with actual usage accounting and local network independence.'
            }}
          </p>
          <div class="flex flex-wrap gap-2">
            <StatusBadge
              tone="success"
              :label="locale === 'ar' ? 'بدون حساب إلزامي' : 'No Account Required'"
            />
            <StatusBadge
              tone="neutral"
              :label="locale === 'ar' ? 'تعايش محلي كامل' : 'Full Local Coexistence'"
            />
          </div>
          <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            <UiButton
              data-testid="public-check-voucher-cta"
              variant="primary"
              size="lg"
              @click="emit('open-guest-check')"
            >
              <Ticket class="h-4 w-4" aria-hidden="true" />
              {{ locale === 'ar' ? 'التحقق من رصيد الكرت' : 'Check Voucher Balance' }}
            </UiButton>
            <a
              href="#participating-networks"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-teal-700 bg-white/95 px-4 text-sm font-semibold text-teal-800 shadow-xs hover:bg-teal-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-700"
            >
              <Search class="h-4 w-4" aria-hidden="true" />
              {{ locale === 'ar' ? 'استكشف الشبكات المشاركة' : 'Explore participating networks' }}
            </a>
          </div>
        </div>
        <div
          class="wr-logo-frame hidden h-28 w-28 items-center justify-center overflow-hidden rounded-2xl border border-teal-200 p-2 shadow-md md:flex"
        >
          <img
            :src="BRANDING_ASSETS.logo"
            :alt="locale === 'ar' ? 'شعار تجوال واي فاي' : 'Wi-Fi Roam Logo'"
            class="h-full w-full object-contain"
          />
        </div>
      </div>
    </section>

    <div class="grid gap-4 md:grid-cols-2">
      <article class="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="inline-flex rounded-lg bg-teal-50 p-3 text-wr-primary">
          <Ticket class="h-6 w-6" aria-hidden="true" />
        </div>
        <h2 class="text-lg font-semibold text-slate-900">
          {{ locale === 'ar' ? 'لمستخدمي الكروت الموحدة' : 'For unified voucher users' }}
        </h2>
        <p class="text-sm leading-relaxed text-slate-600">
          {{
            locale === 'ar'
              ? 'استخدم الكرت الموحد مباشرة على أي شبكة شريكة مشاركة وتابع رصيدك بالـ GB العشري والوقت المتبقي بدون تسجيل حساب.'
              : 'Connect on participating hotspots and check remaining decimal-GB allowance and validity without creating an account.'
          }}
        </p>
      </article>
      <article class="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="inline-flex rounded-lg bg-teal-50 p-3 text-wr-primary">
          <Building2 class="h-6 w-6" aria-hidden="true" />
        </div>
        <h2 class="text-lg font-semibold text-slate-900">
          {{ locale === 'ar' ? 'لملاك الشبكات والشركاء' : 'For network owners and partners' }}
        </h2>
        <p class="text-sm leading-relaxed text-slate-600">
          {{
            locale === 'ar'
              ? 'حافظ على استقلال شبكتك المحلية وإعداداتها مع متابعة كشوف الاستحقاق الشهرية عبر بوابة الشريك للقراءة فقط. تواصل مع الدعم عبر القنوات المعتمدة للاستفسار عن الانضمام.'
              : 'Keep local network management independent while viewing monthly statements through the read-only partner portal. Contact approved support channels about participation.'
          }}
        </p>
      </article>
    </div>

    <BaseCard
      :title="locale === 'ar' ? 'كيف يُحتسب العائد للشبكات؟' : 'How partner settlements work'"
    >
      <p class="flex items-start gap-3 text-sm leading-relaxed text-slate-600">
        <ShieldCheck class="h-5 w-5 shrink-0 text-wr-primary" aria-hidden="true" />
        <span>
          {{
            locale === 'ar'
              ? 'تعتمد التسويات على الاستخدام المؤكد وفق سجلات المحاسبة المعتمدة. تُفصل الأرصدة المعلقة عن المستحقات النهائية بالريال اليمني (YER).'
              : 'Settlements use confirmed usage from authoritative accounting records. Pending amounts remain separate from final entitlements in YER.'
          }}
        </span>
      </p>
    </BaseCard>

    <!-- Stitch UI-002: real public directory, not sample locations or invented eligibility. -->
    <section id="participating-networks" class="scroll-mt-24 space-y-3">
      <h2 class="text-xl font-semibold text-slate-900">{{ services.discoveryTitle }}</h2>
      <p class="text-sm text-slate-600">{{ services.discoverySubtitle }}</p>
      <form
        class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:flex-row sm:items-end sm:p-5"
        @submit.prevent="searchParticipatingNetworks"
      >
        <div class="min-w-0 flex-1">
          <UiInput
            id="public-discovery-search-input"
            v-model="discoverySearch"
            data-testid="public-discovery-search"
            type="search"
            :disabled="discoveryLoading"
            :label="locale === 'ar' ? 'البحث بالاسم أو الرمز' : 'Search by name or code'"
            :placeholder="services.discoverySearchPlaceholder"
          />
        </div>
        <div class="grid grid-cols-2 gap-2">
          <UiButton variant="secondary" :disabled="discoveryLoading" @click="clearDiscovery">
            {{ locale === 'ar' ? 'مسح' : 'Clear' }}
          </UiButton>
          <UiButton data-testid="public-discovery-btn" type="submit" :loading="discoveryLoading">
            <Search class="h-4 w-4" aria-hidden="true" />
            {{ services.discoverySearchButton }}
          </UiButton>
        </div>
      </form>

      <UiStatePanel
        v-if="discoveryLoading"
        state="loading"
        :title="locale === 'ar' ? 'جارٍ تحميل الشبكات...' : 'Loading networks…'"
      />
      <UiStatePanel
        v-else-if="discoveryError"
        state="error"
        :title="discoveryError"
        :action-label="locale === 'ar' ? 'إعادة المحاولة' : 'Retry'"
        @action="searchParticipatingNetworks"
      />
      <div
        v-else-if="discoveryNetworks.length"
        data-testid="public-discovery-results"
        class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
      >
        <div class="border-b border-slate-200 px-4 py-3 text-sm text-slate-600" role="status">
          {{ locale === 'ar' ? 'الشبكات المعروضة:' : 'Networks displayed:' }}
          <bdi>{{ discoveryNetworks.length }}</bdi>
        </div>
        <ul class="divide-y divide-slate-200">
          <li
            v-for="net in discoveryNetworks"
            :key="net.network_code"
            class="grid gap-2 px-4 py-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-center"
          >
            <div class="min-w-0">
              <p class="break-words font-semibold text-slate-900">{{ net.network_name }}</p>
              <p class="break-words text-xs text-slate-600">
                <bdi>{{ net.network_code }}</bdi>
              </p>
            </div>
            <div class="flex min-w-0 items-start gap-2 text-sm text-slate-600">
              <MapPin class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
              <div class="min-w-0 break-words">
                {{
                  net.location_label ||
                  (locale === 'ar' ? 'المنطقة غير منشورة' : 'Location not published')
                }}
                <p class="text-xs">
                  {{ locale === 'ar' ? net.partner_name_ar : net.partner_name_en }}
                </p>
              </div>
            </div>
            <StatusBadge
              tone="success"
              :label="locale === 'ar' ? 'شبكة مشاركة' : 'Participating network'"
            />
          </li>
        </ul>
      </div>
      <UiStatePanel
        v-else
        state="empty"
        :title="
          discoveryLoaded
            ? locale === 'ar'
              ? 'لا توجد شبكات مطابقة'
              : 'No matching networks'
            : services.discoveryEmpty
        "
      />
    </section>

    <PublicPackageCatalog :locale="locale" />
    <OnboardingPublicPanel :locale="locale" />

    <footer
      class="flex items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600"
    >
      <HelpCircle class="h-5 w-5 shrink-0 text-wr-primary" aria-hidden="true" />
      {{
        locale === 'ar'
          ? 'للمساعدة، راجع نقطة بيع الكرت أو قناة الدعم المعتمدة. لا تشارك كلمة مرور كرتك مع أي طرف غير مخول.'
          : 'For assistance, contact your voucher point of sale or an approved support channel. Never share voucher credentials with unauthorized parties.'
      }}
    </footer>
  </div>
</template>
