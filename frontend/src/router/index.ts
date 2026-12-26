import {
  createMemoryHistory,
  createRouter,
  createWebHistory,
  type RouteRecordRaw,
  type Router,
} from 'vue-router';
import type { PortalId } from '../i18n/messages';

export type AdminSectionId =
  | 'operations'
  | 'finance'
  | 'customers'
  | 'support'
  | 'monitor'
  | 'identity'
  | 'login-pages'
  | 'backups'
  | 'requests'
  | 'settings'
  | 'router-reviews';

const PortalPlaceholder = {
  template: '<div class="sr-only" />',
};

export const routes: RouteRecordRaw[] = [
  {
    path: '/',
    redirect: '/guest',
  },
  {
    path: '/website',
    name: 'website',
    component: PortalPlaceholder,
    meta: { portalId: 'website' as PortalId },
  },
  {
    path: '/guest',
    name: 'guest',
    component: PortalPlaceholder,
    meta: { portalId: 'guest' as PortalId },
  },
  {
    path: '/customer',
    name: 'customer',
    component: PortalPlaceholder,
    meta: { portalId: 'customer' as PortalId },
  },
  {
    path: '/partner',
    name: 'partner',
    component: PortalPlaceholder,
    meta: { portalId: 'partner' as PortalId },
  },
  {
    path: '/agent',
    redirect: '/guest',
  },
  {
    path: '/admin',
    name: 'admin',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'operations' as AdminSectionId },
  },
  {
    path: '/admin/operations',
    name: 'admin-operations',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'operations' as AdminSectionId },
  },
  {
    path: '/admin/finance',
    name: 'admin-finance',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'finance' as AdminSectionId },
  },
  {
    path: '/admin/customers',
    name: 'admin-customers',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'customers' as AdminSectionId },
  },
  {
    path: '/admin/support',
    name: 'admin-support',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'support' as AdminSectionId },
  },
  {
    path: '/admin/monitor',
    name: 'admin-monitor',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'monitor' as AdminSectionId },
  },
  {
    path: '/admin/identity',
    name: 'admin-identity',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'identity' as AdminSectionId },
  },
  {
    path: '/admin/login-pages',
    name: 'admin-login-pages',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'login-pages' as AdminSectionId },
  },
  {
    path: '/admin/backups',
    name: 'admin-backups',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'backups' as AdminSectionId },
  },
  {
    path: '/admin/requests',
    name: 'admin-requests',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'requests' as AdminSectionId },
  },
  {
    path: '/admin/settings',
    name: 'admin-settings',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'settings' as AdminSectionId },
  },
  {
    path: '/admin/router-reviews',
    name: 'admin-router-reviews',
    component: PortalPlaceholder,
    meta: { portalId: 'admin' as PortalId, adminSection: 'router-reviews' as AdminSectionId },
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: '/guest',
  },
];

export function createAppRouter(useMemoryHistory = false): Router {
  return createRouter({
    history: useMemoryHistory ? createMemoryHistory() : createWebHistory(),
    routes,
  });
}
