<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * 直播封面放大预览弹窗。
 *
 * 大图使用独立版本号，定时重新请求静态文件以跟随服务端封面更新。
 */
const props = defineProps<{ path: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
/** 大图版本号。 */
const version = ref(0)
let timer: number | undefined

/** 大图地址，带缓存破坏参数。 */
const src = computed(() => {
  const name = props.path.replace(/[^\w\u4e00-\u9fa5-]+/g, '_').replace(/^_+|_+$/g, '') || 'default'
  return `/covers/${encodeURIComponent(name)}.jpg?v=zoom-${version.value}`
})

/** 按 Escape 键关闭弹窗。 */
function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') emit('close')
}

watch(() => props.path, () => { version.value = 0 })
onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  timer = window.setInterval(() => { version.value += 1 }, 60000)
})
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  if (timer !== undefined) window.clearInterval(timer)
})
</script>

<template>
  <div class="modal-backdrop" @click.self="emit('close')">
    <div class="modal" role="dialog" aria-modal="true">
      <div class="modal-head">
        <h3>{{ t('live.coverZoomTitle', { path }) }}</h3>
        <button type="button" :aria-label="t('action.cancel')" @click="emit('close')">×</button>
      </div>
      <img class="cover-large" :src="src" :alt="t('table.cover')" />
      <p class="modal-foot">{{ t('live.coverAutoRefresh', { seconds: 60 }) }}</p>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop { position: fixed; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; background: rgba(2,6,23,.74); }
.modal { width: min(960px, 94vw); max-height: 92vh; display: flex; flex-direction: column; padding: 16px; border-radius: 12px; background: var(--card); box-shadow: 0 24px 64px rgba(0,0,0,.35); }
.modal-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 12px; }
.modal-head h3 { font-size: 16px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.modal-head button { border: 0; background: transparent; color: var(--muted); cursor: pointer; font-size: 24px; line-height: 1; }
.cover-large { width: 100%; max-height: 74vh; object-fit: contain; border-radius: 8px; background: #0f172a; }
.modal-foot { margin-top: 10px; color: var(--muted); font-size: 12px; text-align: center; }
</style>
