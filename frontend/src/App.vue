<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { logoutPortal } from './api/client';
import AppShell from './components/layout/AppShell.vue';
import PortalNav from './components/PortalNav.vue';
import { UiButton } from './components/ui';
import { useActiveScreenDesign } from './composables/useActiveScreenDesign';
import { MESSAGES, type PortalId } from './i18n/messages';
import type { AdminSectionId } from './router';
import { useSessionStore } from './stores/sessionStore';
import AdminOperationsPortal from './views/AdminOperationsPortal.vue';
import GuestVoucherPortal from './views/GuestVoucherPortal.vue';
import PartnerPortal from './views/PartnerPortal.vue';
import PartnerRegisterView from './views/PartnerRegisterView.vue';
import PortalSignIn from './views/PortalSignIn.vue';
import PublicWebsiteView from './views/PublicWebsiteView.vue';

const session = useSessionStore();
const route = useRoute();
const router = useRouter();

const activePortal = computed<PortalId>(() => {
  const portal = route.meta?.portalId as PortalId | undefined;
  return portal ?? 'website';
});

const activeAuthView = computed<'login' | 'register-partner' | null>(() => {
  const v = route.meta?.authView;
  return v === 'login' || v === 'register-partner' ? v : null;
});

/**
 * Maps the active route to its ScreenDesignUploadService::SCREEN_CATALOG key.
 * Returns null on /admin* so uploaded CSS/HTML can never lock out the Admin Portal.
 */
const activeScreenKey = computed<string | null>(() => {
  if (activeAuthView.value === 'login') return 'login_screen';
  if (activeAuthView.value === 'register-partner') return 'partner_register';
  if (activePortal.value === 'website') return 'landing_website';
  if (activePortal.value === 'guest') return 'guest_voucher';
  if (activePortal.value === 'partner') return 'partner_portal';
  return null;
});

const { activeDesign, customHtmlBody, isFullPageLandingHtml } =
  useActiveScreenDesign(activeScreenKey);

const activeAdminSection = computed<AdminSectionId>(() => {
  const section = route.meta?.adminSection as AdminSectionId | undefined;
  return section ?? 'operations';
});

const t = computed(() => MESSAGES[session.locale]);
const isAr = computed(() => session.locale === 'ar');

function navigatePortal(portal: PortalId) {
  if (portal !== activePortal.value || activeAuthView.value !== null) {
    void router.push({ name: portal });
  }
}

function handleAuthenticated(roles: string[]) {
  if (
    roles.includes('super_admin') ||
    roles.includes('finance_admin') ||
    roles.includes('network_ops') ||
    roles.includes('support_agent')
  ) {
    void router.push({ name: 'admin' });
  } else if (roles.includes('partner_owner') || roles.includes('partner_operator')) {
    void router.push({ name: 'partner' });
  } else {
    void router.push({ name: 'website' });
  }
}

async function signOut() {
  const token = session.authToken;
  session.logout();
  if (token) {
    await logoutPortal(token).catch(() => undefined);
  }
}

function navigateAdminSection(section: AdminSectionId) {
  void router.push({ name: `admin-${section}` });
}
</script>

