import { hasModuleAccess, hasPermission, moduleForPath } from '../../lib/moduleAccess.js'
import { useCallback, useEffect, useState } from 'react'
import { Link, router } from '@inertiajs/react'
import { usePageLocation } from '../../lib/navigation.js'
import api, { getCachedApiResponse } from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import BrandLogo from '../common/BrandLogo.jsx'
import DeveloperAttribution from '../common/DeveloperAttribution.jsx'
import BrowserNotificationsListener from '../common/BrowserNotificationsListener.jsx'
import BrowserNotificationToggle from '../common/BrowserNotificationToggle.jsx'
import NotificationPopupListener from '../common/NotificationPopupListener.jsx'
import DynamicIslandMessageListener from '../common/DynamicIslandMessageListener.jsx'
import { PresenceHeartbeat } from '../common/MemberPresence.jsx'
import Icon from '../common/Icon.jsx'
import { NotificationUnreadContext } from '../../context/NotificationUnreadContext.js'
import { useToast } from '../common/ToastProvider.jsx'
import { changeAppearance, useColorMode } from '../../lib/appearance.js'
import { usePoll } from '../../lib/usePoll.js'
import { useWhatsappConfig } from '../../lib/whatsappConfig.js'
import { errorMessage } from '../../lib/utils.js'
import { useBranding } from '../../lib/branding.js'
import { prefetchPageComponent, resolveWorkspaceRoute } from '../../lib/navigation.js'

const mainNav = [
  { to: '/dashboard', label: 'Dashboard', icon: 'dashboard' },
  { to: '/inbox', label: 'Inbox', icon: 'inbox', unread: true },
  { to: '/notifications', label: 'Notifications', icon: 'bell', notificationUnread: true },
  { to: '/contacts', label: 'Contacts', icon: 'contacts' },
  { to: '/broadcasts', label: 'Broadcasts', icon: 'radio' },
  { to: '/agents', label: 'AI Agents', icon: 'bot' },
]

const manageNav = [
  { to: '/templates', label: 'Message Templates', icon: 'template' },
  { to: '/workspace', label: 'Tags & quick replies', icon: 'workspace' },
  { to: '/team', label: 'Team', icon: 'team' },
  { to: '/reports', label: 'Reports', icon: 'reports' },
  { to: '/settings', label: 'Settings', icon: 'settings' },
]

const SIDEBAR_STORAGE_KEY = 'wacrm.sidebar.collapsed'

function initialSidebarCollapsed() {
  if (typeof window === 'undefined') return true
  try {
    const stored = window.localStorage.getItem(SIDEBAR_STORAGE_KEY)
    if (stored === '0') return false
  } catch {}
  return true
}

function AccountAvatar({ user }) {
  const initial = String(user?.name || user?.email || 'U').trim().charAt(0).toUpperCase()
  return (
    <span className="avatar" aria-hidden="true">
      {initial}
      {user?.avatar_url && <img key={user.avatar_url} src={user.avatar_url} alt="" onError={(event) => { event.currentTarget.hidden = true }} />}
    </span>
  )
}

function businessNameFromAccountInfo(accountInfo) {
  const candidates = [
    accountInfo?.business_name,
    accountInfo?.business?.name,
    accountInfo?.waba?.name,
    accountInfo?.phone?.verified_name,
  ]

  return candidates.find((name) => typeof name === 'string' && name.trim())?.trim() || null
}

function AccountMenu({ user, onClose, onLogout, loggingOut = false, showIdentity = true }) {
  return (
    <div className="account-menu">
      {showIdentity && (
        <>
          <div className="account-menu-head">
            <span className="account-menu-name">{user?.name || 'Agent'}</span>
            <span className="account-menu-email">{user?.email || ''}</span>
          </div>
          <div className="account-menu-divider" />
        </>
      )}
      {hasModuleAccess(user, 'settings') && <Link className="account-menu-item" href="/settings?tab=profile" onClick={onClose}><Icon name="user" size={16} /> Profile</Link>}
      {hasModuleAccess(user, 'settings') && <Link className="account-menu-item" href="/settings?tab=whatsapp" onClick={onClose}><Icon name="settings" size={16} /> Settings</Link>}
      <div className="account-menu-divider" />
      <button type="button" className="account-menu-action" onClick={onLogout} disabled={loggingOut} aria-busy={loggingOut}>
        <Icon name={loggingOut ? 'refresh' : 'logout'} size={16} className={loggingOut ? 'is-spinning' : ''} />
        {loggingOut ? 'Signing out…' : 'Sign out'}
      </button>
    </div>
  )
}

