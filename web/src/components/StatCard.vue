<script setup lang="ts">
defineProps<{ label: string; value: string; sub?: string }>()
</script>

<template>
  <div class="stat-card">
    <div class="stat-num">{{ value }}</div>
    <div class="stat-label">{{ label }} <span v-if="sub" class="sub">{{ sub }}</span></div>
  </div>
</template>

<style scoped>
.stat-card { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; }
.stat-num { font-size: 24px; font-weight: 700; }
.stat-label { color: var(--muted); font-size: 12px; margin-top: 4px; }
.sub { color: var(--muted); }
</style>
