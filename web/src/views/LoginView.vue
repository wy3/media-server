<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAdminStore } from '@/stores/admin'
import { createApi } from '@/composables/useApi'
import { setLocale } from '@/i18n'

const { t, locale } = useI18n()
const store = useAdminStore()
const router = useRouter()
const username = ref('admin')
const password = ref('')
const error = ref('')
const api = createApi(() => store.token, () => store.setToken(''))

async function submit(): Promise<void> {
  error.value = ''
  try {
    const result = await api<{ token: string } | null>('login', { username: username.value, password: password.value })
    if (!result?.token) {
      error.value = t('login.invalidCredentials')
      return
    }
    store.setToken(result.token)
    await router.push({ name: 'dashboard' })
  } catch {
    error.value = t('login.failed')
  }
}

function changeLang(e: Event): void {
  setLocale((e.target as HTMLSelectElement).value)
}
</script>

<template>
  <div class="login-wrap">
    <div class="login-card">
      <select class="lang-select login-lang" :value="locale" @change="changeLang" :aria-label="t('lang.label')">
        <option value="zh-CN">简体中文</option>
        <option value="en-US">English</option>
      </select>
      <h1>{{ t('app.title') }}</h1>
      <p class="login-sub">{{ t('login.subtitle') }}</p>
      <form @submit.prevent="submit">
        <label class="field"><span>{{ t('login.username') }}</span><input v-model="username" required /></label>
        <label class="field"><span>{{ t('login.password') }}</span><input v-model="password" type="password" :placeholder="t('login.passwordPlaceholder')" required /></label>
        <p v-if="error" class="error">{{ error }}</p>
        <button class="btn primary block" type="submit">{{ t('login.submit') }}</button>
      </form>
    </div>
  </div>
</template>
