import { Link, usePage } from '@inertiajs/react'
import {
  FileText,
  LayoutDashboard,
  MessageCircle,
  Settings,
  ShieldCheck,
  Tag,
  Users,
  UsersRound,
  KeyRound,
  X,
} from 'lucide-react'

const sections = [
  {
    label: 'Platform',
    items: [
      { href: '/super-admin', label: 'Dashboard', icon: LayoutDashboard, exact: true },
      { href: '/super-admin/organizations', label: 'Organizations', icon: UsersRound },
      { href: '/super-admin/users', label: 'Users', icon: Users },
      { href: '/super-admin/roles', label: 'Roles & Modules', icon: KeyRound },
    ],
  },
  {
    label: 'WhatsApp',
    items: [
      { href: '/super-admin/whatsapp/accounts', label: 'Accounts', icon: MessageCircle },
      { href: '/super-admin/whatsapp/numbers', label: 'Numbers', icon: Tag },
    ],
  },
  {
    label: 'Governance',
    items: [
      { href: '/super-admin/audit-logs', label: 'Audit Logs', icon: FileText },
      { href: '/super-admin/settings', label: 'Settings', icon: Settings },
    ],
  },
]

function isActive(url, href, exact) {
  const path = url.split('?')[0].replace(/\/$/, '') || '/'
  if (exact) return path === href
  return path === href || path.startsWith(`${href}/`)
}

export default function Sidebar({ open, onClose }) {
  const { url } = usePage()

  return (
    <>
      <div className={`sa-sidebar-backdrop${open ? ' is-open' : ''}`} onClick={onClose} aria-hidden="true" />
      <aside className={`sa-sidebar${open ? ' is-open' : ''}`} aria-label="Super Admin navigation">
        <div className="sa-sidebar__brand">
          <span className="sa-sidebar__mark" aria-hidden="true"><ShieldCheck size={20} /></span>
          <span className="sa-sidebar__brand-text">
            <strong>Super Admin</strong>
            <span>Platform Console</span>
          </span>
          <button type="button" className="sa-icon-button sa-sidebar__close" onClick={onClose} aria-label="Close navigation">
            <X size={18} />
          </button>
        </div>

        <nav className="sa-sidebar__nav">
          {sections.map((section) => (
            <div className="sa-sidebar__section" key={section.label}>
              <span className="sa-sidebar__section-label">{section.label}</span>
              {section.items.map((item) => {
                const Icon = item.icon
                const active = isActive(url, item.href, item.exact)
                return (
                  <Link key={item.href} href={item.href} className={`sa-sidebar__link${active ? ' is-active' : ''}`} aria-current={active ? 'page' : undefined} onClick={onClose}>
                    <Icon size={17} aria-hidden="true" />
                    <span>{item.label}</span>
                  </Link>
                )
              })}
            </div>
          ))}
        </nav>

        <div className="sa-sidebar__note">
          <ShieldCheck size={16} aria-hidden="true" />
          <span>Platform control. Cross-organization access is audited.</span>
        </div>
      </aside>
    </>
  )
}
