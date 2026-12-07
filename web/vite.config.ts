import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath, URL } from 'node:url'

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  base: '/admin/',
  build: {
    outDir: '../public/admin',
    emptyOutDir: true,
    assetsDir: 'assets',
  },
  server: {
    proxy: {
      '/api': 'http://127.0.0.1:18099',
      '/playback': 'http://127.0.0.1:18082',
      '/ws': {
        target: 'ws://127.0.0.1:18099',
        ws: true,
      },
    },
  },
})