export default function AppLayout({ children }) {
  const { user, logout } = useAuth()
  const brand = useBranding()
  const allowed = (module) => hasModuleAccess(user, module)
  const visible = (item) => allowed(moduleForPath(user, item.to))
  const toast = useToast()
  const location = usePageLocation()
  const [drawerOpen, setDrawerOpen] = useState(false)
  const [sidebarCollapsed, setSidebarCollapsed] = useState(initialSidebarCollapsed)
  const [pendingNavigation, setPendingNavigation] = useState(null)
  const [headerMenuOpen, setHeaderMenuOpen] = useState(false)
  const [footerMenuOpen, setFooterMenuOpen] = useState(false)
  const [loggingOut, setLoggingOut] = useState(false)
  const [unread, setUnread] = useState(0)
  const [notificationUnread, setNotificationUnread] = useState(null)
  const mode = useColorMode()
  const canReadBusinessInfo = hasModuleAccess(user, 'dashboard')
  const [businessInfo, setBusinessInfo] = useState(() => ({
    userId: user?.id,
    name: businessNameFromAccountInfo(getCachedApiResponse('/api/app/whatsapp/account-information')?.data),
  }))

  const loadUnread = useCallback(async (signal) => {
    const { data } = await api.get('/api/app/inbox/unread-count', { signal, timeout: 10000 })
    setUnread(Number(data?.count || 0))
  }, [])

  const loadNotificationUnread = useCallback(async (signal) => {
    const { data } = await api.get('/api/app/notifications/unread-count', { signal, timeout: 10000 })
    setNotificationUnread(Number(data?.count || 0))
  }, [])

  const loadBusinessInfo = useCallback(async (signal) => {
    if (!canReadBusinessInfo) {
      setBusinessInfo({ userId: user?.id, name: null })
      return
    }

    const { data } = await api.get('/api/app/whatsapp/account-information', { signal, timeout: 30000 })
    if (!signal?.aborted) {
      setBusinessInfo({ userId: user?.id, name: businessNameFromAccountInfo(data) })
    }
  }, [canReadBusinessInfo, user?.id])

  usePoll(loadUnread, 60_000, { enabled: allowed('inbox'), event: 'wacrm:inbox-changed' })
  usePoll(loadNotificationUnread, 60_000, { enabled: allowed('notifications'), event: 'wacrm:notifications-changed' })
  usePoll(loadBusinessInfo, 240_000, { enabled: canReadBusinessInfo, event: 'wacrm:whatsapp-changed' })
  const { data: whatsapp } = useWhatsappConfig({ enabled: allowed('dashboard') || allowed('settings'), scope: user?.id })

  useEffect(() => {
    try {
      window.localStorage.setItem(SIDEBAR_STORAGE_KEY, sidebarCollapsed ? '1' : '0')
    } catch {}
  }, [sidebarCollapsed])

  useEffect(() => {
    setDrawerOpen(false)
    setPendingNavigation(null)
    setHeaderMenuOpen(false)
    setFooterMenuOpen(false)
  }, [location.pathname, location.search])

  useEffect(() => {
    if (!drawerOpen) return undefined
    const previous = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    const onKey = (event) => {
      if (event.key === 'Escape') setDrawerOpen(false)
    }
    window.addEventListener('keydown', onKey)
    return () => {
      document.body.style.overflow = previous
      window.removeEventListener('keydown', onKey)
    }
  }, [drawerOpen])

  useEffect(() => {
    if (!headerMenuOpen && !footerMenuOpen) return undefined
    const close = (event) => {
      if (!event.target.closest('.account-menu-wrap') && !event.target.closest('.sidebar-footer')) {
        setHeaderMenuOpen(false)
        setFooterMenuOpen(false)
      }
    }
    const onKey = (event) => {
      if (event.key !== 'Escape') return
      setHeaderMenuOpen(false)
      setFooterMenuOpen(false)
    }
    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', close)
      document.removeEventListener('keydown', onKey)
    }
  }, [headerMenuOpen, footerMenuOpen])

  const onLogout = async () => {
    if (loggingOut) return
    setLoggingOut(true)
    try {
      await logout()
      router.visit('/login', { replace: true })
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to sign out.'))
      setLoggingOut(false)
    }
  }

  const toggleNavigation = () => {
    if (window.matchMedia('(max-width: 767px)').matches) {
      setDrawerOpen((open) => !open)
      return
    }
    setSidebarCollapsed((collapsed) => !collapsed)
  }

  const renderLink = (item) => {
    const teamRoles = location.pathname === '/team' && location.searchParams.get('tab') === 'roles'
    const isActive = pendingNavigation
      ? pendingNavigation === item.to
      : item.to === '/team?tab=roles' ? teamRoles
        : item.to === '/team' ? location.pathname === '/team' && !teamRoles
          : location.pathname === item.to || location.pathname.startsWith(item.to + '/')
    const prefetchComponent = () => {
      const page = resolveWorkspaceRoute(item.to)?.component
      if (!page) return
      prefetchPageComponent(page).catch((requestError) => {
        toast.error(errorMessage(requestError, 'Unable to preload this page.'))
      })
    }

    return (
      <li key={item.to} onMouseEnter={prefetchComponent}>
        <Link
          href={item.to}
          onClick={(event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
            const target = new URL(item.to, window.location.origin)
            if (target.pathname === location.pathname && target.search === location.search) return
            setPendingNavigation(item.to)
          }}
          onFocus={prefetchComponent}
          aria-current={isActive ? 'page' : undefined}
          className={`sidebar-link${isActive ? ' is-active' : ''}`}
          title={item.label} aria-label={item.label}
        >
          <Icon name={item.icon} size={16} className={`sidebar-link-icon is-${item.icon}`} />
          <span className="sidebar-link-label">{item.label}</span>
          {item.unread && unread > 0 && !isActive ? (
            <span className="nav-count" aria-label={`${unread} unread conversations`}>
              {unread > 99 ? '99+' : unread}
            </span>
          ) : null}
          {item.notificationUnread && notificationUnread > 0 && !isActive ? (
            <span className="nav-count" aria-label={`${notificationUnread} unread notifications`}>
              {notificationUnread > 9 ? '9+' : notificationUnread}
            </span>
          ) : null}
        </Link>
      </li>
    )
  }

  const waStatus = String(whatsapp?.status || '').toLowerCase()
  const connected = ['connected', 'active', 'verified', 'ok'].includes(waStatus) && !whatsapp?.last_registration_error
  const displayPhone = whatsapp?.display_phone_number
  const businessName = businessInfo.userId === user?.id
    ? businessInfo.name || user?.business_name
    : user?.business_name
  const headerBrandName = typeof businessName === 'string' && businessName.trim()
    ? businessName.trim()
    : 'WhatsApp CRM'
  const accountLabel = displayPhone || (connected ? 'WhatsApp connected' : 'WhatsApp not connected')
  const accountTitle = displayPhone
    ? `${displayPhone}${connected ? ' · Connected' : ' · Not connected'}`
    : accountLabel

  return (
    <div className={`app-shell${sidebarCollapsed ? ' is-sidebar-collapsed' : ''}`}>
      <button
        type="button"
        className={`sidebar-backdrop${drawerOpen ? ' is-open' : ''}`}
        aria-label="Close navigation"
        tabIndex={drawerOpen ? 0 : -1}
        onClick={() => setDrawerOpen(false)}
      />

      <aside id="app-sidebar" className={`app-sidebar${drawerOpen ? ' is-open' : ''}`} aria-label="Main navigation">
        <div className="sidebar-brand">
          <Link href="/" aria-label={`${brand.name} home`}>
            <img className="sidebar-logo-mark" src={brand.icon} alt="" />
            <BrandLogo className="sidebar-logo-full" />
          </Link>
          <button type="button" className="sidebar-close" onClick={() => setDrawerOpen(false)} aria-label="Close navigation" title="Close navigation">
            <Icon name="close" size={20} />
          </button>
        </div>

        <nav className="sidebar-nav">
          <div className="sidebar-group">
            <p className="sidebar-label">Workspace</p>
            <ul className="sidebar-section">{mainNav.filter(visible).map(renderLink)}</ul>
          </div>
          <div className="sidebar-group">
            <p className="sidebar-label">Manage</p>
            <ul className="sidebar-section">{manageNav.filter(visible).map(renderLink)}
              {user?.role === 'owner' && renderLink({ to: '/team?tab=roles', label: 'Roles & permissions', icon: 'shield' })}</ul>
          </div>
        </nav>

        <div className="sidebar-footer">
          <div className={`sidebar-user-wrap${footerMenuOpen ? ' is-menu-open' : ''}`}>
            <button
              type="button"
              className="sidebar-user"
              aria-expanded={footerMenuOpen}
              aria-label={user?.name || 'Account'}
              aria-describedby="sidebar-profile-popover"
              onClick={() => { setFooterMenuOpen((open) => !open); setHeaderMenuOpen(false) }}
            >
              <AccountAvatar user={user} />
              <span className="sidebar-user-text">
                <span className="sidebar-user-name">{user?.name || 'Agent'}</span>
                <span className="sidebar-user-email">{user?.email || ''}</span>
              </span>
              <Icon name="more" size={16} />
            </button>
            <span className="sidebar-user-popover" id="sidebar-profile-popover" role="tooltip">
              <strong>{user?.name || 'Agent'}</strong>
              <span>{user?.email || 'No email address'}</span>
            </span>
          </div>
          {footerMenuOpen ? (
            <AccountMenu user={user} onClose={() => setFooterMenuOpen(false)} onLogout={onLogout} loggingOut={loggingOut} showIdentity={false} />
          ) : null}
          <div className="sidebar-attribution"><DeveloperAttribution compact /></div>
        </div>
      </aside>

      <div className="app-main">
        <header className="app-topbar">
          <div className="topbar-start">
            <button
              type="button"
              className="topbar-menu-btn topbar-control"
              onClick={toggleNavigation}
              aria-label="Toggle navigation"
              aria-controls="app-sidebar"
              title="Toggle navigation"
            >
              <Icon name="menu" size={18} />
            </button>
            <Link className="topbar-brand" href="/" aria-label={`${headerBrandName} home`} title={headerBrandName}>
              <img className="topbar-brand-mark" src={brand.icon} alt="" />
              <span className="topbar-brand-name">{headerBrandName}</span>
            </Link>
          </div>
          <div className="topbar-actions">
            {allowed('settings') && <Link className={`topbar-whatsapp${connected ? ' is-connected' : ''}`} href="/settings?tab=whatsapp" title={accountTitle} aria-label={accountTitle}>
              <Icon name="whatsapp" size={15} />
              <span className="topbar-whatsapp-dot" aria-hidden="true" />
              <span className="text-truncate">{whatsapp?.configured || whatsapp ? accountLabel : 'WhatsApp status'}</span>
            </Link>}
            {allowed('notifications') && allowed('inbox') && <BrowserNotificationToggle />}
            {allowed('notifications') && <Link className="topbar-control topbar-notifications" href="/notifications" title="Notifications" aria-current={location.pathname === '/notifications' ? 'page' : undefined} aria-label={`Notifications${notificationUnread ? `, ${notificationUnread} unread` : ''}`}>
              <Icon name="bell" size={17} />
              <span className="topbar-control-label">Notifications</span>
              {notificationUnread > 0 && <span className="topbar-notification-count" aria-hidden="true">{notificationUnread > 99 ? '99+' : notificationUnread}</span>}
            </Link>}
            <button
              type="button"
              className="topbar-control topbar-theme-toggle"
              onClick={() => changeAppearance({ mode: mode === 'dark' ? 'light' : 'dark' })}
              aria-label={mode === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
              title={mode === 'dark' ? 'Light mode' : 'Dark mode'}
            >
              <span className={mode !== 'dark' ? 'is-active' : ''} aria-hidden="true"><Icon name="sun" size={15} /></span>
              <span className={mode === 'dark' ? 'is-active' : ''} aria-hidden="true"><Icon name="moon" size={15} /></span>
            </button>
            <div className="account-menu-wrap">
              <button
                type="button"
                className="topbar-control topbar-account"
                onClick={() => { setHeaderMenuOpen((open) => !open); setFooterMenuOpen(false) }}
                aria-label="Open account menu"
                aria-expanded={headerMenuOpen}
                title={user?.name || 'Account'}
              >
                <AccountAvatar user={user} />
                <span className="topbar-account-name">{user?.name || 'Agent'}</span>
                <Icon name="more" size={14} className="account-caret" />
              </button>
              {headerMenuOpen ? (
                <AccountMenu user={user} onClose={() => setHeaderMenuOpen(false)} onLogout={onLogout} loggingOut={loggingOut} />
              ) : null}
            </div>
          </div>
        </header>
        {(allowed('notifications') || allowed('inbox')) && <NotificationPopupListener />}
        {allowed('inbox') && <DynamicIslandMessageListener />}
        {allowed('notifications') && allowed('inbox') && <BrowserNotificationsListener />}
        {(hasPermission(user, 'inbox', 'edit') || hasPermission(user, 'team', 'edit')) && <PresenceHeartbeat userId={user?.id} />}
        <main className="app-content">
          <NotificationUnreadContext.Provider value={notificationUnread}>
            {children}
          </NotificationUnreadContext.Provider>
        </main>
      </div>
    </div>
  )
}
