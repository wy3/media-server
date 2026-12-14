<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import StatCard from '@/components/StatCard.vue'
import BandwidthChart from '@/components/BandwidthChart.vue'
import { formatBytes, formatBitrate, formatDuration } from '@/utils/format'
import { useAdminStore } from '@/stores/admin'

const { t } = useI18n()
const store = useAdminStore()

const history = ref<Array<{ time: number; in: number; out: number }>>([])
const selectedNic = ref('')
const s = computed(() => store.stats)

// 可选网卡列表；默认跟随后端选中第一块非 lo 网卡
const nicOptions = computed(() => s.value?.nics?.map(n => n.name) || [])
watch(nicOptions, (names) => {
  if (names.length && !names.includes(selectedNic.value)) {
    selectedNic.value = s.value?.nicName && names.includes(s.value.nicName) ? s.value.nicName : names[0]
  }
}, { immediate: true })

// 当前选中网卡的实时速率
const currentNic = computed(() => {
  const nics = s.value?.nics || []
  return nics.find(n => n.name === selectedNic.value) || null
})
// 后端 nicInBps/nicOutBps 是字节/秒，图表与文案统一用比特/秒
const nicInBps = computed(() => (currentNic.value?.inBps ?? s.value?.nicInBps ?? 0) * 8)
const nicOutBps = computed(() => (currentNic.value?.outBps ?? s.value?.nicOutBps ?? 0) * 8)

watch(() => store.stats, () => {
  history.value.push({ time: Date.now(), in: nicInBps.value, out: nicOutBps.value })
  if (history.value.length > 60) history.value.shift()
}, { immediate: true })

// 切换网卡时清空历史，避免把不同网卡的数据画在一起
watch(selectedNic, () => { history.value = [] })

const cards = computed(() => [
  { label: t('stat.publish'), value: String(s.value?.publishCount || 0) },
  { label: t('stat.play'), value: String(s.value?.playCount || 0) },
  { label: t('stat.uptime'), value: formatDuration(s.value?.uptime || 0) },
  { label: t('stat.memory'), value: formatBytes(s.value?.memory || 0), sub: `${t('stat.peak')} ${formatBytes(s.value?.memoryPeak || 0)}` },
  { label: t('stat.workers'), value: String(s.value?.workerCount || 0) },
  { label: t('stat.cpu'), value: `${s.value?.cpuPercent || 0}%` },
  { label: t('stat.nic'), value: `${formatBitrate(nicInBps.value)} / ${formatBitrate(nicOutBps.value)}`, sub: selectedNic.value },
])
</script>

<template>
  <section class="dashboard">
    <div class="stat-grid">
      <StatCard v-for="c in cards" :key="c.label" :label="c.label" :value="c.value" :sub="c.sub" />
    </div>
    <div class="panel-card">
      <div class="card-head">
        <h3>{{ t('dashboard.bandwidth') }}</h3>
        <div class="head-right">
          <select v-if="nicOptions.length" v-model="selectedNic" class="nic-select" :aria-label="t('stat.nic')">
            <option v-for="name in nicOptions" :key="name" :value="name">{{ name }}</option>
          </select>
          <span class="muted">{{ t('dashboard.bandwidthHint') }}</span>
        </div>
      </div>
      <BandwidthChart :history="history" />
    </div>
  </section>
</template>

<style scoped>
.dashboard { padding: 16px; }
.stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
.panel-card { margin-top: 16px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; }
.card-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
.muted { color: var(--muted); font-size: 12px; }
.head-right { display: flex; align-items: center; gap: 12px; }
.nic-select { background: var(--card); color: inherit; border: 1px solid var(--border); border-radius: 6px; padding: 4px 8px; font-size: 12px; }
</style>
