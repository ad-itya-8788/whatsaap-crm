import { createInertiaApp } from '@inertiajs/react'
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { ToastProvider } from './components/common/ToastProvider.jsx'
import { apiCacheScopeForUser, startPrivateSession } from './api/client.js'
import { AuthProvider, useAuth } from './context/AuthContext.jsx'
import * as authPages from './pages/AuthPages.jsx'
import { configurePageComponentPrefetcher, installWorkspaceNavigation, prefetchPageComponent } from './lib/navigation.js'
import './styles/index.css'

const workspacePages = import.meta.glob('./pages/*Page.jsx')
configurePageComponentPrefetcher((name) => {
  const loadPage = workspacePages[`./pages/${name}.jsx`]
  if (!loadPage) throw new Error(`Unknown workspace page component: ${name}`)
  return loadPage()
})
installWorkspaceNavigation()
let workspaceLayout

async function loadWorkspaceLayout() {
  if (!workspaceLayout) {
    const [{ default: ProtectedRoute }, { default: AppLayout }] = await Promise.all([
      import('./components/common/ProtectedRoute.jsx'),
      import('./components/layout/AppLayout.jsx'),
    ])
    function Workspace({ children }) {
      const { user } = useAuth()
      const accessKey = JSON.stringify([user?.role_id, user?.module_access])
      return <ProtectedRoute>{({ denied }) => <AppLayout key={accessKey}>{denied || children}</AppLayout>}</ProtectedRoute>
    }
    workspaceLayout ??= (page) => <Workspace>{page}</Workspace>
  }
  return workspaceLayout
}

createInertiaApp({
  progress: { color: 'var(--primary)', showSpinner: false },
  async resolve(name) {
    if (Object.hasOwn(authPages, name)) return authPages[name]

    const [{ default: Page }, layout] = await Promise.all([
      resolvePageComponent(`./pages/${name}.jsx`, workspacePages),
      loadWorkspaceLayout(),
    ])
    Page.layout = layout
    return Page
  },
  setup({ el, App, props }) {
    if (props.initialPage.props.realtime) window.__WACRM_REALTIME__ = props.initialPage.props.realtime
    if (props.initialPage.props.auth?.user) {
      const user = props.initialPage.props.auth.user
      startPrivateSession(user.id, apiCacheScopeForUser(user))
    }
    createRoot(el).render(
      <StrictMode>
        <AuthProvider initialUser={props.initialPage.props.auth?.user}>
          <ToastProvider>
            <App {...props} />
          </ToastProvider>
        </AuthProvider>
      </StrictMode>,
    )
    const preloadFrequentPages = () => {
      Promise.all([
        'DashboardPage',
        'ChatsPage',
        'ContactsPage',
        'NotificationsPage',
        'BroadcastsPage',
        'AgentsPage',
        'TemplatesPage',
        'WorkspacePage',
        'TeamPage',
        'SettingsPage',
      ]
        .map((name) => prefetchPageComponent(name)))
        .catch((error) => console.error('Unable to preload workspace pages.', error))
    }
    if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(preloadFrequentPages, { timeout: 2000 })
    else window.setTimeout(preloadFrequentPages, 500)
  },
})
