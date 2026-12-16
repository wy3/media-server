<script setup lang="ts">
import { computed, ref } from 'vue'
import LiveTable from '@/components/LiveTable.vue'
import LiveCoverZoomModal from '@/components/LiveCoverZoomModal.vue'
import LivePreviewModal from '@/components/LivePreviewModal.vue'
import StreamDetailModal from '@/components/StreamDetailModal.vue'
import { useAdminStore } from '@/stores/admin'
import type { StreamInfo } from '@/types'

const store = useAdminStore()
const preview = ref<StreamInfo | null>(null)
const detailPath = ref('')
const zoomPath = ref('')
const map = computed(() => store.playCountMap())
</script>

<template>
  <section>
    <LiveTable :streams="store.streams" :play-count-map="map" @preview="preview = $event" @detail="detailPath = $event" @zoom-cover="zoomPath = $event" />
    <LivePreviewModal :stream="preview" @close="preview = null" />
    <LiveCoverZoomModal v-if="zoomPath" :path="zoomPath" @close="zoomPath = ''" />
    <StreamDetailModal v-if="detailPath" :path="detailPath" @close="detailPath = ''" />
  </section>
</template>
