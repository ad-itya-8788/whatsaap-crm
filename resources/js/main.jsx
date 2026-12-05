import { createInertiaApp } from '@inertiajs/react'
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { ToastProvider } from './components/common/ToastProvider.jsx'
import { apiCacheScopeForUser, startPrivateSession } from './api/client.js'
import { AuthProvider, useAuth } from './context/AuthContext.jsx'
import * as authPages from './pages/AuthPages.jsx'
import { configurePageComponentPrefetcher, installWorkspaceNavigation, prefetchPageComponent } from './lib/navigation.js'
import { hasModuleAccess } from './lib/moduleAccess.js'
import { initializeAppInstall } from './lib/appInstall.js'
import './styles/index.css'

const workspacePages = import.meta.glob('./pages/*Page.jsx')
const adminPages = import.meta.glob('./admin/pages/**/*.jsx')
configurePageComponentPrefetcher((name) => {
  const loadPage = workspacePages[`./pages/${name}.jsx`]
  if (!loadPage) throw new Error(`Unknown workspace page component: ${name}`)
  return loadPage()
})
installWorkspaceNavigation()
initializeAppInstall()
let workspaceLayout

async function loadWorkspaceLayout() {
  if (!workspaceLayout) {
    const [{ default: ProtectedRoute }, { default: AppLayout }] = await Promise.all([
      import('./components/common/ProtectedRoute.jsx'),
      import('./components/layout/AppLayout.jsx'),
    ])
    function Workspace({ children }) {
      const { user } = useAuth()
      const accessKey = apiCacheScopeForUser(user)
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

    if (name.startsWith('SuperAdmin/')) {
      const pagePath = name.slice('SuperAdmin/'.length)
      const [{ default: Page }, { default: SuperAdminLayout }] = await Promise.all([
        resolvePageComponent(`./admin/pages/${pagePath}.jsx`, adminPages),
        import('./admin/layouts/SuperAdminLayout.jsx'),
      ])
      Page.layout = (page) => <SuperAdminLayout>{page}</SuperAdminLayout>
      return Page
    }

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
    if (hasModuleAccess(props.initialPage.props.auth?.user, 'inbox')
      && !String(props.initialPage.component).startsWith('SuperAdmin/')
      && props.initialPage.component !== 'ChatsPage'
      && !navigator.connection?.saveData
      && typeof window.requestIdleCallback === 'function') {
      window.requestIdleCallback(() => void prefetchPageComponent('ChatsPage').catch(() => {}))
    }
  },
})
