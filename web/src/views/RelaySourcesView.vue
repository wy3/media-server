<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useRelaySources } from '@/composables/useRelaySources'
import type { RelaySource } from '@/types'
import RelaySourceTable from '@/components/relay/RelaySourceTable.vue'
import RelaySourceFormDialog from '@/components/relay/RelaySourceFormDialog.vue'

const router = useRouter()
const { sources, loading, error, refresh, save, remove, start, stop, startAutoRefresh } = useRelaySources()
const editing = ref<RelaySource | null>(null)
const formVisible = ref(false)
const actionError = ref('')

/**
 * 标题栏刷新。
 */
async function onRefresh(): Promise<void> {
  await refresh()
}

/**
 * 打开新增表单。
 */
function openAdd(): void {
  editing.value = null
  formVisible.value = true
}

/**
 * 打开编辑表单。
 */
function openEdit(source: RelaySource): void {
  editing.value = source
  formVisible.value = true
}

/**
 * 保存表单。
 */
async function onSave(source: RelaySource): Promise<void> {
  actionError.value = ''
  const result = await save(source)
  if (!result.ok) {
    actionError.value = result.reason
    return
  }
  formVisible.value = false
}

/**
 * 删除远端源。
 */
async function onRemove(id: string): Promise<void> {
  actionError.value = ''
  const result = await remove(id)
  if (!result.ok) actionError.value = result.reason
}

/**
 * 启动远端源。
 */
async function onStart(id: string): Promise<void> {
  actionError.value = ''
  const result = await start(id)
  if (!result.ok) actionError.value = result.reason
}

/**
 * 停止远端源。
 */
async function onStop(id: string): Promise<void> {
  actionError.value = ''
  const result = await stop(id)
  if (!result.ok) actionError.value = result.reason
}

/**
 * 打开直播管理并定位本地路径。
 */
function openLive(path: string): void {
  void router.push({ name: 'live', query: { path } })
}

onMounted(() => {
  void refresh()
  startAutoRefresh()
})
</script>

<template>
  <section>
    <RelaySourceTable
      :sources="sources"
      :loading="loading"
      :action-error="actionError || error"
      @add="openAdd"
      @edit="openEdit"
      @start="onStart"
      @stop="onStop"
      @remove="onRemove"
      @open-live="openLive"
      @refresh="onRefresh"
    />
    <RelaySourceFormDialog
      v-if="formVisible"
      :source="editing"
      @close="formVisible = false"
      @save="onSave"
    />
  </section>
</template>
