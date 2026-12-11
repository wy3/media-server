export interface StreamInfo {
  publishStreamPath: string
  cover?: string
  coverGeneratedAt?: number
  coverSource?: string
  id?: string
  bytesRead?: number
  bytesReadRate?: number
  startTimestamp?: number
  currentTimestamp?: number
  hasAudio?: boolean
  hasVideo?: boolean
  videoWidth?: number
  videoHeight?: number
  videoFps?: number
  videoCodecName?: string
  videoProfileName?: string
  videoLevel?: number
  audioCodecName?: string
  audioProfileName?: string
  audioSamplerate?: number
  audioChannels?: number
}

export interface PlayCount { path: string; count: number }
export interface NicStats {
  name: string
  inBps: number
  outBps: number
}
export interface ServerStats {
  publishCount: number
  playCount: number
  uptime: number
  memory: number
  memoryPeak: number
  cpuPercent: number
  workerCount: number
  nicInBps: number
  nicOutBps: number
  nicName: string
  nics: NicStats[]
  publishBitrate: number
  playBitrate: number
  time: number
}
export interface MonitorSnapshot {
  type: 'snapshot'
  stats: ServerStats
  streams: StreamInfo[]
  playCounts: PlayCount[]
  time: number
}
export interface RecordFile {
  path: string
  start: number
  end: number
  duration: number
  file: string
}
export interface Settings {
  server: { playHttpPort: number }
  recorder: { enabled: boolean; recordPath: string; fragmentDurationMs: number; segmentDurationMs: number }
  admin: { username: string }
}

export interface CoverInfo {
  file: string
  generatedAt: number
  source: string
}
