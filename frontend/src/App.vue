<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppShell from './components/layout/AppShell.vue';
import PortalNav from './components/PortalNav.vue';
import { MESSAGES, type PortalId } from './i18n/messages';
import type { AdminSectionId } from './router';
import { useSessionStore } from './stores/sessionStore';
import AdminOperationsPortal from './views/AdminOperationsPortal.vue';
import PortalSignIn from './views/PortalSignIn.vue';
import { logoutPortal } from './api/client';
import GuestVoucherPortal from './views/GuestVoucherPortal.vue';
import PartnerPortal from './views/PartnerPortal.vue';
import PublicWebsiteView from './views/PublicWebsiteView.vue';

const session = useSessionStore();
const route = useRoute();
const router = useRouter();

const activePortal = computed<PortalId>(() => {
  const portal = route.meta?.portalId as PortalId | undefined;
  return portal ?? 'guest';
});

const activeAdminSection = computed<AdminSectionId>(() => {
  const section = route.meta?.adminSection as AdminSectionId | undefined;
  return section ?? 'operations';
});

const t = computed(() => MESSAGES[session.locale]);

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
        !session.isAuthenticated && (activePortal === 'admin' || activePortal === 'partner')
      "
      :key="activePortal"
      :layer="activePortal === 'admin' ? 'ADMINISTRATION' : 'PARTNER_READ_ONLY'"
      :locale="session.locale"
      :title="activePortal === 'admin' ? t.admin.title : t.partner.title"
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
