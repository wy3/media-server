<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAdminStore } from '@/stores/admin'
import { setLocale } from '@/i18n'
import { createApi } from '@/composables/useApi'
import { useAdminData } from '@/composables/useAdminData'
import { useMonitor } from '@/composables/useMonitor'

const { t, locale } = useI18n()
const store = useAdminStore()
const router = useRouter()
const api = createApi(() => store.token, () => logout())
const { refreshDashboard, loadSettings } = useAdminData()
useMonitor(refreshDashboard)
void loadSettings()

const nav = [
  { key: 'dashboard', path: '/dashboard' },
  { key: 'live', path: '/live' },
  { key: 'record', path: '/record' },
  { key: 'relay', path: '/relay' },
  { key: 'settings', path: '/settings' },
]

const userLabel = computed(() => t('sidebar.user', { name: store.settings?.admin?.username || 'admin' }))

function logout(): void {
  void api('logout', [store.token]).catch(() => {})
  store.setToken('')
  void router.push({ name: 'login' })
}

function changeLang(e: Event): void {
  setLocale((e.target as HTMLSelectElement).value)
}
</script>

<template>
  <div class="app">
    <aside class="sidebar">
      <div class="brand"><span class="brand-dot"></span>{{ t('brand.name') }}</div>
      <nav>
        <RouterLink v-for="item in nav" :key="item.key" :to="item.path" class="nav-item">
          {{ t(`nav.${item.key}`) }}
        </RouterLink>
      </nav>
      <div class="sidebar-foot">
        <span class="side-user">{{ userLabel }}</span>
        <a class="logout-btn" href="javascript:;" @click="logout">{{ t('sidebar.logout') }}</a>
      </div>
    </aside>
    <main class="main">
      <header class="topbar">
        <h2>{{ t('nav.' + ($route.name as string)) }}</h2>
        <div class="topbar-right">
          <span class="conn-status" :class="{ off: !store.connected }">
            {{ store.connected ? t('conn.connected') : t('conn.failed') }}
          </span>
          <select class="lang-select" :value="locale" @change="changeLang" :aria-label="t('lang.label')">
            <option value="zh-CN">简体中文</option>
            <option value="en-US">English</option>
          </select>
        </div>
      </header>
      <RouterView />
    </main>
  </div>
</template>
