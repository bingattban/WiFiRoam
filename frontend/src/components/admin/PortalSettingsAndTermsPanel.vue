<script setup lang="ts">
import { Palette, RefreshCw, Save, ScrollText } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import {
  fetchLandingTheme,
  fetchPublicPartnerTerms,
  updateAdminLandingTheme,
  updateAdminPartnerTerms,
} from '../../api/client';
import { evaluateThemeContrast } from '../../design/landingTheme';
import type { Locale } from '../../i18n/messages';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton, UiInput } from '../ui';

const props = defineProps<{
  locale: Locale;
  authToken?: string;
  authorized?: boolean;
}>();

const isAr = computed(() => props.locale === 'ar');

const busy = ref(false);
const errorMsg = ref<string | null>(null);
const statusMsg = ref<string | null>(null);

const termsVersion = ref<number>(1);
const termsAr = ref('');
const termsEn = ref('');

const themeVersion = ref<number>(1);
const themeId = ref('emerald-network-v1');
const accentColor = ref('#0f766e');
const heroFrom = ref('#064e3b');
const heroTo = ref('#0f766e');
const heroTitleAr = ref('');
const heroTitleEn = ref('');
const heroSubtitleAr = ref('');
const heroSubtitleEn = ref('');

const contrastCheck = computed(() =>
  evaluateThemeContrast(heroFrom.value, heroTo.value, accentColor.value),
);

async function loadCurrentSettings() {
  busy.value = true;
  errorMsg.value = null;
  try {
    const [termsRes, themeRes] = await Promise.all([
      fetchPublicPartnerTerms(),
      fetchLandingTheme(),
    ]);
    if (termsRes) {
      termsVersion.value = termsRes.version;
      termsAr.value = termsRes.content_ar;
      termsEn.value = termsRes.content_en;
    }
    if (themeRes.theme) {
      themeVersion.value = themeRes.theme.version ?? 1;
      themeId.value = themeRes.theme.theme_id || 'emerald-network-v1';
      accentColor.value = themeRes.theme.accent_color || '#0f766e';
      heroFrom.value = themeRes.theme.hero_from || '#064e3b';
      heroTo.value = themeRes.theme.hero_to || '#0f766e';
      heroTitleAr.value = themeRes.theme.hero_title_ar || '';
      heroTitleEn.value = themeRes.theme.hero_title_en || '';
      heroSubtitleAr.value = themeRes.theme.hero_subtitle_ar || '';
      heroSubtitleEn.value = themeRes.theme.hero_subtitle_en || '';
    }
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'LOAD_SETTINGS_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleSaveTerms() {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const saved = await updateAdminPartnerTerms(props.authToken, termsAr.value, termsEn.value);
    termsVersion.value = saved.version;
    statusMsg.value = isAr.value
      ? `تم حفظ الشروط والأحكام بنجاح (الإصدار v${saved.version}) وسيظهر النص الجديد فوراً لملاك الشبكات عند التسجيل.`
      : `Partner terms saved (v${saved.version}) and now live on the registration page.`;
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'SAVE_TERMS_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleSaveTheme() {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const saved = await updateAdminLandingTheme(props.authToken, {
      theme_id: themeId.value,
      accent_color: accentColor.value,
      hero_from: heroFrom.value,
      hero_to: heroTo.value,
      hero_title_ar: heroTitleAr.value,
      hero_title_en: heroTitleEn.value,
      hero_subtitle_ar: heroSubtitleAr.value,
      hero_subtitle_en: heroSubtitleEn.value,
    });
    themeVersion.value = saved.version ?? themeVersion.value + 1;
    statusMsg.value = isAr.value
      ? `تم تحديث طابع ونصوص الصفحة التعريفية بنجاح (الإصدار v${themeVersion.value}).`
      : `Landing page theme & copy updated (v${themeVersion.value}).`;
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'SAVE_THEME_FAILED';
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  void loadCurrentSettings();
});
</script>

