import { defineStore } from 'pinia'
import { shallowRef, ref } from 'vue'
import type { MonitorSnapshot, ServerStats, Settings, StreamInfo, PlayCount, CoverInfo } from '@/types'

export const useAdminStore = defineStore('admin', () => {
  const token = ref(localStorage.getItem('admin_token') || '')
  const connected = ref(true)
  const settings = shallowRef<Settings | null>(null)
  const stats = shallowRef<ServerStats | null>(null)
  const streams = shallowRef<StreamInfo[]>([])
  const playCounts = shallowRef<PlayCount[]>([])
  const covers = shallowRef<Record<string, CoverInfo>>({})

  function setToken(value: string): void {
    token.value = value
    if (value) localStorage.setItem('admin_token', value)
    else localStorage.removeItem('admin_token')
  }

  function applySnapshot(snapshot: MonitorSnapshot): void {
    stats.value = snapshot.stats
    streams.value = snapshot.streams || []
    playCounts.value = snapshot.playCounts || []
    connected.value = true
  }

  const playCountMap = (): Record<string, number> => {
    const map: Record<string, number> = {}
    for (const item of playCounts.value || []) map[item.path] = item.count
    return map
  }

  return { token, connected, settings, stats, streams, playCounts, covers, setToken, applySnapshot, playCountMap }
})
