<script setup lang="ts">
defineProps<{
  label: string;
  value: string;
  hint?: string;
}>();
</script>

<template>
  <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
    <p class="text-xs font-medium text-slate-500">{{ label }}</p>
    <p class="mt-1.5 text-lg font-bold tracking-tight text-slate-900 tabular-nums">{{ value }}</p>
    <p v-if="hint" class="mt-1 text-xs text-slate-500">{{ hint }}</p>
  </div>
</template>
