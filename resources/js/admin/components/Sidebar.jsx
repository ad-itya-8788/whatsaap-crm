import { Link, usePage } from '@inertiajs/react'
import { Activity, LayoutDashboard, Settings, ShieldCheck, UsersRound, X } from 'lucide-react'

const platformItems = [
  { href: '/super-admin', label: 'Dashboard', icon: LayoutDashboard, exact: true },
  { href: '/super-admin/organizations', label: 'Organizations', icon: UsersRound },
  { href: '/super-admin/reports', label: 'Reports', icon: Activity },
  { href: '/super-admin/automations', label: 'Automations', icon: Activity },
  { href: '/super-admin/message-queue', label: 'Message Queue', icon: Activity },
  { href: '/super-admin/system-health', label: 'System Health', icon: ShieldCheck },
  { href: '/super-admin/settings', label: 'Settings', icon: Settings },
]

function isActive(url, href, exact) {
  const path = url.split('?')[0].replace(/\/$/, '') || '/'
  if (exact) return path === href
  return path === href || path.startsWith(`${href}/`)
}

export default function Sidebar({ open, onClose, items = platformItems, organization }) {
  const { url } = usePage()

  return (
    <>
      <div className={`sa-sidebar-backdrop${open ? ' is-open' : ''}`} onClick={onClose} aria-hidden="true" />
      <aside className={`sa-sidebar${open ? ' is-open' : ''}`} aria-label={organization ? "Organization navigation" : "Super Admin navigation"}>
        <div className="sa-sidebar__brand">
          <Link href="/super-admin" className="sa-brand-logo" aria-label="Aayojan AI Ping Super Admin dashboard" onClick={onClose}>
            <img src="/img/logo.png" alt="" width="2172" height="724" />
          </Link>
          <span className="sa-sidebar__role"><ShieldCheck size={13} /> {organization?.name || "Super Admin"}</span>
          <button type="button" className="sa-icon-button sa-sidebar__close" onClick={onClose} aria-label="Close navigation">
            <X size={18} />
          </button>
        </div>

        <nav className="sa-sidebar__nav">
          {items.map((item) => {
                const Icon = item.icon
                const active = item.matches ? item.matches(url.split('?')[0]) : isActive(url, item.href, item.exact)
                return (
                  <Link key={item.href} href={item.href} className={`sa-sidebar__link${active ? ' is-active' : ''}`} aria-current={active ? 'page' : undefined} onClick={onClose}>
                    <Icon size={17} aria-hidden="true" />
                    <span>{item.label}</span>
                  </Link>
                )
          })}
        </nav>

      </aside>
    </>
  )
}
