<script setup lang="ts">
import {
  Building2,
  Globe,
  Menu,
  ShieldCheck,
  Store,
  Ticket,
  UserCircle2,
  X,
} from 'lucide-vue-next';
import { ref, type Component } from 'vue';
import type { PortalId } from '../i18n/messages';

defineProps<{
  activePortal: PortalId;
  portals: Record<PortalId, string>;
  openMenuLabel?: string;
  closeMenuLabel?: string;
}>();

const emit = defineEmits<{
  (e: 'select', portal: PortalId): void;
}>();

const mobileOpen = ref(false);
const toggleButtonRef = ref<HTMLButtonElement | null>(null);
const portalOrder: PortalId[] = ['website', 'guest', 'customer', 'partner', 'admin'];

const portalIcons: Record<PortalId, Component> = {
  website: Globe,
  guest: Ticket,
  customer: UserCircle2,
  partner: Building2,
  agent: Store,
  admin: ShieldCheck,
};

function selectPortal(id: PortalId) {
  emit('select', id);
  mobileOpen.value = false;
}

function handleDrawerKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && mobileOpen.value) {
    mobileOpen.value = false;
    toggleButtonRef.value?.focus();
  }
}
</script>

<template>
  <nav aria-label="Portal Navigation" class="wr-no-print" @keydown="handleDrawerKeydown">
    <!-- Mobile compact trigger -->
    <div class="flex items-center justify-between sm:hidden">
      <span class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
        <component
          :is="portalIcons[activePortal]"
          class="h-4 w-4 text-wr-primary"
          aria-hidden="true"
        />
        {{ portals[activePortal] }}
      </span>
      <button
        ref="toggleButtonRef"
        type="button"
        data-testid="mobile-nav-toggle"
        :aria-expanded="mobileOpen"
        aria-controls="wr-mobile-nav-drawer"
        class="inline-flex items-center gap-1.5 min-h-11 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
        @click="mobileOpen = !mobileOpen"
      >
        <X v-if="mobileOpen" class="h-4 w-4" aria-hidden="true" />
        <Menu v-else class="h-4 w-4" aria-hidden="true" />
        <span>{{ mobileOpen ? closeMenuLabel || 'Close' : openMenuLabel || 'Menu' }}</span>
      </button>
    </div>

    <!-- Mobile collapsible menu -->
    <div
      v-if="mobileOpen"
      id="wr-mobile-nav-drawer"
      data-testid="mobile-nav-drawer"
      class="mt-2 flex flex-col gap-1.5 rounded-xl border border-slate-200 bg-white p-2 shadow-sm sm:hidden"
    >
      <button
        v-for="id in portalOrder"
        :key="`mobile-${id}`"
        type="button"
        :data-portal="id"
        :aria-current="activePortal === id ? 'page' : undefined"
        class="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 py-2 text-start text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
        :class="
          activePortal === id
            ? 'bg-wr-primary-soft text-wr-primary ring-1 ring-inset ring-teal-200'
            : 'text-slate-700 hover:bg-slate-100'
        "
        @click="selectPortal(id)"
      >
        <component :is="portalIcons[id]" class="h-4 w-4 shrink-0" aria-hidden="true" />
        <span>{{ portals[id] }}</span>
      </button>
    </div>

    <!-- Tablet & desktop horizontal navigation -->
    <div class="hidden flex-wrap gap-2 sm:flex">
      <button
        v-for="id in portalOrder"
        :key="id"
        type="button"
        :data-portal="id"
        :aria-current="activePortal === id ? 'page' : undefined"
        class="inline-flex min-h-11 items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1"
        :class="
          activePortal === id
            ? 'bg-wr-primary-soft text-wr-primary ring-1 ring-inset ring-teal-200'
            : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100'
        "
        @click="selectPortal(id)"
      >
        <component :is="portalIcons[id]" class="h-4 w-4 shrink-0" aria-hidden="true" />
        <span>{{ portals[id] }}</span>
      </button>
    </div>
  </nav>
</template>
