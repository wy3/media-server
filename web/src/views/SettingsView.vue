<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAdminStore } from '@/stores/admin'
import { useAdminData } from '@/composables/useAdminData'

const { t } = useI18n()
const store = useAdminStore()
const { getProxyUrl, setProxyUrl } = useAdminData()
const settings = computed(() => store.settings)
const proxyUrl = ref('')
const proxySaved = ref(false)
const proxyError = ref('')

async function loadProxy(): Promise<void> {
  try { proxyUrl.value = await getProxyUrl() } catch { proxyUrl.value = '' }
}
async function saveProxy(): Promise<void> {
  proxySaved.value = false
  proxyError.value = ''
  try {
    const r = await setProxyUrl(proxyUrl.value.trim())
    if (r.ok) {
      proxySaved.value = true
      await loadProxy()
    } else {
      proxyError.value = r.reason
    }
  } catch (e) {
    proxyError.value = e instanceof Error ? e.message : String(e)
  }
}
onMounted(loadProxy)
</script>

<template>
  <section class="settings">
    <div class="panel-card"><h3>{{ t('settings.servicePorts') }}</h3>
      <dl v-if="settings">
        <dt>{{ t('settings.ingestRtmp') }}</dt><dd>{{ settings.server.ingestRtmpPort }}</dd>
        <dt>{{ t('settings.ingestHttp') }}</dt><dd>{{ settings.server.ingestHttpPort }}</dd>
        <dt>{{ t('settings.playRtmp') }}</dt><dd>{{ settings.server.playRtmpPort }}</dd>
        <dt>{{ t('settings.playHttp') }}</dt><dd>{{ settings.server.playHttpPort }}</dd>
        <dt>{{ t('settings.playbackHttp') }}</dt><dd>{{ settings.server.playbackHttpPort }}</dd>
        <dt>{{ t('settings.adminHttp') }}</dt><dd>{{ settings.server.adminHttpPort }}</dd>
        <dt>{{ t('settings.registry') }}</dt><dd>{{ settings.server.registryPort }}</dd>
      </dl>
    </div>
    <div class="panel-card"><h3>{{ t('settings.proxy') }}</h3>
      <p class="muted">{{ t('settings.proxyHint') }}</p>
      <div class="proxy-row">
        <input v-model="proxyUrl" type="text" :placeholder="t('settings.proxyPlaceholder')" />
        <button class="btn" @click="saveProxy">{{ t('action.save') }}</button>
        <span v-if="proxySaved" class="saved">{{ t('settings.saved') }}</span>
        <span v-if="proxyError" class="error">{{ proxyError }}</span>
      </div>
    </div>
    <div class="panel-card"><h3>{{ t('settings.recorder') }}</h3>
      <dl v-if="settings">
        <dt>{{ t('settings.recorderEnabled') }}</dt><dd>{{ settings.recorder.enabled ? t('settings.on') : t('settings.off') }}</dd>
        <dt>{{ t('settings.recordPath') }}</dt><dd>{{ settings.recorder.recordPath }}</dd>
        <dt>{{ t('settings.fragment') }}</dt><dd>{{ settings.recorder.fragmentDurationMs }} ms</dd>
        <dt>{{ t('settings.segment') }}</dt><dd>{{ settings.recorder.segmentDurationMs }} ms</dd>
      </dl>
    </div>
    <div class="panel-card"><h3>{{ t('settings.admin') }}</h3>
      <dl v-if="settings"><dt>{{ t('settings.username') }}</dt><dd>{{ settings.admin.username }}</dd></dl>
    </div>
  </section>
</template>

<style scoped>
.settings { padding:16px; display:grid; gap:16px; }
.panel-card { background:var(--card); border:1px solid var(--border); border-radius:10px; padding:14px 16px; }
dl { display:grid; grid-template-columns:160px 1fr; gap:8px 12px; margin-top:12px; }
dt { color:var(--muted); }
.proxy-row { display:flex; align-items:center; gap:8px; margin-top:12px; }
.proxy-row input { flex:1; padding:8px 10px; border:1px solid var(--border); border-radius:6px; }
.saved { color:#16a34a; font-size:12px; }
.error { color:var(--danger); font-size:12px; }
</style>
