import { createI18n } from 'vue-i18n'
import { messages } from './messages'

const saved = localStorage.getItem('admin_lang')
const initial = saved || (navigator.language.toLowerCase().startsWith('zh') ? 'zh-CN' : 'en-US')

export const i18n = createI18n({
  legacy: false,
  locale: initial,
  fallbackLocale: 'zh-CN',
  messages,
})

export function setLocale(lang: string): void {
  i18n.global.locale.value = lang as 'zh-CN' | 'en-US'
  localStorage.setItem('admin_lang', lang)
}
