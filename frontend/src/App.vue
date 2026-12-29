<script setup lang="ts">
import { computed, onMounted, onUnmounted, watch } from 'vue';
import { LogOut } from 'lucide-vue-next';
import { useRoute, useRouter } from 'vue-router';
import AppShell from './components/layout/AppShell.vue';
import PortalNav from './components/PortalNav.vue';
import { useThemeMode } from './composables/useThemeMode';
import { fetchPublicBrandingManifest } from './api/branding';
import { MESSAGES, type PortalId } from './i18n/messages';
import type { AdminSectionId } from './router';
import { useSessionStore } from './stores/sessionStore';
import AdminOperationsPortal from './portals/admin/AdminOperationsPortal.vue';
import CustomerPortal from './portals/customer/CustomerPortal.vue';
import PortalSignIn from './portals/auth/PortalSignIn.vue';
import { fetchIdentityReadiness, logoutPortal } from './api/client';
import IdentityReadinessPanel from './features/identity/components/IdentityReadinessPanel.vue';
import { getDisplayPreferences } from './api/settingsAudit';
import GuestVoucherPortal from './portals/guest/GuestVoucherPortal.vue';
import PartnerPortal from './portals/partner/PartnerPortal.vue';
import PublicWebsiteView from './portals/public/PublicWebsiteView.vue';

const session = useSessionStore();
const { themeMode, themePreference, toggleThemeMode, cycleThemePreference } = useThemeMode();
const route = useRoute();
const router = useRouter();

onMounted(() => {
  void fetchPublicBrandingManifest();
});

const activePortal = computed<PortalId>(() => {
  const portal = route.meta?.portalId as PortalId | undefined;
  return portal ?? 'guest';
});

const activeAdminSection = computed<AdminSectionId>(() => {
  const section = route.meta?.adminSection as AdminSectionId | undefined;
  return section ?? 'operations';
});

const t = computed(() => MESSAGES[session.locale]);
watch(
  () => session.authToken,
  async (token) => {
    if (!token || !session.canAccessAdminPortal) return;
    try {
      const preferences = await getDisplayPreferences(token);
      if (
        session.authToken === token &&
        (preferences.locale === 'ar' || preferences.locale === 'en')
      )
        session.setLocale(preferences.locale);
    } catch {
      /* Authentication and server defaults remain usable if preferences cannot load. */
    }
  },
);

async function refreshIdentityReadiness() {
  const token = session.authToken;
  if (!token || !session.identityReadiness?.enforced) return;
  try {
    const state = await fetchIdentityReadiness(token);
    if (token === session.authToken) session.identityReadiness = state;
  } catch {
    // A failed status read never grants access. Protected API calls remain server-gated.
  }
}
watch(
  () => route.fullPath,
  () => void refreshIdentityReadiness(),
);
onMounted(() => window.addEventListener('focus', refreshIdentityReadiness));
onUnmounted(() => window.removeEventListener('focus', refreshIdentityReadiness));

function navigatePortal(portal: PortalId) {
  if (portal !== activePortal.value) {
    void router.push({ name: portal });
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
    :theme-mode="themeMode"
    :theme-preference="themePreference"
    :workspace="
      session.isAuthenticated &&
      (activePortal === 'admin' || activePortal === 'partner' || activePortal === 'customer')
    "
    @toggle-locale="session.toggleLocale()"
    @toggle-theme="toggleThemeMode()"
    @cycle-theme="cycleThemePreference()"
  >
    <template #header-actions>
      <button
        v-if="session.isAuthenticated"
        type="button"
        class="wr-no-print inline-flex min-h-11 items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
        @click="signOut"
      >
        <LogOut class="h-4 w-4" aria-hidden="true" />
        {{ session.isRtl ? 'تسجيل الخروج' : 'Sign out' }}
      </button>
    </template>
    <PortalNav
      :active-portal="activePortal"
      :portals="t.portals"
      :open-menu-label="t.common.openMenu"
      :close-menu-label="t.common.closeMenu"
      @select="navigatePortal"
    />

    <PublicWebsiteView
      v-if="activePortal === 'website'"
      :locale="session.locale"
      @open-guest-check="navigatePortal('guest')"
    />
    <GuestVoucherPortal
      v-else-if="activePortal === 'guest'"
      :locale="session.locale"
      :messages="t.guest"
    />
    <PortalSignIn
      v-else-if="
        !session.isAuthenticated &&
        (activePortal === 'admin' || activePortal === 'partner' || activePortal === 'customer')
      "
      :key="activePortal"
      :layer="
        activePortal === 'admin'
          ? 'ADMINISTRATION'
          : activePortal === 'partner'
            ? 'PARTNER_READ_ONLY'
            : 'CUSTOMER'
      "
      :locale="session.locale"
      :title="
        activePortal === 'admin'
          ? t.admin.title
          : activePortal === 'partner'
            ? t.partner.title
            : t.portals.customer
      "
    />
    <IdentityReadinessPanel
      v-else-if="
        session.authToken &&
        session.identityReadiness?.enforced &&
        (session.identityReadiness.email_required || session.identityReadiness.terms_required)
      "
      :key="session.authToken"
      :auth-token="session.authToken"
      :locale="session.locale"
      :readiness="session.identityReadiness"
      @update="session.identityReadiness = $event"
    />
    <CustomerPortal
      v-else-if="activePortal === 'customer' && session.canAccessCustomerPortal"
      :key="session.authToken ?? 'customer'"
      :auth-token="session.authToken ?? ''"
      :locale="session.locale"
    />
    <p
      v-else-if="activePortal === 'customer'"
      role="alert"
      class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
    >
      {{
        session.isRtl
          ? 'هذه البوابة مخصصة لحسابات العملاء فقط. سجل الخروج للدخول بحساب عميل أو إنشاء حساب جديد.'
          : 'This portal is restricted to customer accounts. Sign out to sign in as a customer or create a new customer account.'
      }}
    </p>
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
      :can-access-customer-administration="
        session.hasAnyRole(['super_admin', 'finance_admin', 'support_agent'])
      "
      :can-manage-branding="session.hasAnyRole(['super_admin', 'general_manager'])"
      :can-manage-package-tiers="
        session.hasAnyRole(['super_admin', 'general_manager', 'finance_admin'])
      "
      :can-access-support="session.canAccessSupport"
      :can-access-monitor="session.canAccessMonitor"
      :can-manage-identity="session.canManageIdentity"
      :can-manage-networks="session.hasAnyRole(['super_admin', 'network_ops'])"
      @select-section="navigateAdminSection"
      @locale-change="session.setLocale"
    />
  </AppShell>
</template>
