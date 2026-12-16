<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { RelaySource } from '@/types'

defineProps<{ status: RelaySource['status'] }>()
const { t } = useI18n()

/**
 * 将内部状态码转为可翻译文案键。
 *
 * @param status 拉流任务状态
 * @returns i18n 文案键
 */
function statusKey(status: RelaySource['status']): 'relay.statusRunning' {
  return `relay.status${status.charAt(0)}${status.slice(1).toLowerCase()}` as 'relay.statusRunning'
}
</script>

<template>
  <span class="badge" :class="`status-${status.toLowerCase()}`">{{ t(statusKey(status)) }}</span>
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
