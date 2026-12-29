<script setup lang="ts">
defineProps<{
  label: string;
  value: string;
  hint?: string;
}>();
</script>

<template>
  <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
    <p class="text-xs font-medium text-slate-500">{{ label }}</p>
    <p class="mt-1.5 text-metric-lg font-semibold tracking-tight text-slate-900 tabular-nums">
      {{ value }}
    </p>
    <p v-if="hint" class="mt-1 text-xs text-slate-500">{{ hint }}</p>
  </div>
</template>
