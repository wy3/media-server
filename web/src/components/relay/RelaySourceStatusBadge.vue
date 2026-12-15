<script setup lang="ts">
import type { RelaySource } from '@/types'

defineProps<{ status: RelaySource['status'] }>()
</script>

<template>
  <span class="badge" :class="`status-${status.toLowerCase()}`">{{ status }}</span>
</template>

<style scoped>
.badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 10px;
  font-size: 12px;
  background: #e5e7eb;
}
.status-running { background: #d1fae5; color: #065f46; }
.status-connecting,
.status-retrying { background: #fef3c7; color: #92400e; }
.status-error { background: #fee2e2; color: #991b1b; }
</style>
