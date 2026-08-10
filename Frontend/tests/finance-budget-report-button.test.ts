import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import Finance from '../app/pages/finance.vue'

/**
 * Task 3: the "Télécharger le rapport budgétaire" button on finance.vue must
 * only render for roles ReportPolicy::CAN_GENERATE actually allows
 * (coordinator/se_manager/accountant/super_admin) — never field_agent/partner.
 *
 * $fetch is stubbed globally (rather than left to fail silently into
 * finance.vue's own catch blocks, the usual state of this test suite) so
 * loadProjects() can genuinely resolve and selectedProjectId becomes truthy —
 * the button's v-if is `canGenerateReport && selectedProjectId`, so without a
 * selected project it never renders regardless of role.
 */
describe('Finance page — budget report button visibility (Task 3)', () => {
  const fakeProject = { id: 1, name: 'Projet Test' }

  beforeEach(() => {
    vi.stubGlobal('$fetch', vi.fn(async (url: string) => {
      if (url.includes('/v1/projects')) return { data: [fakeProject] }
      if (url.includes('/finance/budgets')) return { data: [] }
      if (url.includes('/finance/summary')) return { summary: {}, by_category: [], alert_count: 0 }
      if (url.includes('/finance/monthly-series')) return { data: [] }
      if (url.includes('/finance/suggestions')) return { data: [] }
      if (url.includes('/finance/expenses')) return { data: [] }
      return { data: [] }
    }))
  })

  const mountWithRole = async (role: string | null) => {
    const { currentUser } = useAuth()
    currentUser.value = role ? { id: 1, name: 'Test User', role } : null

    const wrapper = mount(Finance)
    await flushPromises()
    return wrapper
  }

  it.each(['coordinator', 'se_manager', 'accountant', 'super_admin'])(
    'shows the button for %s once a project is selected',
    async (role) => {
      const wrapper = await mountWithRole(role)
      expect(wrapper.text()).toContain('Télécharger le rapport budgétaire')
    }
  )

  it.each(['field_agent', 'partner'])(
    'hides the button for %s even with a project selected',
    async (role) => {
      const wrapper = await mountWithRole(role)
      expect(wrapper.text()).not.toContain('Télécharger le rapport budgétaire')
    }
  )
})
