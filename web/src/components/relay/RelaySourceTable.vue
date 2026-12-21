<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RelaySource } from '@/types'
import { formatBitrate, formatTime } from '@/utils/format'
import RelaySourceStatusBadge from './RelaySourceStatusBadge.vue'

const props = defineProps<{
  sources: RelaySource[]
  loading: boolean
  actionError: string
}>()

const emit = defineEmits<{
  add: []
  edit: [source: RelaySource]
  start: [id: string]
  stop: [id: string]
  remove: [id: string]
  openLive: [path: string]
  refresh: []
}>()

const { t } = useI18n()
const statusFilter = ref('ALL')

/**
 * 拉流任务状态的可翻译文案。
 *
 * @param status 拉流任务状态
 * @returns 当前语言下的状态文案
 */
function statusLabel(status: RelaySource['status']): string {
  const key = `relay.status${status.charAt(0)}${status.slice(1).toLowerCase()}`
  return t(key as 'relay.statusRunning')
}
const filtered = computed(() => {
  if (statusFilter.value === 'ALL') return props.sources
  return props.sources.filter((item) => item.status === statusFilter.value)
})
</script>

<template>
  <section class="relay-table">
    <div class="toolbar">
      <button class="btn primary" @click="emit('add')">{{ t('relay.add') }}</button>
      <button class="btn" @click="emit('refresh')">{{ t('action.refresh') }}</button>
      <select v-model="statusFilter" class="lang-select" :aria-label="t('relay.status')">
        <option value="ALL">{{ t('relay.allStatus') }}</option>
        <option value="RUNNING">{{ statusLabel('RUNNING') }}</option>
        <option value="CONNECTING">{{ statusLabel('CONNECTING') }}</option>
        <option value="RETRYING">{{ statusLabel('RETRYING') }}</option>
        <option value="ERROR">{{ statusLabel('ERROR') }}</option>
        <option value="STOPPED">{{ statusLabel('STOPPED') }}</option>
      </select>
      <span class="muted">{{ t('count.streams', { count: filtered.length }) }}</span>
    </div>
    <p v-if="actionError" class="error">{{ actionError }}</p>
    <table class="table">
      <thead>
        <tr>
          <th>{{ t('relay.name') }}</th>
          <th>{{ t('relay.type') }}</th>
          <th>{{ t('relay.localPath') }}</th>
          <th>{{ t('relay.status') }}</th>
          <th>{{ t('relay.autoRecord') }}</th>
          <th>{{ t('relay.proxy') }}</th>
          <th>{{ t('table.codec') }}</th>
          <th>{{ t('table.bitrate') }}</th>
          <th>{{ t('relay.lastError') }}</th>
          <th>{{ t('relay.lastConnected') }}</th>
          <th>{{ t('table.actions') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="item in filtered" :key="item.id">
          <td>{{ item.name }}</td>
          <td>{{ item.type }}</td>
          <td><a href="javascript:;" @click="emit('openLive', item.localPath)">{{ item.localPath }}</a></td>
          <td><RelaySourceStatusBadge :status="item.status" /></td>
          <td>{{ item.autoRecord ? t('settings.on') : t('settings.off') }}</td>
          <td>{{ item.useProxy ? t('settings.on') : t('settings.off') }}</td>
          <td>{{ [item.videoCodecName, item.audioCodecName].filter(Boolean).join(' / ') || '-' }}</td>
          <td>{{ formatBitrate(item.bytesReadRate) }}</td>
          <td class="reason" :title="item.reason">{{ item.reason || '-' }}</td>
          <td>{{ item.lastConnectedAt ? formatTime(item.lastConnectedAt) : '-' }}</td>
          <td>
            <button class="btn sm" @click="emit('edit', item)">{{ t('action.edit') }}</button>
            <button v-if="item.status !== 'RUNNING' && item.status !== 'CONNECTING'" class="btn sm primary" @click="emit('start', item.id)">{{ t('action.start') }}</button>
            <button v-else class="btn sm" @click="emit('stop', item.id)">{{ t('action.stop') }}</button>
            <button class="btn sm danger" @click="emit('remove', item.id)">{{ t('action.delete') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-if="!loading && filtered.length === 0" class="muted">{{ t('relay.empty') }}</p>
  </section>
</template>

<style scoped>
.relay-table { padding: 16px; }
.muted { color: var(--muted); font-size: 12px; }
.reason { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
