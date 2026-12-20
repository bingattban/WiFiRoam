<script setup lang="ts">
defineProps<{
  title: string;
  subtitle?: string;
}>();
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
    <h2 class="text-lg font-semibold text-slate-900">{{ title }}</h2>
    <p v-if="subtitle" class="mt-1 text-sm text-slate-600">{{ subtitle }}</p>
    <div class="mt-4">
      <slot />
    </div>
  </section>
</template>
