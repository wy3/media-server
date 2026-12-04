import { onMounted, onUnmounted } from 'vue'
import { useAdminStore } from '@/stores/admin'
import type { MonitorSnapshot } from '@/types'
import { createApi } from './useApi'

export function useMonitor(refreshHttp: () => Promise<void>) {
  const store = useAdminStore()
  let ws: WebSocket | null = null
  let retryTimer = 0
  let pollTimer = 0
  let stopped = false

  const api = createApi(
    () => store.token,
    () => {
      store.setToken('')
    },
  )

  function startFallback(): void {
    if (pollTimer || stopped) return
    pollTimer = window.setInterval(() => {
      void refreshHttp().catch(() => { store.connected = false })
    }, 5000)
  }

  function stopFallback(): void {
    if (pollTimer) window.clearInterval(pollTimer)
    pollTimer = 0
  }

  function connect(): void {
    if (!store.token || ws || stopped) return
    const proto = location.protocol === 'https:' ? 'wss:' : 'ws:'
    const url = `${proto}//${location.host}/ws/admin`
    try {
      ws = new WebSocket(url)
    } catch {
      startFallback()
      return
    }
    ws.onopen = () => ws?.send(JSON.stringify({ token: store.token }))
    ws.onmessage = (event) => {
      let msg: MonitorSnapshot | null = null
      try { msg = JSON.parse(event.data) } catch { return }
      if (msg?.type === 'snapshot') {
        store.applySnapshot(msg)
        stopFallback() // WS 可用时停掉 HTTP 轮询
      }
    }
    ws.onclose = () => {
      ws = null
      if (!stopped && store.token) {
        startFallback()
        retryTimer = window.setTimeout(connect, 3000)
      }
    }
    ws.onerror = () => { store.connected = false }
  }

  onMounted(() => { connect(); startFallback() })
  onUnmounted(() => {
    stopped = true
    stopFallback()
    if (retryTimer) window.clearTimeout(retryTimer)
    ws?.close()
    ws = null
  })

  return { api, connect }
}
