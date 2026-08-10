<template>
  <div ref="mapEl" class="w-full h-72 rounded-xl" style="min-height:288px"></div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, watch } from 'vue'

const props = defineProps({
  points: { type: Array, default: () => [] },
})

const mapEl = ref(null)
let map = null
let markersLayer = null
let L = null

// Default center: Lomé, Togo (seed data context) — used when there are no points yet.
const DEFAULT_CENTER = [6.1319, 1.2228]

// Le terrain d'intervention est le Togo — la carte ne doit pas pouvoir être
// déplacée/dézoomée au-delà du pays. Boîte englobante avec une marge autour
// des frontières réelles (~6.0–11.2°N, ~0.2°W–1.8°E) plutôt que le contour
// exact, pour ne pas couper les zones frontalières.
const TOGO_BOUNDS = [[5.5, -0.6], [11.5, 2.1]]

const renderMarkers = () => {
  if (!map || !L) return
  markersLayer.clearLayers()

  const points = props.points.filter(p => p.lat && p.lng)
  points.forEach(p => {
    L.marker([p.lat, p.lng])
      .bindPopup(`<strong>${p.agent || 'Agent'}</strong><br>${p.activity || ''}<br><small>${p.created_at ? new Date(p.created_at).toLocaleString('fr-FR') : ''}</small>`)
      .addTo(markersLayer)
  })

  if (points.length) {
    const bounds = L.latLngBounds(points.map(p => [p.lat, p.lng]))
    map.fitBounds(bounds, { padding: [30, 30], maxZoom: 14 })
  }
}

onMounted(async () => {
  L = (await import('leaflet')).default
  await import('leaflet/dist/leaflet.css')

  // Fix Vite asset resolution for the default marker icons.
  delete L.Icon.Default.prototype._getIconUrl
  L.Icon.Default.mergeOptions({
    iconRetinaUrl: (await import('leaflet/dist/images/marker-icon-2x.png')).default,
    iconUrl: (await import('leaflet/dist/images/marker-icon.png')).default,
    shadowUrl: (await import('leaflet/dist/images/marker-shadow.png')).default,
  })

  map = L.map(mapEl.value, {
    maxBounds: TOGO_BOUNDS,
    maxBoundsViscosity: 1.0,
    minZoom: 7,
  }).setView(DEFAULT_CENTER, 8)
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
    maxZoom: 19,
  }).addTo(map)
  markersLayer = L.layerGroup().addTo(map)

  renderMarkers()
})

watch(() => props.points, renderMarkers, { deep: true })

onBeforeUnmount(() => {
  if (map) {
    map.remove()
    map = null
  }
})
</script>
