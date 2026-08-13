<template>
  <div>
    <div ref="mapEl" class="w-full rounded-xl" style="min-height:360px;height:60vh"></div>
    <p v-if="!plotted.length" class="text-xs mt-2" style="color:#8a9099">
      Aucun projet avec bornes GPS définies. Ajoutez les bornes GPS de plausibilité depuis l'édition d'un projet pour le voir apparaître sur la carte.
    </p>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'

/**
 * Plan §3.5 — carte SIG des projets (Leaflet, déjà en dépendance via
 * FieldMap.vue — aucune nouvelle lib). Chaque projet est positionné au
 * centroïde de ses bornes GPS (reference_lat/lng_min/max, champs de
 * plausibilité existants). Popup : nom, risque (mêmes seuils que HealthBadge),
 * budget, % d'avancement. N'affecte pas FieldMap.vue (collecte terrain).
 */
const props = defineProps({
  projects: { type: Array, default: () => [] },
})

const mapEl = ref(null)
let map = null
let markersLayer = null
let L = null

const DEFAULT_CENTER = [6.1319, 1.2228]

const plotted = computed(() =>
  props.projects
    .filter((p) => centroidOf(p))
    .map((p) => ({ project: p, centroid: centroidOf(p) }))
)

const centroidOf = (p) => {
  const { reference_lat_min, reference_lat_max, reference_lng_min, reference_lng_max } = p
  if ([reference_lat_min, reference_lat_max, reference_lng_min, reference_lng_max].some((v) => v == null)) return null
  return [(reference_lat_min + reference_lat_max) / 2, (reference_lng_min + reference_lng_max) / 2]
}

const health = (riskScore) => {
  const s = Math.max(0, Math.min(100, Number(riskScore) || 0))
  if (s < 33) return { label: 'Bon état', color: '#2e7d32', bg: 'rgba(46,125,50,0.12)' }
  if (s <= 66) return { label: 'Surveillance', color: '#745300', bg: 'rgba(116,83,0,0.12)' }
  return { label: 'À risque', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' }
}

const formatBudget = (value) => value ? `${(value / 1000000).toFixed(1)}M FCFA` : '—'

const renderMarkers = () => {
  if (!map || !L) return
  markersLayer.clearLayers()

  plotted.value.forEach(({ project, centroid }) => {
    const h = health(project.risk_score)
    const popup = `
      <div style="font-family:system-ui,sans-serif;min-width:180px">
        <div style="font-weight:700;font-size:13px;color:#16215a">${project.name}</div>
        ${project.funder_name ? `<div style="font-size:11px;color:#8a9099;margin-top:2px">${project.funder_name}</div>` : ''}
        <div style="margin-top:6px">
          <span style="font-size:10px;font-weight:600;padding:1px 8px;border-radius:999px;background:${h.bg};color:${h.color}">● ${h.label}</span>
        </div>
        <div style="font-size:11px;margin-top:6px;color:#16215a"><strong>Budget :</strong> ${formatBudget(project.budget_total)}</div>
        <div style="font-size:11px;margin-top:2px;color:#16215a"><strong>Avancement :</strong> ${Math.round(project.progress_percent || 0)}%</div>
        <a href="/projects/${project.id}" style="font-size:11px;font-weight:600;color:#16215a;margin-top:8px;display:inline-block">Voir le projet →</a>
      </div>
    `
    L.marker(centroid).bindPopup(popup).addTo(markersLayer)
  })

  if (plotted.value.length) {
    const bounds = L.latLngBounds(plotted.value.map(({ centroid }) => centroid))
    map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 })
  }
}

onMounted(async () => {
  L = (await import('leaflet')).default
  await import('leaflet/dist/leaflet.css')

  // Fix Vite asset resolution for the default marker icons (same as FieldMap).
  delete L.Icon.Default.prototype._getIconUrl
  L.Icon.Default.mergeOptions({
    iconRetinaUrl: (await import('leaflet/dist/images/marker-icon-2x.png')).default,
    iconUrl: (await import('leaflet/dist/images/marker-icon.png')).default,
    shadowUrl: (await import('leaflet/dist/images/marker-shadow.png')).default,
  })

  map = L.map(mapEl.value).setView(DEFAULT_CENTER, 8)
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
    maxZoom: 19,
  }).addTo(map)
  markersLayer = L.layerGroup().addTo(map)

  renderMarkers()
})

watch(() => props.projects, renderMarkers, { deep: true })

onBeforeUnmount(() => {
  if (map) {
    map.remove()
    map = null
  }
})
</script>