<template>
  <AppShell
    :brand="t.brand"
    :subtitle="t.subtitle"
    :toggle-locale-label="t.toggleLocale"
    :skip-to-content-label="t.common.skipToContent"
    :dir="session.isRtl ? 'rtl' : 'ltr'"
    @toggle-locale="session.toggleLocale()"
  >
    <PortalNav
      :active-portal="activePortal"
      :portals="t.portals"
      :open-menu-label="t.common.openMenu"
      :close-menu-label="t.common.closeMenu"
      @select="navigatePortal"
    />

    <div v-if="session.isAuthenticated" class="flex justify-end">
      <button type="button" class="rounded-lg border px-3 py-2 text-sm" @click="signOut">
        {{ session.isRtl ? 'تسجيل الخروج' : 'Sign out' }}
      </button>
    </div>

    <!-- Custom HTML design banner for non-landing screens (keeps interactive Vue forms intact) -->
    <div
      v-if="activeDesign && customHtmlBody && !isFullPageLandingHtml"
      data-testid="active-custom-html-slot"
      class="mb-4 rounded-xl border border-slate-200 bg-white p-3"
      v-html="customHtmlBody"
    />

    <!-- Full-page custom HTML design for landing_website with safe navigation bar preserved -->
    <div
      v-if="isFullPageLandingHtml && customHtmlBody"
      data-testid="active-custom-landing-html"
      class="space-y-4"
    >
      <div class="flex flex-wrap justify-end gap-2">
        <UiButton variant="primary" size="sm" @click="router.push({ name: 'login' })">
          {{ isAr ? 'تسجيل الدخول' : 'Sign In' }}
        </UiButton>
        <UiButton variant="secondary" size="sm" @click="router.push({ name: 'register-partner' })">
          {{ isAr ? 'تسجيل شبكة جديدة' : 'Register Network' }}
        </UiButton>
        <UiButton variant="secondary" size="sm" @click="navigatePortal('guest')">
          {{ isAr ? 'فحص الكرت' : 'Check Voucher' }}
        </UiButton>
      </div>
      <div class="rounded-2xl border border-slate-200 bg-white p-4" v-html="customHtmlBody" />
    </div>

    <PortalSignIn
      v-else-if="activeAuthView === 'login'"
      key="standalone-login"
      layer="ANY"
      :locale="session.locale"
      :show-back-home="true"
      @authenticated="handleAuthenticated"
      @open-register-partner="router.push({ name: 'register-partner' })"
      @back-home="router.push({ name: 'website' })"
    />
    <PartnerRegisterView
      v-else-if="activeAuthView === 'register-partner'"
      :locale="session.locale"
      @open-login="router.push({ name: 'login' })"
      @back-home="router.push({ name: 'website' })"
    />
    <PublicWebsiteView
      v-else-if="activePortal === 'website'"
      :locale="session.locale"
      @open-login="router.push({ name: 'login' })"
      @open-register-partner="router.push({ name: 'register-partner' })"
      @open-guest-check="navigatePortal('guest')"
    />
    <GuestVoucherPortal
      v-else-if="activePortal === 'guest'"
      :locale="session.locale"
      :messages="t.guest"
    />
    <PortalSignIn
      v-else-if="
        !session.isAuthenticated && (activePortal === 'admin' || activePortal === 'partner')
      "
      :key="activePortal"
      :layer="activePortal === 'admin' ? 'ADMINISTRATION' : 'PARTNER_READ_ONLY'"
      :locale="session.locale"
      :title="activePortal === 'admin' ? t.admin.title : t.partner.title"
      @open-register-partner="router.push({ name: 'register-partner' })"
    />
    <PartnerPortal
      v-else-if="activePortal === 'partner' && session.canAccessPartnerPortal"
      :key="session.authToken ?? 'partner'"
      :messages="t.partner"
      :common="t.common"
      :auth-token="session.authToken ?? undefined"
    />
    <p v-else-if="activePortal === 'partner'" role="alert">
      {{
        session.isRtl
          ? 'هذه البوابة مخصصة لأصحاب الشبكات المشتركة.'
          : 'This portal is restricted to participating networks.'
      }}
    </p>
    <AdminOperationsPortal
      v-else
      :key="session.authToken ?? 'admin'"
      :messages="t.admin"
      :common="t.common"
      :services="t.services"
      :locale="session.locale"
      :auth-token="session.authToken ?? undefined"
      :active-section="activeAdminSection"
      :can-access-admin-portal="session.canAccessAdminPortal"
      :can-access-finance="session.canAccessFinance"
      :can-access-support="session.canAccessSupport"
      :can-access-monitor="session.canAccessMonitor"
      :can-manage-identity="session.canManageIdentity"
      @select-section="navigateAdminSection"
    />
  </AppShell>
</template>
