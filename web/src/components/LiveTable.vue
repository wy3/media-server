<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StreamInfo } from '@/types'
import LiveCover from '@/components/LiveCover.vue'
import { useAdminData } from '@/composables/useAdminData'
import { formatBitrate } from '@/utils/format'

const emit = defineEmits<{ preview: [stream: StreamInfo]; detail: [path: string]; zoomCover: [path: string] }>()
const props = defineProps<{ streams: StreamInfo[]; playCountMap: Record<string, number> }>()
const { t } = useI18n()
const { refreshLive, kick, setRecordEnabled, recordSwitches } = useAdminData()
const error = ref('')
const switches = ref<Record<string, boolean>>({})

const rows = computed(() => props.streams)
function codec(st: StreamInfo): string {
  return [st.videoCodecName, st.audioCodecName].filter(Boolean).join(' / ') || '-'
}
async function remove(path: string): Promise<void> {
  if (!window.confirm(t('live.kickConfirm', { path }))) return
  try {
    await kick(path)
    await refreshLive()
  } catch (e) {
    error.value = t('live.kickFailed', { msg: (e as Error).message })
  }
}

async function loadSwitches(): Promise<void> {
  try { switches.value = await recordSwitches() } catch { switches.value = {} }
}
void loadSwitches()

function recordEnabled(path: string): boolean {
  return switches.value[path] !== false
}

async function toggleRecord(path: string): Promise<void> {
  const enabled = !recordEnabled(path)
  try {
    await setRecordEnabled(path, enabled)
    switches.value = { ...switches.value, [path]: enabled }
  } catch (e) {
    error.value = t('live.recordSwitchFailed', { msg: (e as Error).message })
  }
}

onBeforeUnmount(() => {})
</script>

<template>
  <section class="live">
    <div class="toolbar">
      <button class="btn" @click="refreshLive">{{ t('action.refresh') }}</button>
      <span class="muted">{{ t('count.streams', { count: rows.length }) }} · {{ t('live.coverAutoRefresh', { seconds: 60 }) }}</span>
    </div>
    <p v-if="error" class="error">{{ error }}</p>
    <table class="table">
      <thead><tr>
        <th>{{ t('table.cover') }}</th><th>{{ t('table.path') }}</th><th>{{ t('table.resolution') }}</th><th>{{ t('table.fps') }}</th>
        <th>{{ t('table.codec') }}</th><th>{{ t('table.bitrate') }}</th><th>{{ t('table.players') }}</th><th>{{ t('table.actions') }}</th>
      </tr></thead>
      <tbody>
        <tr v-for="st in rows" :key="st.publishStreamPath">
          <td class="cover-cell">
            <LiveCover :path="st.publishStreamPath" :refresh-seconds="60" @zoom="emit('zoomCover', $event)" />
          </td>
          <td>{{ st.publishStreamPath }}</td>
          <td>{{ st.videoWidth ? `${st.videoWidth}×${st.videoHeight}` : '-' }}</td>
          <td>{{ st.videoFps || '-' }}</td>
          <td>{{ codec(st) }}</td>
          <td>{{ formatBitrate(st.bytesReadRate) }}</td>
          <td>{{ playCountMap[st.publishStreamPath] || 0 }}</td>
          <td>
            <button class="btn sm" @click="emit('preview', st)">{{ t('action.preview') }}</button>
            <button class="btn sm" :class="recordEnabled(st.publishStreamPath) ? 'danger' : 'primary'" @click="toggleRecord(st.publishStreamPath)">
              {{ recordEnabled(st.publishStreamPath) ? t('action.recordOff') : t('action.recordOn') }}
            </button>
            <button class="btn sm danger" @click="remove(st.publishStreamPath)">{{ t('action.kick') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>

<style scoped>
.live { padding: 16px; }
.toolbar { display: flex; gap: 12px; align-items: center; margin-bottom: 12px; }
.cover-cell { width: 96px; }
</style>
