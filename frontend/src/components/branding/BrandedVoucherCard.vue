<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  resolvePackageTierAsset,
  type VisualTier,
  type VoucherTierKey,
} from '../../config/brandingAssets';
import type { Locale } from '../../i18n/messages';

const props = withDefaults(
  defineProps<{
    locale?: Locale;
    visualTier?: VisualTier | string | null;
    tier?: VoucherTierKey | null;
    code?: string | null;
    nameAr?: string | null;
    nameEn?: string | null;
    validitySeconds?: number | null;
    packageModel?: string | null;
    pillText?: string;
    primaryText?: string;
    secondaryText?: string;
    badgeText?: string;
    serialText?: string;
    monoPrimary?: boolean;
  }>(),
  {
    locale: 'ar',
    visualTier: null,
    tier: null,
    code: null,
    nameAr: null,
    nameEn: null,
    validitySeconds: null,
    packageModel: null,
    pillText: '',
    primaryText: '',
    secondaryText: '',
    badgeText: '',
    serialText: '',
    monoPrimary: false,
  },
);

const useFallback = ref(false);

const tierAsset = computed(() =>
  resolvePackageTierAsset({
    visualTier: props.visualTier,
    tier: props.tier,
  }),
);

watch(
  () => tierAsset.value.url,
  () => {
    useFallback.value = false;
  },
);

const effectiveSrc = computed(() =>
  useFallback.value ? tierAsset.value.fallbackUrl : tierAsset.value.url,
);

function handleImageError() {
  if (!useFallback.value) {
    useFallback.value = true;
  }
}

const altText = computed(() =>
  props.locale === 'ar'
    ? `بطاقة تجوال واي فاي — ${tierAsset.value.tierLabelAr}`
    : `Wi-Fi Roam card — ${tierAsset.value.tierLabelEn}`,
);
</script>

<template>
  <div
    dir="ltr"
    :data-tier-key="tierAsset.key"
    :data-visual-tier="tierAsset.visualTier"
    class="relative aspect-[3/2] w-full overflow-hidden rounded-xl border border-slate-200 bg-slate-100 shadow-sm select-none"
  >
    <img
      :src="effectiveSrc"
      :alt="altText"
      width="960"
      height="640"
      loading="lazy"
      decoding="async"
      class="h-full w-full object-cover"
      @error="handleImageError"
    />

    <!-- Top-left pill overlay (Quota / Tier Name) -->
    <div
      v-if="pillText"
      class="absolute left-[6.5%] top-[12.2%] flex h-[12.8%] w-[42%] items-center justify-center px-2 text-center"
    >
      <span
        class="truncate text-[10px] font-bold leading-none text-slate-900 sm:text-xs"
        :dir="locale === 'ar' ? 'rtl' : 'ltr'"
      >
        {{ pillText }}
      </span>
    </div>

    <!-- Bottom-left dashed square overlay (Validity / Status Badge) -->
    <div
      v-if="badgeText"
      class="absolute left-[6.8%] top-[45.5%] flex h-[34%] w-[23%] items-center justify-center px-1 text-center"
    >
      <span
        class="line-clamp-2 text-[10px] font-bold leading-tight text-teal-900 sm:text-xs"
        :dir="locale === 'ar' ? 'rtl' : 'ltr'"
      >
        {{ badgeText }}
      </span>
    </div>

    <!-- Bottom-right white content bar (Price / Voucher Code / Status) -->
    <div
      v-if="primaryText || secondaryText || serialText"
      class="absolute bottom-[10.5%] left-[33.5%] right-[5.5%] flex h-[31%] flex-col items-center justify-center px-2 text-center"
    >
      <div
        v-if="primaryText"
        class="max-w-full truncate font-bold leading-tight text-slate-900"
        :class="
          monoPrimary
            ? 'wr-num font-mono text-[11px] tracking-wider sm:text-sm'
            : 'text-xs sm:text-sm'
        "
        :dir="monoPrimary ? 'ltr' : locale === 'ar' ? 'rtl' : 'ltr'"
      >
        {{ primaryText }}
      </div>
      <div
        v-if="secondaryText"
        class="mt-0.5 max-w-full truncate text-[10px] font-medium text-slate-600 sm:text-[11px]"
        :dir="locale === 'ar' ? 'rtl' : 'ltr'"
      >
        {{ secondaryText }}
      </div>
      <div
        v-if="serialText"
        class="wr-num mt-0.5 max-w-full truncate font-mono text-[9px] text-slate-500"
        dir="ltr"
      >
        {{ serialText }}
      </div>
    </div>
  </div>
</template>
