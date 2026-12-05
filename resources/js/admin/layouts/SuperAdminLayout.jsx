import { Link, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { ShieldAlert } from 'lucide-react'
import { useAuth } from '../../context/AuthContext.jsx'
import Footer from '../components/Footer.jsx'
import Header from '../components/Header.jsx'
import Sidebar from '../components/Sidebar.jsx'
import '../css/admin.css'

const PAGE_META = [
  { match: (path) => path === '/super-admin', title: 'Platform Dashboard', subtitle: 'Read-only overview of every organization on the platform.' },
  { match: (path) => path === '/super-admin/organizations', title: 'Organizations', subtitle: 'Every workspace registered on the platform.' },
  { match: (path) => /^\/super-admin\/organizations\/\d+/.test(path), title: 'Organization details', subtitle: 'Cross-organization read view. This access is written to the audit log.' },
  { match: (path) => path === '/super-admin/users', title: 'Users', subtitle: 'All platform users, their roles, and organization membership.' },
  { match: (path) => /^\/super-admin\/users\/\d+/.test(path), title: 'User details', subtitle: 'Read-only account and permission overview.' },
  { match: (path) => path === '/super-admin/whatsapp/accounts', title: 'WhatsApp Accounts', subtitle: 'Meta WhatsApp connections across organizations. Tokens are never shown.' },
  { match: (path) => path === '/super-admin/whatsapp/numbers', title: 'WhatsApp Numbers', subtitle: 'Phone number IDs and WABA mappings per organization.' },
  { match: (path) => path === '/super-admin/quotas', title: 'Quotas', subtitle: 'Message quota allocation and usage by organization.' },
  { match: (path) => path === '/super-admin/audit-logs', title: 'Audit Logs', subtitle: 'Super Admin access and sensitive platform actions.' },
  { match: (path) => path === '/super-admin/settings', title: 'Platform Settings', subtitle: 'Read-only platform configuration and role overview.' },
]

function metaFor(path) {
  return PAGE_META.find((entry) => entry.match(path)) || {
    title: 'Super Admin',
    subtitle: 'Platform console.',
  }
}

export default function SuperAdminLayout({ children }) {
  const { user } = useAuth()
  const { url } = usePage()
  const [navOpen, setNavOpen] = useState(false)
  const path = (url.split('?')[0].replace(/\/$/, '') || '/super-admin')
  const meta = metaFor(path)

  useEffect(() => {
    setNavOpen(false)
    if (typeof window !== 'undefined') window.scrollTo({ top: 0 })
  }, [url])

  if (!user?.is_super_admin) {
    return (
      <div className="sa-guard">
        <ShieldAlert size={28} aria-hidden="true" />
        <h1>Super Admin access required</h1>
        <p>This console is restricted to platform administrators. Your session does not have permission to view it.</p>
        <Link className="sa-button sa-button--primary" href="/dashboard">Return to workspace</Link>
      </div>
    )
  }

  return (
    <div className="sa-app">
      <Sidebar open={navOpen} onClose={() => setNavOpen(false)} />
      <div className="sa-main">
        <Header
          title={meta.title}
          subtitle={meta.subtitle}
          onOpenNav={() => setNavOpen(true)}
          breadcrumbs={path === '/super-admin' ? [] : [{ label: 'Super Admin', href: '/super-admin' }, { label: meta.title }]}
        />
        <main className="sa-content" id="super-admin-content">
          {children}
        </main>
        <Footer />
      </div>
    </div>
  )
}
