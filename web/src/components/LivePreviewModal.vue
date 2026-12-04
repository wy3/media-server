<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StreamInfo } from '@/types'
import { useAdminStore } from '@/stores/admin'

const props = defineProps<{ stream: StreamInfo | null }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const store = useAdminStore()
const videoRef = ref<HTMLVideoElement | null>(null)
const msg = ref('')
let player: any = null

function canPlayHEVC(): boolean {
  const v = document.createElement('video')
  return !!(v.canPlayType && v.canPlayType('video/mp4; codecs="hvc1.1.6.L93.B0"'))
}
function previewUrl(path: string): string {
  const p = path.startsWith('/') ? path : '/' + path
  const port = (store.settings as any)?.server?.playHttpPort || 0
  if (port && port !== Number(location.port || 80)) {
    return `${location.protocol}//${location.hostname}:${port}${p}.flv`
  }
  return `${p}.flv`
}

async function open(): Promise<void> {
  destroy()
  if (!props.stream) return
  const path = props.stream.publishStreamPath
  msg.value = t('live.connecting', { path })
  if ((props.stream.videoCodecName || '').toUpperCase().includes('265') && !canPlayHEVC()) {
    msg.value = t('live.hevcUnsupported')
    return
  }
  const mod = await import('mpegts.js').catch(() => null)
  const mpegts = (mod as any)?.default || (mod as any)
  if (!mpegts || !videoRef.value) {
    msg.value = t('live.mpegtsMissing')
    return
  }
  try {
    // 该浏览器内核可能不支持 AAC 的 MSE SourceBuffer；用后端参数直接关闭音轨，
    // 比播放器侧配置更可靠（mpegts.js 此版本没有 disableAudio 配置项）。
    const url = previewUrl(path) + '?disableAudio=1'
    player = mpegts.createPlayer({
      type: 'flv',
      url,
      isLive: true,
      cors: true,
      autoplay: true,
    })
    player.attachMediaElement(videoRef.value)
    player.load()
    // 不 await play()：后台标签/省电策略会拒绝该 promise，但播放器已加载数据，
    // 回到前台后仍可播放；把拒绝当成失败会误报并中断预览流程。
    void player.play().catch(() => {})
    msg.value = ''
  } catch (e) {
    msg.value = t('live.startFailed', { msg: (e as Error).message })
  }
}
function destroy(): void {
  try { player?.destroy() } catch {}
  player = null
}
watch(() => props.stream, () => { if (props.stream) void open() }, { immediate: true })
onBeforeUnmount(destroy)
</script>

<template>
  <div v-if="stream" class="modal-backdrop" @click.self="emit('close')">
    <div class="modal">
      <div class="modal-head"><h3>{{ t('live.previewTitle', { path: stream.publishStreamPath }) }}</h3><button @click="emit('close')">×</button></div>
      <video ref="videoRef" controls autoplay muted></video>
      <p v-if="msg" class="muted">{{ msg }}</p>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.4); display: flex; align-items: center; justify-content: center; z-index: 50; }
.modal { background: var(--card); border-radius: 10px; padding: 16px; width: min(720px, 92vw); }
.modal-head { display: flex; justify-content: space-between; align-items: center; }
video { width: 100%; margin-top: 12px; background: #000; }
</style>
