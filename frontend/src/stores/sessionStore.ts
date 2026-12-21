import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import type { PartnerNetworkItem, PartnerRouterItem } from '../api/client';
import type { Locale } from '../i18n/messages';

const CENTRAL_ADMIN_ROLES = ['super_admin', 'finance_admin', 'network_ops', 'support_agent'];

/**
 * Shared frontend session, role-segmentation & UI state store (Pinia).
 *
 * Architectural invariants (Steps 20.6 & 21.10):
 * - NEVER stores a competing voucher quota balance in browser state; quota lookups
 *   are always read live from the authoritative backend API.
 * - Strictly purges all tenant-scoped partner data and roles on logout or account switch
 *   so Partner A's data can never leak to Partner B.
 * - Drives UI role segmentation (server-side RBAC remains the authoritative enforcement).
 */
const LOCALE_STORAGE_KEY = 'wifi_roam_locale';

function readInitialLocale(): Locale {
  try {
    if (typeof window !== 'undefined' && window.localStorage) {
      const saved = window.localStorage.getItem(LOCALE_STORAGE_KEY);
      if (saved === 'ar' || saved === 'en') return saved;
    }
  } catch {
    // Ignore storage access errors in restricted/private environments
  }
  return 'ar';
}

export const useSessionStore = defineStore('session', () => {
  const locale = ref<Locale>(readInitialLocale());
  const authToken = ref<string | null>(null);
  const userRoles = ref<string[]>([]);
  const activePartnerId = ref<string | null>(null);
  const partnerNetworks = ref<PartnerNetworkItem[]>([]);
  const partnerRouters = ref<PartnerRouterItem[]>([]);

  const isRtl = computed(() => locale.value === 'ar');
  const isAuthenticated = computed(() => Boolean(authToken.value));

  function hasAnyRole(allowed: string[]): boolean {
    return userRoles.value.some((role) => allowed.includes(role));
  }

  const canAccessAdminPortal = computed(
    () => isAuthenticated.value && hasAnyRole(CENTRAL_ADMIN_ROLES),
  );
  const canAccessPartnerPortal = computed(
    () => isAuthenticated.value && hasAnyRole(['partner_owner', 'partner_operator']),
  );
  const canAccessFinance = computed(
    () => isAuthenticated.value && hasAnyRole(['super_admin', 'finance_admin']),
  );
  const canAccessSupport = computed(
    () => isAuthenticated.value && hasAnyRole(['super_admin', 'support_agent', 'network_ops']),
  );
  const canAccessMonitor = computed(
    () => isAuthenticated.value && hasAnyRole(['super_admin', 'network_ops', 'support_agent']),
  );
  const canManageIdentity = computed(() => isAuthenticated.value && hasAnyRole(['super_admin']));

  function syncDocumentDirection(nextLocale: Locale) {
    if (typeof document !== 'undefined') {
      document.documentElement.lang = nextLocale;
      document.documentElement.dir = nextLocale === 'ar' ? 'rtl' : 'ltr';
    }
  }

  function setLocale(nextLocale: Locale) {
    locale.value = nextLocale;
    try {
      if (typeof window !== 'undefined' && window.localStorage) {
        window.localStorage.setItem(LOCALE_STORAGE_KEY, nextLocale);
      }
    } catch {
      // Ignore storage access errors
    }
    syncDocumentDirection(nextLocale);
  }

  syncDocumentDirection(locale.value);

  function toggleLocale() {
    setLocale(locale.value === 'ar' ? 'en' : 'ar');
  }

  function clearPartnerCache() {
    partnerNetworks.value = [];
    partnerRouters.value = [];
  }

  function setAuthenticatedSession(
    token: string,
    roles: string[],
    partnerId: string | null = null,
  ) {
    clearPartnerCache();
    authToken.value = token;
    userRoles.value = [...roles];
    activePartnerId.value = partnerId;
  }

  function setPartnerInventory(
    partnerId: string,
    networks: PartnerNetworkItem[],
    routers: PartnerRouterItem[],
  ) {
    if (activePartnerId.value && activePartnerId.value !== partnerId) {
      clearPartnerCache();
    }
    activePartnerId.value = partnerId;
    partnerNetworks.value = [...networks];
    partnerRouters.value = [...routers];
  }

  function switchAccount(nextPartnerId: string, nextToken: string, nextRoles: string[] = []) {
    clearPartnerCache();
    activePartnerId.value = nextPartnerId;
    authToken.value = nextToken;
    userRoles.value = [...nextRoles];
  }

  function logout() {
    clearPartnerCache();
    activePartnerId.value = null;
    authToken.value = null;
    userRoles.value = [];
  }

  return {
    locale,
    isRtl,
    authToken,
    userRoles,
    activePartnerId,
    isAuthenticated,
    partnerNetworks,
    partnerRouters,
    canAccessAdminPortal,
    canAccessPartnerPortal,
    canAccessFinance,
    canAccessSupport,
    canAccessMonitor,
    canManageIdentity,
    hasAnyRole,
    setLocale,
    toggleLocale,
    clearPartnerCache,
    setAuthenticatedSession,
    setPartnerInventory,
    switchAccount,
    logout,
  };
});
