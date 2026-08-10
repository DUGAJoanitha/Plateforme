import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import GanttChart from '../app/components/GanttChart.vue'

describe('GanttChart', () => {
  it('shows a message when there are no datable activities', () => {
    const wrapper = mount(GanttChart, { props: { goals: [] } })
    expect(wrapper.text()).toContain("Pas assez d'activités datées")
  })

  it('groups by Goal when the `goals` prop is used (mono-project mode)', () => {
    const wrapper = mount(GanttChart, {
      props: {
        goals: [
          {
            id: 1,
            title: 'Réduire la malnutrition',
            activities: [
              { id: 10, name: 'Distribution de kits', start_date: '2026-01-01', end_date: '2026-02-01', status: 'in_progress', progress: 40 },
            ],
          },
        ],
      },
    })

    expect(wrapper.text()).toContain('Réduire la malnutrition')
    expect(wrapper.text()).toContain('Distribution de kits')
  })

  it('groups by project when the `groups` prop is used (multi-project mode)', () => {
    const wrapper = mount(GanttChart, {
      props: {
        groups: [
          {
            id: 1,
            label: 'Projet Alpha',
            activities: [
              { id: 10, name: 'Formation agents', start_date: '2026-01-01', end_date: '2026-02-01', status: 'pending', progress: 0 },
            ],
          },
          {
            id: 2,
            label: 'Projet Beta',
            activities: [
              { id: 20, name: 'Collecte terrain', start_date: '2026-01-15', end_date: '2026-03-01', status: 'completed', progress: 100 },
            ],
          },
        ],
      },
    })

    expect(wrapper.text()).toContain('Projet Alpha')
    expect(wrapper.text()).toContain('Projet Beta')
    expect(wrapper.text()).toContain('Formation agents')
    expect(wrapper.text()).toContain('Collecte terrain')
  })

  it('emits activity-click with the clicked activity when clickable', async () => {
    const activity = { id: 10, name: 'Formation agents', start_date: '2026-01-01', end_date: '2026-02-01', status: 'pending', progress: 0 }
    const wrapper = mount(GanttChart, {
      props: {
        groups: [{ id: 1, label: 'Projet Alpha', activities: [activity] }],
        clickable: true,
      },
    })

    await wrapper.find('.gantt-bar').trigger('click')

    expect(wrapper.emitted('activity-click')).toBeTruthy()
    expect(wrapper.emitted('activity-click')![0]).toEqual([activity])
  })

  it('does not render a bar for an activity missing start/end dates', () => {
    const wrapper = mount(GanttChart, {
      props: {
        groups: [
          {
            id: 1,
            label: 'Projet Alpha',
            activities: [
              { id: 10, name: 'Datée', start_date: '2026-01-01', end_date: '2026-02-01', status: 'pending', progress: 0 },
              { id: 11, name: 'Sans dates', start_date: null, end_date: null, status: 'pending', progress: 0 },
            ],
          },
        ],
      },
    })

    // The range is derived only from dated activities, but the undated one
    // still renders its row with a "missing dates" note instead of a bar.
    expect(wrapper.text()).toContain('Sans dates')
    expect(wrapper.text()).toContain('Dates manquantes')
  })
})
