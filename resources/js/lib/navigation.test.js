// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest'
import { router } from '@inertiajs/react'
import { installWorkspaceNavigation, navigateWorkspaceRoute, resolveWorkspaceRoute } from './navigation.js'

afterEach(() => {
  vi.restoreAllMocks()
})

it.each([
  ['/dashboard', 'DashboardPage'],
  ['/inbox?c=12', 'ChatsPage'],
  ['/contacts', 'ContactsPage'],
  ['/templates/create', 'TemplatesPage'],
  ['/settings?tab=profile', 'SettingsPage'],
  ['/broadcasts/new', 'BroadcastWizardPage'],
  ['/broadcasts/17', 'BroadcastDetailPage'],
  ['/templates/42/edit', 'TemplatesPage'],
])('resolves %s to its React page', (url, component) => {
  expect(resolveWorkspaceRoute(url)?.component).toBe(component)
})

it('switches internal routes with Inertia client-side history instead of a visit', () => {
  const push = vi.spyOn(router, 'push').mockImplementation(() => {})

  expect(navigateWorkspaceRoute('/broadcasts/17?status=sent')).toBe(true)
  expect(push).toHaveBeenCalledTimes(1)

  const visit = push.mock.calls[0][0]
  expect(visit).toMatchObject({
    url: '/broadcasts/17?status=sent',
    component: 'BroadcastDetailPage',
  })
  expect(visit.props({ auth: { user: { id: 1 } }, id: 'old', templateId: 'old', errors: { name: 'invalid' } }))
    .toEqual({ auth: { user: { id: 1 } }, errors: {}, id: '17' })
})

it('intercepts workspace GET visits and lets other methods continue normally', () => {
  const push = vi.spyOn(router, 'push').mockImplementation(() => {})
  const uninstall = installWorkspaceNavigation()

  try {
    const localVisit = new CustomEvent('inertia:before', {
      cancelable: true,
      detail: {
        visit: {
          method: 'get',
          url: new URL('/contacts', window.location.origin),
          replace: false,
        },
      },
    })
    expect(document.dispatchEvent(localVisit)).toBe(false)
    expect(push).toHaveBeenCalledTimes(1)

    const mutation = new CustomEvent('inertia:before', {
      cancelable: true,
      detail: {
        visit: {
          method: 'post',
          url: new URL('/api/app/contacts', window.location.origin),
        },
      },
    })
    expect(document.dispatchEvent(mutation)).toBe(true)
    expect(push).toHaveBeenCalledTimes(1)
  } finally {
    uninstall()
  }
})
