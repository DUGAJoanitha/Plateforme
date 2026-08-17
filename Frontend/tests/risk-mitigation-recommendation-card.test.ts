import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import Risks from '../app/pages/risks.vue'

/**
 * Module 3 — la carte de recommandation injectée à l'écran du coordinateur
 * dès qu'un risque passe orange/rouge : « Lors du projet Y, ce risque a été
 * résolu par [Action]. Souhaitez-vous appliquer cette mesure ? »
 *
 * Même approche que finance-budget-report-button.test.ts : $fetch est stubbé
 * globalement pour que loadProjects() puisse réellement résoudre, sans quoi
 * aucun projet n'est sélectionné et la page ne charge rien.
 */
describe('Risks page — carte de recommandation de mitigation', () => {
  const fakeProject = { id: 1, name: 'Projet Test', project_type: 'health' }

  const card = {
    id: 42,
    risk_id: 7,
    risk_level: 'CRITICAL',
    confidence: 0.75,
    description:
      'Risque Logistique détecté sur « Retard matériel ». Lors du projet « Santé Nord », un risque similaire (« Retard kits ») a été résolu par : commande anticipée. Souhaitez-vous appliquer cette mesure ?',
    source_risk_title: 'Retard kits',
    source_project_name: 'Santé Nord',
  }

  /**
   * Le stub est volontairement à état : une fois la carte appliquée ou
   * écartée côté serveur, elle est marquée lue et ne revient plus. Sans ça,
   * le rechargement du registre déclenché par « Appliquer » la ferait
   * réapparaître, ce que le vrai backend ne fait jamais.
   */
  const stubFetch = (cards: unknown[]) => {
    let pending = cards
    const spy = vi.fn(async (url: string) => {
      if (url.includes('/apply-recommendation') || url.includes('/dismiss-recommendation')) {
        pending = []
        return { message: 'ok' }
      }
      if (url.includes('/risks/mitigation-recommendations')) return { data: pending }
      if (url.includes('/risks/suggestions')) return { data: [] }
      if (url.includes('/risks/score-history')) return { data: [] }
      if (url.endsWith('/v1/projects')) return { data: [fakeProject] }
      return { data: [] }
    })
    vi.stubGlobal('$fetch', spy)
    return spy
  }

  const mountAsCoordinator = async () => {
    const { currentUser } = useAuth()
    currentUser.value = { id: 1, name: 'Test User', role: 'coordinator' }

    const wrapper = mount(Risks)
    await flushPromises()
    return wrapper
  }

  beforeEach(() => {
    stubFetch([card])
  })

  it('affiche la recommandation et sa provenance historique', async () => {
    const wrapper = await mountAsCoordinator()

    expect(wrapper.text()).toContain('Souhaitez-vous appliquer cette mesure ?')
    expect(wrapper.text()).toContain('Santé Nord')
    expect(wrapper.text()).toContain('75 %')
  })

  it("n'affiche aucune carte quand l'historique n'a rien à proposer", async () => {
    stubFetch([])
    const wrapper = await mountAsCoordinator()

    expect(wrapper.text()).not.toContain('Souhaitez-vous appliquer cette mesure ?')
  })

  it('applique la mesure sur le risque visé par la carte', async () => {
    const spy = stubFetch([card])
    const wrapper = await mountAsCoordinator()

    await wrapper.findAll('button').find((b) => b.text() === 'Appliquer')!.trigger('click')
    await flushPromises()

    expect(spy).toHaveBeenCalledWith(
      expect.stringContaining('/v1/risks/7/apply-recommendation'),
      expect.objectContaining({ method: 'POST' })
    )
    expect(wrapper.text()).not.toContain('Souhaitez-vous appliquer cette mesure ?')
  })

  it('écarte la carte sans rien modifier sur le risque', async () => {
    const spy = stubFetch([card])
    const wrapper = await mountAsCoordinator()

    await wrapper.findAll('button').find((b) => b.text() === 'Ignorer')!.trigger('click')
    await flushPromises()

    expect(spy).toHaveBeenCalledWith(
      expect.stringContaining('/v1/risks/7/dismiss-recommendation'),
      expect.objectContaining({ method: 'POST' })
    )
    expect(wrapper.text()).not.toContain('Souhaitez-vous appliquer cette mesure ?')
  })
})