<template>
  <BaseCard
    v-if="authorized !== false"
    data-testid="admin-portal-settings-and-terms"
    :title="
      isAr
        ? 'إدارة الشروط والأحكام وطابع الصفحة التعريفية'
        : 'Partner Terms & Landing Page Branding'
    "
    :subtitle="
      isAr
        ? 'حدّث نص الشروط والأحكام (مع حفظ رقم الإصدار لكل موافقة مالك شبكة) أو عدّل ألوان وعناوين الصفحة الرئيسية مباشرةً بدون إعادة نشر.'
        : 'Edit Network Owner Terms & Conditions (with automatic version tracking) and customize Landing Page colors and headlines live.'
    "
  >
    <div class="mb-4 flex justify-end">
      <UiButton variant="secondary" size="sm" :disabled="busy" @click="loadCurrentSettings">
        <RefreshCw class="h-4 w-4" aria-hidden="true" />
        <span>{{ isAr ? 'تحديث البيانات' : 'Reload' }}</span>
      </UiButton>
    </div>

    <UiAlert v-if="errorMsg" tone="danger" class="mb-3" :message="errorMsg" />
    <UiAlert v-if="statusMsg" tone="success" class="mb-3" :message="statusMsg" />

    <div class="grid gap-6 lg:grid-cols-2">
      <!-- Terms & Conditions Editor -->
      <div class="space-y-3 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
        <div class="flex items-center justify-between gap-2">
          <div class="flex items-center gap-2 font-bold text-slate-900">
            <ScrollText class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{
              isAr ? 'الشروط والأحكام (لملاك الشبكات)' : 'Network Owner Terms & Conditions'
            }}</span>
          </div>
          <StatusBadge tone="info" :label="`v${termsVersion}`" />
        </div>

        <div>
          <label for="admin-terms-ar" class="mb-1 block text-xs font-semibold text-slate-700">
            {{ isAr ? 'نص الشروط والأحكام (العربية)' : 'Terms Text (Arabic)' }}
          </label>
          <textarea
            id="admin-terms-ar"
            v-model="termsAr"
            rows="6"
            class="w-full rounded-lg border border-slate-300 bg-white p-2.5 text-xs text-slate-900 focus:border-wr-primary focus:outline-none"
          />
        </div>

        <div>
          <label for="admin-terms-en" class="mb-1 block text-xs font-semibold text-slate-700">
            {{
              isAr ? 'نص الشروط والأحكام (الإنجليزية - اختياري)' : 'Terms Text (English - Optional)'
            }}
          </label>
          <textarea
            id="admin-terms-en"
            v-model="termsEn"
            rows="4"
            dir="ltr"
            class="w-full rounded-lg border border-slate-300 bg-white p-2.5 text-xs text-slate-900 focus:border-wr-primary focus:outline-none"
          />
        </div>

        <UiButton
          variant="primary"
          size="sm"
          :disabled="busy || !authToken"
          @click="handleSaveTerms"
        >
          <Save class="h-4 w-4" aria-hidden="true" />
          <span>{{ isAr ? 'حفظ الشروط وإصدار نسخة جديدة' : 'Save Terms (New Version)' }}</span>
        </UiButton>
      </div>

      <!-- Landing Page Theme & Copy Editor -->
      <div class="space-y-3 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
        <div class="flex items-center justify-between gap-2">
          <div class="flex items-center gap-2 font-bold text-slate-900">
            <Palette class="h-4 w-4 text-wr-primary" aria-hidden="true" />
            <span>{{ isAr ? 'طابع وعناوين الصفحة التعريفية' : 'Landing Page Theme & Copy' }}</span>
          </div>
          <StatusBadge tone="neutral" :label="`v${themeVersion}`" />
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
          <UiInput
            id="admin-theme-id"
            v-model="themeId"
            :label="isAr ? 'معرّف الطابع (Theme ID)' : 'Theme ID'"
            dir="ltr"
          />
          <div>
            <label for="admin-accent-color" class="mb-1 block text-xs font-semibold text-slate-700">
              {{ isAr ? 'اللون الأساسي (Accent)' : 'Accent Color' }}
            </label>
            <div class="flex items-center gap-2">
              <input
                id="admin-accent-color"
                v-model="accentColor"
                type="color"
                class="h-9 w-12 cursor-pointer rounded border border-slate-300"
              />
              <input
                v-model="accentColor"
                type="text"
                dir="ltr"
                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-mono text-xs"
              />
            </div>
          </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label for="admin-hero-from" class="mb-1 block text-xs font-semibold text-slate-700">
              {{ isAr ? 'لون بداية التدرج' : 'Hero Gradient Start' }}
            </label>
            <div class="flex items-center gap-2">
              <input
                id="admin-hero-from"
                v-model="heroFrom"
                type="color"
                class="h-9 w-12 cursor-pointer rounded border border-slate-300"
              />
              <input
                v-model="heroFrom"
                type="text"
                dir="ltr"
                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-mono text-xs"
              />
            </div>
          </div>
          <div>
            <label for="admin-hero-to" class="mb-1 block text-xs font-semibold text-slate-700">
              {{ isAr ? 'لون نهاية التدرج' : 'Hero Gradient End' }}
            </label>
            <div class="flex items-center gap-2">
              <input
                id="admin-hero-to"
                v-model="heroTo"
                type="color"
                class="h-9 w-12 cursor-pointer rounded border border-slate-300"
              />
              <input
                v-model="heroTo"
                type="text"
                dir="ltr"
                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-mono text-xs"
              />
            </div>
          </div>
        </div>

        <UiInput
          id="admin-hero-title-ar"
          v-model="heroTitleAr"
          :label="isAr ? 'العنوان الرئيسي للصفحة (العربية)' : 'Hero Headline (Arabic)'"
        />
        <UiInput
          id="admin-hero-subtitle-ar"
          v-model="heroSubtitleAr"
          :label="isAr ? 'الوصف المختصر للفكرة (العربية)' : 'Hero Subtitle (Arabic)'"
        />

        <!-- Live Theme Preview & WCAG 2.1 Contrast Check -->
        <div
          data-testid="landing-theme-wcag-preview"
          class="space-y-2 rounded-xl border border-slate-200 bg-white p-3"
        >
          <div
            class="rounded-lg p-3 text-white"
            :style="{ background: `linear-gradient(135deg, ${heroFrom}, ${heroTo})` }"
          >
            <p class="text-xs font-bold">
              {{
                heroTitleAr ||
                (isAr ? 'معاينة التدرج اللوني للصفحة الرئيسية' : 'Landing Hero Gradient Preview')
              }}
            </p>
            <p class="mt-0.5 text-[11px] opacity-90">
              {{
                heroSubtitleAr ||
                (isAr
                  ? 'نص تجريبي لفحص وضوح القراءة فوق الألوان المختارة'
                  : 'Sample white text to verify contrast readability')
              }}
            </p>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
            <StatusBadge
              :tone="
                contrastCheck.passesAA
                  ? 'success'
                  : contrastCheck.passesLargeAA
                    ? 'warning'
                    : 'danger'
              "
              :label="
                contrastCheck.passesAA
                  ? isAr
                    ? `تباين WCAG AA ممتاز (${contrastCheck.minRatio}:1)`
                    : `WCAG AA Pass (${contrastCheck.minRatio}:1)`
                  : isAr
                    ? `تباين منخفض (${contrastCheck.minRatio}:1) — يُنصح بتغميق الألوان`
                    : `Low contrast (${contrastCheck.minRatio}:1) — darken colors`
              "
            />
            <span class="font-mono text-slate-500" dir="ltr">
              From {{ contrastCheck.heroFromRatio }}:1 | To {{ contrastCheck.heroToRatio }}:1 |
              Accent {{ contrastCheck.accentRatio }}:1
            </span>
          </div>
        </div>

        <UiButton
          variant="primary"
          size="sm"
          :disabled="busy || !authToken"
          @click="handleSaveTheme"
        >
          <Save class="h-4 w-4" aria-hidden="true" />
          <span>{{ isAr ? 'حفظ طابع الصفحة الرئيسية' : 'Save Landing Theme' }}</span>
        </UiButton>
      </div>
    </div>
  </BaseCard>
</template>
