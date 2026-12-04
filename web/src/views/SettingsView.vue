<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAdminStore } from '@/stores/admin'

const { t } = useI18n()
const store = useAdminStore()
const settings = computed(() => store.settings)
</script>

<template>
  <section class="settings">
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
</style>
