<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import * as echarts from 'echarts/core'
import { LineChart } from 'echarts/charts'
import { GridComponent, TooltipComponent, LegendComponent } from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'
import { useI18n } from 'vue-i18n'
import { formatBitrate, formatCompactBitrate, formatClock } from '@/utils/format'

echarts.use([LineChart, GridComponent, TooltipComponent, LegendComponent, CanvasRenderer])

type Point = { time: number; in: number; out: number }
const props = defineProps<{ history: Point[] }>()
const { t } = useI18n()
const el = ref<HTMLDivElement | null>(null)
let chart: echarts.ECharts | null = null

function render(): void {
  if (!el.value) return
  if (!chart) chart = echarts.init(el.value)
  const times = props.history.map(d => formatClock(d.time))
  chart.setOption({
    tooltip: {
      trigger: 'axis',
      formatter: (params: any) => {
        const idx = params[0]?.dataIndex ?? 0
        const lines = params.map((p: any) => `${p.seriesName}: ${formatBitrate(p.value)}`)
        return [times[idx] || '', ...lines].join('<br/>')
      },
    },
    legend: { data: ['in', 'out'], top: 0, right: 0 },
    grid: { left: 8, right: 16, top: 32, bottom: 8, containLabel: true },
    xAxis: {
      type: 'category',
      boundaryGap: false,
      data: times,
      axisLabel: { hideOverlap: true },
    },
    yAxis: {
      type: 'value',
      min: 0,
      axisLabel: { formatter: (v: number) => formatCompactBitrate(v) },
      splitLine: { lineStyle: { opacity: 0.4 } },
    },
    series: [
      { name: 'in', type: 'line', smooth: true, showSymbol: false, data: props.history.map(d => d.in) },
      { name: 'out', type: 'line', smooth: true, showSymbol: false, data: props.history.map(d => d.out) },
    ],
  })
}

function resize(): void { chart?.resize() }
onMounted(() => { render(); window.addEventListener('resize', resize) })
onBeforeUnmount(() => { window.removeEventListener('resize', resize); chart?.dispose(); chart = null })
watch(() => props.history, render, { deep: true })
</script>

<template>
  <div ref="el" class="chart"></div>
</template>

<style scoped>
.chart { width: 100%; height: 220px; }
</style>
