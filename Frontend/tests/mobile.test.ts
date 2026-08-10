import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import Activities from '../app/pages/activities.vue'
import Projects from '../app/pages/projects/index.vue'
import Dashboard from '../app/pages/dashboard.vue'
import Login from '../app/pages/login.vue'
import Kpis from '../app/pages/kpis.vue'

describe('Mobile Pages', () => {
  it('Activities page mounts properly', () => {
    const wrapper = mount(Activities)
    expect(wrapper.exists()).toBe(true)
  })

  it('Projects page mounts properly', () => {
    const wrapper = mount(Projects)
    expect(wrapper.exists()).toBe(true)
  })

  it('Dashboard page mounts properly', () => {
    const wrapper = mount(Dashboard)
    expect(wrapper.exists()).toBe(true)
  })

  it('Login page mounts properly', () => {
    const wrapper = mount(Login)
    expect(wrapper.exists()).toBe(true)
  })

  it('Kpis page mounts properly', () => {
    const wrapper = mount(Kpis)
    expect(wrapper.exists()).toBe(true)
  })
})
