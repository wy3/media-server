<script setup lang="ts">
import { computed, ref } from 'vue'
import LiveTable from '@/components/LiveTable.vue'
import LivePreviewModal from '@/components/LivePreviewModal.vue'
import StreamDetailModal from '@/components/StreamDetailModal.vue'
import { useAdminStore } from '@/stores/admin'
import type { StreamInfo } from '@/types'

const store = useAdminStore()
const preview = ref<StreamInfo | null>(null)
const detailPath = ref('')
const map = computed(() => store.playCountMap())
</script>

<template>
  <section>
    <LiveTable :streams="store.streams" :play-count-map="map" @preview="preview = $event" @detail="detailPath = $event" />
    <LivePreviewModal :stream="preview" @close="preview = null" />
    <StreamDetailModal v-if="detailPath" :path="detailPath" @close="detailPath = ''" />
  </section>
</template>
