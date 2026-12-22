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

export interface RecordStream {
  path: string
  start: number
  end: number
  duration: number
  size: number
  segments: number
}
export interface Settings {
  server: {
    ingestRtmpPort: number
    ingestHttpPort: number
    playRtmpPort: number
    playHttpPort: number
    playbackHttpPort: number
    adminHttpPort: number
    registryPort: number
    proxyUrl?: string
  }
  recorder: { enabled: boolean; recordPath: string; fragmentDurationMs: number; segmentDurationMs: number }
  admin: { username: string }
}

export interface RelaySource {
  id: string
  name: string
  type: 'http-flv' | 'ws-flv' | 'hls' | 'rtsp'
  url: string
  localPath: string
  autoStart: boolean
  autoRecord: boolean
  audioPolicy: 'use' | 'ignore'
  useProxy: boolean
  headers: Record<string, string>
  status: 'STOPPED' | 'CONNECTING' | 'RUNNING' | 'RETRYING' | 'ERROR'
  reason: string
  retryCount: number
  ownerPid: number
  epoch: number
  lastConnectedAt: number
  lastErrorAt: number
  bytesReadRate: number
  videoCodecName: string
  audioCodecName: string
  videoWidth: number
  videoHeight: number
  videoFps: number
}

export interface CoverInfo {
  file: string
  generatedAt: number
  source: string
}
