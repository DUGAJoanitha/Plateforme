<template>
  <div class="p-6 md:p-8">
    <p class="text-sm" style="color:#8a9099">Redirection...</p>
  </div>
</template>

<script setup>
// Cette page autonome a été retirée de la navigation : la gestion des
// activités est désormais intégrée à l'onglet "Objectifs & Activités" de
// la page projet (projects/[id].vue), qui couvre déjà la création, la
// modification, la suppression et le suivi de progression. La route reste
// active (pas de suppression immédiate, même principe que pour
// organisations-admin.vue) mais redirige vers le contexte le plus pertinent :
// le projet visé si déductible de l'URL (?project=), sinon la liste des projets.
definePageMeta({ layout: 'default' })

const route = useRoute()
const projectId = route.query.project

await navigateTo(projectId ? `/projects/${projectId}` : '/projects', { replace: true })
</script>
