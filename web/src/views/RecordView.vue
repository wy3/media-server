<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAdminData } from '@/composables/useAdminData'
import type { RecordStream } from '@/types'
import { formatTime, formatDuration, formatBytes, toLocalInput } from '@/utils/format'

const { t } = useI18n()
const { api } = useAdminData()
const list = ref<RecordStream[]>([])
const current = ref<RecordStream | null>(null)
const start = ref('')
const end = ref('')
const error = ref('')

const videoSrc = ref('')

async function load(): Promise<void> {
  try { list.value = await api<RecordStream[]>('listRecordStreams') } catch { error.value = t('error.loadFailed') }
}
void load()

function open(r: RecordStream): void {
  current.value = r
  start.value = toLocalInput(r.start)
  end.value = toLocalInput(r.end)
  error.value = ''
  videoSrc.value = ''
}

function playbackUrl(): string {
  const u = new URL(location.href)
  if (u.port === '18099') u.port = '18082'
  u.pathname = ''
  u.search = ''
  u.hash = ''
  const playbackPath = (current.value?.path || '').replace(/^\/+/, '')
  return `${u.origin}/playback/${playbackPath}?start=${new Date(start.value).getTime()}&end=${new Date(end.value).getTime()}`
}

function play(): void {
  if (!current.value) return
  const s = new Date(start.value).getTime()
  const e = new Date(end.value).getTime()
  if (!s || !e || e <= s) { error.value = t('record.invalidRange'); return }
  videoSrc.value = playbackUrl()
}

async function clean(path?: string): Promise<void> {
  const label = path || t('record.cleanAll')
  if (!window.confirm(t('record.cleanConfirm', { path: label }))) return
  error.value = ''
  try {
    await api('clearRecordings', path ? { path } : {})
    await load()
    if (current.value && (!path || current.value.path === path)) current.value = null
  } catch {
    error.value = t('record.cleanFailed')
  }
}

const rows = computed(() => list.value)
</script>

<template>
  <section class="record">
    <div class="toolbar">
      <button class="btn" @click="load">{{ t('action.refresh') }}</button>
      <button class="btn danger" @click="clean()">{{ t('record.cleanAll') }}</button>
      <span class="muted">{{ t('count.streams', { count: rows.length }) }}</span>
    </div>
    <p v-if="error" class="error">{{ error }}</p>
    <p v-if="rows.length === 0" class="muted">{{ t('record.empty') }}</p>
    <table class="table">
      <thead>
        <tr>
          <th>{{ t('table.recordPath') }}</th>
          <th>{{ t('table.start') }}</th>
          <th>{{ t('table.end') }}</th>
          <th>{{ t('table.duration') }}</th>
          <th>{{ t('table.size') }}</th>
          <th>{{ t('table.segments') }}</th>
          <th>{{ t('table.actions') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="r in rows" :key="r.path">
          <td>{{ r.path }}</td>
          <td>{{ formatTime(r.start) }}</td>
          <td>{{ formatTime(r.end) }}</td>
          <td>{{ formatDuration((r.duration || 0) / 1000) }}</td>
          <td>{{ formatBytes(r.size) }}</td>
          <td>{{ r.segments }}</td>
          <td>
            <button class="btn sm" @click="open(r)">{{ t('action.playback') }}</button>
            <button class="btn sm danger" @click="clean(r.path)">{{ t('action.clean') }}</button>
          </td>
        </tr>
      </tbody>
    </table>

    <div v-if="current" class="modal-backdrop" @click.self="current = null">
      <div class="modal">
        <div class="modal-head">
          <h3>{{ t('record.playbackTitle', { path: current.path }) }}</h3>
          <button class="modal-close" type="button" :aria-label="t('action.cancel')" @click="current = null">×</button>
        </div>
        <label class="field"><span>{{ t('record.startTime') }}</span><input v-model="start" type="datetime-local" /></label>
        <label class="field"><span>{{ t('record.endTime') }}</span><input v-model="end" type="datetime-local" /></label>
        <button class="btn primary" @click="play">{{ t('action.play') }}</button>
        <video v-if="videoSrc" :key="videoSrc" controls autoplay :src="videoSrc" style="width:100%;margin-top:12px;background:#000"></video>
        <div v-else style="width:100%;margin-top:12px;height:300px;background:#000;display:flex;align-items:center;justify-content:center;color:#fff">选择时间后点击播放</div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.record { padding: 16px; }
.toolbar { display:flex; gap:12px; align-items:center; margin-bottom:12px; }
.modal-backdrop { position:fixed; inset:0; background:rgba(0,0,0,.4); display:flex; align-items:center; justify-content:center; z-index:50; }
.modal { background:var(--card); border-radius:10px; padding:16px; width:min(720px,92vw); max-height:86vh; overflow:auto; }
.modal-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:12px; }
.modal-head h3 { font-size:16px; min-width:0; word-break:break-all; margin:0; }
.modal-close { flex:0 0 auto; border:0; background:transparent; color:var(--muted); cursor:pointer; font-size:24px; line-height:1; padding:0 4px; white-space:nowrap; }
.modal-close:hover { color:var(--text); }
.field { display:flex; flex-direction:column; gap:4px; margin:8px 0; }
</style>
