export function formatBytes(n = 0): string {
  if (n < 1024) return `${n} B`
  const units = ['KB', 'MB', 'GB', 'TB']
  let value = n / 1024
  let i = 0
  while (value >= 1024 && i < units.length - 1) {
    value /= 1024
    i++
  }
  return `${value.toFixed(1)} ${units[i]}`
}

/**
 * 比特率格式化：入参是 bits/s，输出 bps / Kbps / Mbps / Gbps。
 *
 * 注意与 formatBytes 区分：码率是比特口径，网卡的字节速率需先 ×8 再传进来。
 */
export function formatBitrate(bps = 0): string {
  if (!bps) return '0'
  const units = ['bps', 'Kbps', 'Mbps', 'Gbps', 'Tbps']
  let value = bps
  let i = 0
  while (value >= 1000 && i < units.length - 1) {
    value /= 1000
    i++
  }
  return `${value.toFixed(i === 0 ? 0 : 1)} ${units[i]}`
}

/** 图表 Y 轴刻度用紧凑单位（1.5K / 2M），避免完整单位撑满刻度区。 */
export function formatCompactBitrate(bps = 0): string {
  if (!bps) return '0'
  const units = ['', 'K', 'M', 'G', 'T']
  let value = bps
  let i = 0
  while (value >= 1000 && i < units.length - 1) {
    value /= 1000
    i++
  }
  const num = i === 0 || value >= 10 ? Math.round(value).toString() : value.toFixed(1)
  return `${num}${units[i]}`
}

/** 图表横轴时间标签：HH:mm:ss */
export function formatClock(ms = 0): string {
  const d = new Date(ms)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

export function formatDuration(seconds = 0): string {
  const s = Math.max(0, Math.floor(seconds))
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  const sec = s % 60
  if (h > 0) return `${h}:${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`
  return `${m}:${String(sec).padStart(2, '0')}`
}

export function formatTime(ms = 0): string {
  if (!ms) return '-'
  return new Date(ms).toLocaleString()
}

export function toLocalInput(ms = 0): string {
  const d = new Date(ms)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
