import { router, usePage } from '@inertiajs/react'
import { useMemo } from 'react'

let pageComponentPrefetcher = null
const workspaceRoutes = {
  '/dashboard': 'DashboardPage',
  '/inbox': 'ChatsPage',
  '/notifications': 'NotificationsPage',
  '/broadcasts': 'BroadcastsPage',
  '/automations': 'AutomationsPage',
  '/message-queue': 'MessageQueuePage',
  '/broadcasts/new': 'BroadcastWizardPage',
  '/agents': 'AgentsPage',
  '/contacts': 'ContactsPage',
  '/templates': 'TemplatesPage',
  '/workspace': 'WorkspacePage',
  '/reports': 'ReportsPage',
  '/team': 'TeamPage',
  '/settings': 'SettingsPage',
  '/settings/api-integration': 'ApiIntegrationPage',
}

export function configurePageComponentPrefetcher(prefetcher) {
  pageComponentPrefetcher = prefetcher
}

export function prefetchPageComponent(name) {
  return pageComponentPrefetcher?.(name) || Promise.resolve()
}

export function resolveWorkspaceRoute(href) {
  const url = new URL(href, window.location.origin)
  if (url.origin !== window.location.origin) return null

  const path = url.pathname.replace(/\/+$/, '') || '/'
  const component = workspaceRoutes[path]
  if (component) return { component, props: {} }

  const broadcast = path.match(/^\/broadcasts\/([^/]+)$/)
  if (broadcast) return { component: 'BroadcastDetailPage', props: { id: decodeURIComponent(broadcast[1]) } }

  return null
}

export function navigateWorkspaceRoute(href, options = {}) {
  const route = resolveWorkspaceRoute(href)
  if (!route) return false

  const url = new URL(href, window.location.origin)
  // Inertia's encrypted history requires Web Crypto, which is unavailable on HTTP LAN addresses.
  if (!window.crypto?.subtle) {
    if (options.replace) window.location.replace(url.href)
    else window.location.assign(url.href)
    return true
  }

  const visit = {
    url: `${url.pathname}${url.search}${url.hash}`,
    component: route.component,
    props: (currentProps) => {
      const sharedProps = { ...currentProps }
      delete sharedProps.id
      delete sharedProps.templateId
      delete sharedProps.templateEditor
      return { ...sharedProps, errors: {}, ...route.props }
    },
    preserveScroll: options.preserveScroll,
    preserveState: options.preserveState,
    viewTransition: options.viewTransition,
  }

  if (options.replace) router.replace(visit)
  else router.push(visit)
  return true
}

export function installWorkspaceNavigation() {
  return router.on('before', (event) => {
    const visit = event.detail.visit
    if (visit.method !== 'get' || !resolveWorkspaceRoute(visit.url)) return

    event.preventDefault()
    navigateWorkspaceRoute(visit.url, {
      replace: visit.replace,
      preserveScroll: visit.preserveScroll,
      preserveState: visit.preserveState,
      viewTransition: visit.viewTransition,
    })
  })
}

export function usePageLocation() {
  const { url } = usePage()
  return useMemo(() => new URL(url, window.location.origin), [url])
}

// Keep local filters and the selected thread in the URL without reloading the page.
export function useSearchParams() {
  const location = usePageLocation()

  function setSearchParams(value, { replace = false } = {}) {
    const next = new URL(location)
    next.search = new URLSearchParams(typeof value === 'function' ? value(next.searchParams) : value)
    if (next.href === location.href) return

    const visit = { url: next.pathname + next.search + next.hash, preserveState: true, preserveScroll: true }
    if (replace) router.replace(visit)
    else router.push(visit)
  }

  return [location.searchParams, setSearchParams]
}
