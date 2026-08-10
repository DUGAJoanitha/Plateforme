<script setup>
// Le module Calendrier a été fusionné dans "Mon travail" (sous-onglet
// Calendrier, vues Équipe/Personnel) — cette page ne reste que pour ne pas
// casser un lien externe déjà pointé vers /calendar.
definePageMeta({ layout: 'default' })

await navigateTo('/my-work?tab=calendar', { replace: true })
</script>
