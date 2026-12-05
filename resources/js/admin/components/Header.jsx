import { Link, router } from '@inertiajs/react'
import { ChevronDown, LogOut, Menu, Moon, ShieldCheck, Sun, UserRound } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useAuth } from '../../context/AuthContext.jsx'
import { changeAppearance, useColorMode } from '../../lib/appearance.js'
import { initials } from '../utils/format.js'

export default function Header({ title, subtitle, onOpenNav, breadcrumbs = [] }) {
  const { user, logout } = useAuth()
  const mode = useColorMode()
  const [menuOpen, setMenuOpen] = useState(false)
  const menuRef = useRef(null)

  useEffect(() => {
    if (!menuOpen) return undefined
    const onClick = (event) => {
      if (!menuRef.current?.contains(event.target)) setMenuOpen(false)
    }
    const onKey = (event) => {
      if (event.key === 'Escape') setMenuOpen(false)
    }
    document.addEventListener('mousedown', onClick)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onClick)
      document.removeEventListener('keydown', onKey)
    }
  }, [menuOpen])

  const signOut = async () => {
    try {
      await logout()
    } finally {
      router.visit('/login')
    }
  }

  return (
    <header className="sa-header">
      <div className="sa-header__left">
        <button type="button" className="sa-icon-button sa-header__menu" onClick={onOpenNav} aria-label="Open navigation">
          <Menu size={20} />
        </button>
        <div className="sa-header__titles">
          {breadcrumbs.length > 0 ? (
            <nav className="sa-breadcrumbs" aria-label="Breadcrumb">
              {breadcrumbs.map((crumb, index) => (
                <span key={`${crumb.label}-${index}`}>
                  {crumb.href ? <Link href={crumb.href}>{crumb.label}</Link> : <span aria-current="page">{crumb.label}</span>}
                  {index < breadcrumbs.length - 1 ? <span className="sa-breadcrumbs__sep" aria-hidden="true">/</span> : null}
                </span>
              ))}
            </nav>
          ) : null}
          <h1 className="sa-header__title">{title}</h1>
          {subtitle ? <p className="sa-header__subtitle">{subtitle}</p> : null}
        </div>
      </div>

      <div className="sa-header__right">
        <span className="sa-chip sa-chip--shield">
          <ShieldCheck size={14} aria-hidden="true" />
          Super Admin
        </span>

        <button
          type="button"
          className="sa-icon-button"
          onClick={() => changeAppearance({ mode: mode === 'dark' ? 'light' : 'dark' })}
          aria-label={mode === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
          title={mode === 'dark' ? 'Light mode' : 'Dark mode'}
        >
          {mode === 'dark' ? <Sun size={18} /> : <Moon size={18} />}
        </button>

        <div className="sa-user" ref={menuRef}>
          <button
            type="button"
            className="sa-user__button"
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={() => setMenuOpen((value) => !value)}
          >
            <span className="sa-avatar" aria-hidden="true">{initials(user?.name, 'SA')}</span>
            <span className="sa-user__meta">
              <strong>{user?.name || 'Super Admin'}</strong>
              <span>{user?.email || ''}</span>
            </span>
            <ChevronDown size={15} aria-hidden="true" />
          </button>
          {menuOpen ? (
            <div className="sa-user__menu" role="menu">
              <div className="sa-user__menu-head">
                <span className="sa-avatar sa-avatar--sm" aria-hidden="true">{initials(user?.name, 'SA')}</span>
                <div>
                  <strong>{user?.name || 'Super Admin'}</strong>
                  <span>{user?.email || ''}</span>
                </div>
              </div>
              <Link className="sa-user__menu-item" href="/dashboard" role="menuitem">
                <UserRound size={16} aria-hidden="true" />
                Workspace dashboard
              </Link>
              <button type="button" className="sa-user__menu-item" role="menuitem" onClick={signOut}>
                <LogOut size={16} aria-hidden="true" />
                Sign out
              </button>
            </div>
          ) : null}
        </div>
      </div>
    </header>
  )
}
