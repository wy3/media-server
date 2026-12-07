<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAdminData } from '@/composables/useAdminData'
import type { RecordFile } from '@/types'
import { formatTime, formatDuration, toLocalInput } from '@/utils/format'

const { t } = useI18n()
const { api, store } = useAdminData()
const list = ref<RecordFile[]>([])
const current = ref<RecordFile | null>(null)
const start = ref('')
const end = ref('')
const error = ref('')
const playUrl = ref('')
const video = ref<HTMLVideoElement | null>(null)

async function load(): Promise<void> {
  try { list.value = await api<RecordFile[]>('listRecordFiles') } catch { error.value = t('error.loadFailed') }
}
void load()

function open(r: RecordFile): void {
  current.value = r
  start.value = toLocalInput(r.start)
  end.value = toLocalInput(r.end)
  playUrl.value = ''
  error.value = ''
}
function playbackBase(): string {
  const u = new URL(location.href)
  // 直连模式：admin 默认 18099，回放池在 18082。
  // 其他端口（含 80/443、vite dev）视为反向代理，保持同源由代理转发 /playback/。
  if (u.port === '18099') u.port = '18082'
  u.pathname = ''
  u.search = ''
  u.hash = ''
  return u.origin
}

function play(): void {
  const s = new Date(start.value).getTime()
  const e = new Date(end.value).getTime()
  if (!s || !e || e <= s) { error.value = t('record.invalidRange'); return }
  playUrl.value = `${playbackBase()}/playback/${encodeURIComponent(current.value?.path || '')}?start=${s}&end=${e}`
  if (video.value) { video.value.src = playUrl.value; void video.value.play().catch(() => { error.value = t('record.playerUnavailable') }) }
}
const rows = computed(() => list.value)
</script>

<template>
  <section class="record">
    <div class="toolbar"><button class="btn" @click="load">{{ t('action.refresh') }}</button><span class="muted">{{ t('count.segments', { count: rows.length }) }}</span></div>
    <p v-if="error" class="error">{{ error }}</p>
    <table class="table">
      <thead><tr><th>{{ t('table.recordPath') }}</th><th>{{ t('table.start') }}</th><th>{{ t('table.end') }}</th><th>{{ t('table.duration') }}</th><th>{{ t('table.file') }}</th><th>{{ t('table.actions') }}</th></tr></thead>
      <tbody><tr v-for="r in rows" :key="r.file">
        <td>{{ r.path }}</td><td>{{ formatTime(r.start) }}</td><td>{{ formatTime(r.end) }}</td>
        <td>{{ formatDuration((r.duration || 0) / 1000) }}</td><td>{{ r.file }}</td>
        <td><button class="btn sm" @click="open(r)">{{ t('action.playback') }}</button></td>
      </tr></tbody>
    </table>

    <div v-if="current" class="modal-backdrop" @click.self="current = null">
      <div class="modal">
        <div class="modal-head"><h3>{{ t('record.playbackTitle', { path: current.path }) }}</h3><button @click="current = null">×</button></div>
        <label class="field"><span>{{ t('record.startTime') }}</span><input v-model="start" type="datetime-local" /></label>
        <label class="field"><span>{{ t('record.endTime') }}</span><input v-model="end" type="datetime-local" /></label>
        <button class="btn primary" @click="play">{{ t('action.play') }}</button>
        <video ref="video" controls style="width:100%;margin-top:12px;background:#000"></video>
      </div>
    </div>
  </section>
</template>

<style scoped>
.record { padding: 16px; }
.toolbar { display:flex; gap:12px; align-items:center; margin-bottom:12px; }
.modal-backdrop { position:fixed; inset:0; background:rgba(0,0,0,.4); display:flex; align-items:center; justify-content:center; z-index:50; }
.modal { background:var(--card); border-radius:10px; padding:16px; width:min(720px,92vw); }
.field { display:flex; flex-direction:column; gap:4px; margin:8px 0; }
</style>
