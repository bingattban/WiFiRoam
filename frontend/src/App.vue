<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppShell from './components/layout/AppShell.vue';
import PortalNav from './components/PortalNav.vue';
import { MESSAGES, type PortalId } from './i18n/messages';
import type { AdminSectionId } from './router';
import { useSessionStore } from './stores/sessionStore';
import AdminOperationsPortal from './views/AdminOperationsPortal.vue';
import AgentPortal from './views/AgentPortal.vue';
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
    <PartnerPortal
      v-else-if="activePortal === 'partner'"
      :messages="t.partner"
      :common="t.common"
      :auth-token="session.authToken ?? undefined"
    />
    <AgentPortal
      v-else-if="activePortal === 'agent'"
      :messages="t.agent"
      :common="t.common"
      :services="t.services"
      :auth-token="session.authToken ?? undefined"
    />
    <AdminOperationsPortal
      v-else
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
