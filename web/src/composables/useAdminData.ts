import { useAdminStore } from '@/stores/admin'
import type { MonitorSnapshot, PlayCount, RecordFile, ServerStats, Settings, StreamInfo } from '@/types'
import { createApi } from './useApi'

export function useAdminData() {
  const store = useAdminStore()
  const api = createApi(
    () => store.token,
    () => store.setToken(''),
  )

  async function loadSettings(): Promise<void> {
    store.settings = await api<Settings>('getSettings')
  }

  async function refreshDashboard(): Promise<void> {
    const [stats, streams, playCounts] = await Promise.all([
      api<ServerStats>('getServerStats'),
      api<StreamInfo[]>('listPushStream'),
      api<PlayCount[]>('getPlayStreamCount'),
    ])
    store.stats = stats
    store.streams = streams || []
    store.playCounts = playCounts || []
    store.connected = true
  }

  async function refreshLive(): Promise<void> {
    const [streams, playCounts] = await Promise.all([
      api<StreamInfo[]>('listPushStream'),
      api<PlayCount[]>('getPlayStreamCount'),
    ])
    store.streams = streams || []
    store.playCounts = playCounts || []
    store.connected = true
  }

  function applySnapshot(snapshot: MonitorSnapshot): void {
    store.applySnapshot(snapshot)
  }

  async function records(): Promise<RecordFile[]> {
    return await api<RecordFile[]>('listRecordFiles')
  }

  async function kick(path: string): Promise<void> {
    await api('admin.kick', { path })
  }

  return { store, api, loadSettings, refreshDashboard, refreshLive, applySnapshot, records, kick }
}
