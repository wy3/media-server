<script setup lang="ts">
import { reactive, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RelaySource } from '@/types'

const props = defineProps<{ source: RelaySource | null }>()
const emit = defineEmits<{
  close: []
  save: [source: RelaySource]
}>()

const { t } = useI18n()

/**
 * 新建表单的默认值。
 */
function emptySource(): RelaySource {
  return {
    id: '', name: '', type: 'http-flv', url: '', localPath: `/live/relay_${Date.now()}`,
    autoStart: true, autoRecord: false, audioPolicy: 'use', useProxy: false, headers: {}, status: 'STOPPED', reason: '',
    retryCount: 0, ownerPid: 0, epoch: 0, lastConnectedAt: 0, lastErrorAt: 0, bytesReadRate: 0,
    videoCodecName: '', audioCodecName: '', videoWidth: 0, videoHeight: 0, videoFps: 0,
  }
}

const form = reactive<RelaySource>(emptySource())

watch(() => props.source, (value) => {
  if (value) {
    Object.assign(form, value)
    if (typeof value.useProxy !== 'boolean') form.useProxy = false
  } else {
    Object.assign(form, emptySource())
  }
}, { immediate: true })

/**
 * 提交表单。
 */
function submit(): void {
  emit('save', { ...form })
}
</script>

<template>
  <div class="modal-backdrop" @click.self="emit('close')">
    <div class="modal">
      <div class="modal-head">
        <h3>{{ source ? t('relay.edit') : t('relay.add') }}</h3>
        <button @click="emit('close')">×</button>
      </div>
      <div class="form">
        <label class="field">
          <span>{{ t('relay.id') }}</span>
          <input v-model="form.id" :disabled="!!source" />
        </label>
        <label class="field">
          <span>{{ t('relay.name') }}</span>
          <input v-model="form.name" />
        </label>
        <label class="field">
          <span>{{ t('relay.type') }}</span>
          <select v-model="form.type">
            <option value="http-flv">HTTP-FLV</option>
            <option value="ws-flv">WS-FLV</option>
            <option value="hls">HLS</option>
            <option value="rtsp">RTSP</option>
          </select>
        </label>
        <label class="field">
          <span>{{ t('relay.url') }}</span>
          <input v-model="form.url" />
        </label>
        <label class="field">
          <span>{{ t('relay.localPath') }}</span>
          <input v-model="form.localPath" />
        </label>
        <label class="check">
          <input v-model="form.autoStart" type="checkbox" />
          <span>{{ t('relay.autoStart') }}</span>
        </label>
        <label class="check">
          <input v-model="form.autoRecord" type="checkbox" />
          <span>{{ t('relay.autoRecord') }}</span>
        </label>
        <label class="check">
          <input v-model="form.useProxy" type="checkbox" />
          <span>{{ t('relay.useProxy') }}</span>
        </label>
      </div>
      <div class="modal-foot">
        <button class="btn" @click="emit('close')">{{ t('action.cancel') }}</button>
        <button class="btn primary" @click="submit">{{ t('action.save') }}</button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.4); display: flex; align-items: center; justify-content: center; z-index: 50; }
.modal { background: var(--card); border-radius: 10px; padding: 16px; width: min(560px,92vw); max-height: 86vh; overflow: auto; }
.modal-head { display: flex; justify-content: space-between; align-items: center; }
.modal-head h3 { font-size: 16px; }
.modal-head button { border: 0; background: transparent; font-size: 22px; line-height: 1; color: var(--muted); cursor: pointer; padding: 0 4px; }
.modal-head button:hover { color: var(--text); }
.form { display: grid; gap: 12px; margin: 16px 0; }
.check { display: flex; flex-direction: row; align-items: center; gap: 8px; font-size: 13px; }
.modal-foot { display: flex; justify-content: flex-end; gap: 8px; }
</style>
