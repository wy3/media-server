import { onUnmounted, ref, shallowRef } from 'vue'
import { useAdminData } from './useAdminData'
import type { RelaySource } from '@/types'

/**
 * 远端源页面的数据加载与操作。
 */
export function useRelaySources() {
  const { relaySources, saveRelaySource, removeRelaySource, startRelaySource, stopRelaySource } = useAdminData()
  const sources = shallowRef<RelaySource[]>([])
  const loading = ref(false)
  const error = ref('')
  let timer = 0

  /**
   * 刷新远端源列表。
   */
  async function refresh(): Promise<void> {
    loading.value = true
    try {
      sources.value = await relaySources()
      error.value = ''
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
    } finally {
      loading.value = false
    }
  }

  /**
   * 保存远端源配置。
   */
  async function save(source: RelaySource): Promise<{ ok: boolean; reason: string }> {
    const result = await saveRelaySource(source)
    if (result.ok) await refresh()
    return result
  }

  /**
   * 删除远端源。
   */
  async function remove(id: string): Promise<{ ok: boolean; reason: string }> {
    const result = await removeRelaySource(id)
    if (result.ok) await refresh()
    return result
  }

  /**
   * 启动远端源。
   */
  async function start(id: string): Promise<{ ok: boolean; reason: string }> {
    const result = await startRelaySource(id)
    if (result.ok) await refresh()
    return result
  }

  /**
   * 停止远端源。
   */
  async function stop(id: string): Promise<{ ok: boolean; reason: string }> {
    const result = await stopRelaySource(id)
    if (result.ok) await refresh()
    return result
  }

  function startAutoRefresh(): void {
    if (timer) return
    timer = window.setInterval(() => void refresh(), 3000)
  }

  onUnmounted(() => {
    if (timer) window.clearInterval(timer)
  })

  return { sources, loading, error, refresh, save, remove, start, stop, startAutoRefresh }
}
