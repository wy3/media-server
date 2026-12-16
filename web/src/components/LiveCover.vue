<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * 直播列表封面单元的展示与刷新逻辑。
 *
 * 封面由 cover 进程定期生成；页面按同样的周期重新请求静态文件，
 * 请求带时间戳查询参数，避免浏览器缓存导致画面不更新。
 * 图片元素始终渲染，加载成功时隐藏占位画面，失败时覆盖占位画面。
 */
const props = defineProps<{ path: string; refreshSeconds: number }>()
const emit = defineEmits<{ zoom: [path: string] }>()
const { t } = useI18n()

/** 图片是否加载成功，失败或尚未生成时显示占位画面。 */
const loaded = ref(false)
/** 图片版本号，仅用于绕开浏览器缓存。 */
const version = ref(0)
/** 定时刷新句柄。 */
let timer: number | undefined

/** 封面静态文件地址，带缓存破坏参数。 */
const src = computed(() => {
  const name = props.path.replace(/[^\w\u4e00-\u9fa5-]+/g, '_').replace(/^_+|_+$/g, '') || 'default'
  return `/covers/${encodeURIComponent(name)}.jpg?v=${version.value}`
})

onMounted(() => {
  timer = window.setInterval(() => { version.value += 1 }, Math.max(5, props.refreshSeconds) * 1000)
})

onBeforeUnmount(() => {
  if (timer !== undefined) window.clearInterval(timer)
})
</script>

<template>
  <div class="cover-wrap" :title="t('live.coverAutoRefresh', { seconds: refreshSeconds })">
    <button class="cover-button" type="button" :title="t('live.coverZoom')" @click="emit('zoom', path)">
      <img
        class="cover-thumb"
        :src="src"
        :alt="t('table.cover')"
        @load="loaded = true"
        @error="loaded = false"
      />
      <span v-if="!loaded" class="cover-placeholder">
        <svg class="placeholder-icon" viewBox="0 0 48 48" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <rect x="5" y="9" width="38" height="30" rx="4" />
          <circle cx="17" cy="20" r="4" />
          <path d="M8 35l10-10 7 7 6-6 9 9" />
        </svg>
        <span class="placeholder-text">{{ t('live.noCover') }}</span>
      </span>
      <span class="cover-zoom" aria-hidden="true">⤢</span>
    </button>
  </div>
</template>

<style scoped>
.cover-wrap { width: 96px; }
.cover-button { position: relative; display: block; width: 88px; height: 52px; padding: 0; border: 1px solid var(--border); border-radius: 6px; overflow: hidden; cursor: pointer; background: #0f172a; }
.cover-thumb { width: 100%; height: 100%; object-fit: cover; display: block; }
.cover-placeholder { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; background: linear-gradient(135deg, #f8fafc, #e2e8f0); color: var(--muted); }
.cover-button:hover .cover-placeholder { color: var(--primary); }
.placeholder-icon { height: 28px; }
.placeholder-text { font-size: 9px; line-height: 1.2; text-align: center; padding: 0 3px; }
.cover-zoom { position: absolute; right: 4px; bottom: 2px; padding: 1px 4px; border-radius: 4px; background: rgba(15,23,42,.72); color: #fff; font-size: 12px; opacity: 0; transition: opacity .15s ease; }
.cover-button:hover .cover-zoom, .cover-button:focus-visible .cover-zoom { opacity: 1; }
</style>
