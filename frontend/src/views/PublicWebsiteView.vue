<script setup lang="ts">
import {
  Building2,
  HelpCircle,
  LogIn,
  Search,
  ShieldCheck,
  Ticket,
  TrendingUp,
  UserPlus,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { DEFAULT_LANDING_THEME, type LandingThemeConfig } from '../design/landingTheme';
import {
  fetchLandingTheme,
  fetchPublicDiscovery,
  type PublicDiscoveryNetwork,
} from '../api/client';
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

const HEX_COLOR_RE = /^#[0-9a-fA-F]{6}$/;
function safeHex(val: string | undefined, fallback: string): string {
  return val && HEX_COLOR_RE.test(val.trim()) ? val.trim() : fallback;
}

const theme = ref<LandingThemeConfig>({ ...DEFAULT_LANDING_THEME });
const heroThemeStyle = computed(() => ({
  '--wr-hero-from': safeHex(theme.value.heroFrom, DEFAULT_LANDING_THEME.heroFrom),
  '--wr-hero-to': safeHex(theme.value.heroTo, DEFAULT_LANDING_THEME.heroTo),
  '--wr-accent-color': safeHex(theme.value.accentColor, DEFAULT_LANDING_THEME.accentColor),
  borderTopWidth: '4px',
  borderTopColor: safeHex(theme.value.accentColor, DEFAULT_LANDING_THEME.accentColor),
}));
const heroAccentBarStyle = computed(() => ({
  background: `linear-gradient(90deg, ${safeHex(theme.value.heroFrom, DEFAULT_LANDING_THEME.heroFrom)}, ${safeHex(theme.value.heroTo, DEFAULT_LANDING_THEME.heroTo)})`,
}));
const heroTitleAr = ref('كرت واحد يجمع شبكات الواي فاي المستقلة — ودخل إضافي لكل صاحب شبكة');
const heroTitleEn = ref(
  'One Unified Voucher Across Independent Wi-Fi Networks — Extra Revenue for Every Owner',
);
const heroSubtitleAr = ref(
  'فكرة المشروع: توحيد الكروت المستخدمة لشبكات الواي فاي عبر كرت موحد يعمل في جميع الشبكات المشاركة، مع بقاء كروتك المحلية مستقلة تماماً.',
);
const heroSubtitleEn = ref(
  'Unifying Wi-Fi network vouchers into one roaming card across participating networks while keeping local cards 100% independent.',
);

onMounted(async () => {
  try {
    const res = await fetchLandingTheme();
    if (res.theme) {
      theme.value = {
        themeId: res.theme.theme_id || DEFAULT_LANDING_THEME.themeId,
        heroFrom: res.theme.hero_from || DEFAULT_LANDING_THEME.heroFrom,
        heroTo: res.theme.hero_to || DEFAULT_LANDING_THEME.heroTo,
        accentColor: res.theme.accent_color || DEFAULT_LANDING_THEME.accentColor,
      };
      if (res.theme.hero_title_ar) heroTitleAr.value = res.theme.hero_title_ar;
      if (res.theme.hero_title_en) heroTitleEn.value = res.theme.hero_title_en;
      if (res.theme.hero_subtitle_ar) heroSubtitleAr.value = res.theme.hero_subtitle_ar;
      if (res.theme.hero_subtitle_en) heroSubtitleEn.value = res.theme.hero_subtitle_en;
    }
  } catch {
    // Keep default updatable theme when offline or in isolated tests
  }
});

const emit = defineEmits<{
  (e: 'open-guest-check'): void;
  (e: 'open-login'): void;
  (e: 'open-register-partner'): void;
}>();
</script>

<template>
  <div data-testid="public-website-view" class="space-y-6">
    <BaseCard
      data-testid="landing-themed-hero"
      :data-theme-id="theme.themeId"
      :style="heroThemeStyle"
      :title="locale === 'ar' ? heroTitleAr : heroTitleEn"
      :subtitle="locale === 'ar' ? heroSubtitleAr : heroSubtitleEn"
    >
      <div
        data-testid="landing-theme-accent-bar"
        class="mb-4 h-1.5 w-full rounded-full"
        :style="heroAccentBarStyle"
        aria-hidden="true"
      />
      <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-2">
          <StatusBadge
            tone="success"
            :label="locale === 'ar' ? 'طابع قابل للتحديث' : 'Updatable Brand Theme'"
          />
          <StatusBadge
            tone="info"
            :label="locale === 'ar' ? 'تسجيل لملاك الشبكات فقط' : 'Network Owners Only'"
          />
          <StatusBadge
            tone="neutral"
            :label="
              locale === 'ar'
                ? 'تحقق عبر البريد الإلكتروني + موافقة الإدارة'
                : 'Email OTP + Admin Approval'
            "
          />
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
          <UiButton
            data-testid="landing-login-btn"
            variant="secondary"
            size="md"
            @click="emit('open-login')"
          >
            <LogIn class="h-4 w-4" aria-hidden="true" />
            <span>{{ locale === 'ar' ? 'تسجيل الدخول' : 'Sign In' }}</span>
          </UiButton>
          <UiButton
            data-testid="landing-register-partner-btn"
            variant="primary"
            size="md"
            @click="emit('open-register-partner')"
          >
            <UserPlus class="h-4 w-4" aria-hidden="true" />
            <span>{{
              locale === 'ar'
                ? 'إنشاء حساب جديد (لملاك الشبكات فقط)'
                : 'Create Account (Network Owners Only)'
            }}</span>
          </UiButton>
        </div>
      </div>

      <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <TrendingUp class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{
              locale === 'ar' ? 'كيف يربح صاحب الشبكة؟' : 'How Network Owners Profit'
            }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'كل جيجابايت يستهلكه مستخدم زائر بكرت موحد على شبكتك يُحتسب لك كإيراد فوري بدقة دفترية، ويُصفّى شهرياً مباشرة إلى حسابك في العمقي.'
                : 'Every gigabyte consumed by a roaming visitor on your hotspot earns you verified per-GB revenue settled monthly to your Al-Omqi account.'
            }}
          </p>
        </article>
        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <ShieldCheck class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{
              locale === 'ar' ? 'استقلالية كاملة لكروتك المحلية' : 'Full Local Card Independence'
            }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'تستمر مبيعات كروتك المحلية كما هي دون أي تغيير، وتضيف دخلاً جديداً من الزوار والمتنقلين الذين يدخلون نطاق تغطية شبكتك.'
                : 'Your local hotspot cards continue unchanged while you earn additional income from roaming visitors entering your coverage area.'
            }}
          </p>
        </article>
        <article class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
          <h3 class="mb-2 flex items-center gap-2 text-sm font-bold text-slate-900">
            <Building2 class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ locale === 'ar' ? 'تفعيل موثّق بإشراف الإدارة' : 'Verified Onboarding' }}</span>
          </h3>
          <p class="text-xs leading-relaxed text-slate-600">
            {{
              locale === 'ar'
                ? 'التسجيل مخصص لملاك الشبكات فقط عبر التحقق برمز عبر البريد الإلكتروني ثم تأكيد الإدارة قبل تفعيل تسجيل الدخول.'
                : 'Registration is exclusively for network owners with email OTP verification and administrator confirmation before login is enabled.'
            }}
          </p>
        </article>
      </div>
    </BaseCard>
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
