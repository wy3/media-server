<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StreamInfo } from '@/types'
import { useAdminStore } from '@/stores/admin'
import { formatBytes, formatBitrate, formatDuration } from '@/utils/format'

const props = defineProps<{ path: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const store = useAdminStore()
const st = computed<StreamInfo | null>(() => store.streams.find(x => x.publishStreamPath === props.path) || null)
const uptime = computed(() => st.value?.startTimestamp && st.value?.currentTimestamp
  ? Math.max(0, Math.floor((st.value.currentTimestamp - st.value.startTimestamp) / 1000)) : 0)
</script>

<template>
  <div class="modal-backdrop" @click.self="emit('close')">
    <div class="modal">
      <div class="modal-head"><h3>{{ t('detail.title', { path }) }}</h3><button @click="emit('close')">×</button></div>
      <template v-if="st">
        <h4>{{ t('detail.basic') }}</h4>
        <dl><dt>{{ t('detail.path') }}</dt><dd>{{ st.publishStreamPath }}</dd>
          <dt>{{ t('detail.status') }}</dt><dd>{{ t('conn.connected') }}</dd>
          <dt>{{ t('detail.duration') }}</dt><dd>{{ formatDuration(uptime) }}</dd>
          <dt>{{ t('detail.bytes') }}</dt><dd>{{ formatBytes(st.bytesRead) }}</dd>
          <dt>{{ t('detail.bitrate') }}</dt><dd>{{ formatBitrate(st.bytesReadRate) }}</dd></dl>
        <h4>{{ t('detail.video') }}</h4>
        <dl><dt>{{ t('detail.codec') }}</dt><dd>{{ st.videoCodecName || '-' }}</dd>
          <dt>{{ t('detail.resolution') }}</dt><dd>{{ st.videoWidth ? `${st.videoWidth}×${st.videoHeight}` : '-' }}</dd>
          <dt>{{ t('detail.fps') }}</dt><dd>{{ st.videoFps || '-' }}</dd>
          <dt>{{ t('detail.profile') }}</dt><dd>{{ st.videoProfileName || '-' }}</dd>
          <dt>{{ t('detail.level') }}</dt><dd>{{ st.videoLevel || '-' }}</dd></dl>
        <h4>{{ t('detail.audio') }}</h4>
        <dl><dt>{{ t('detail.codec') }}</dt><dd>{{ st.audioCodecName || '-' }}</dd>
          <dt>{{ t('detail.profile') }}</dt><dd>{{ st.audioProfileName || '-' }}</dd>
          <dt>{{ t('detail.samplerate') }}</dt><dd>{{ st.audioSamplerate || '-' }} Hz</dd>
          <dt>{{ t('detail.channels') }}</dt><dd>{{ st.audioChannels || '-' }}</dd></dl>
      </template>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.4); display:flex; align-items:center; justify-content:center; z-index:50; }
.modal { background: var(--card); border-radius:10px; padding:16px; width:min(560px,92vw); max-height:86vh; overflow:auto; }
.modal-head { display:flex; justify-content:space-between; align-items:center; }
dl { display:grid; grid-template-columns: 120px 1fr; gap:6px 12px; margin:10px 0; }
dt { color:var(--muted); } dd { word-break:break-all; }
</style>
