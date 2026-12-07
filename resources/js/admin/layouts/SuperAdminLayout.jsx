import { Link, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { ShieldAlert } from 'lucide-react'
import { useAuth } from '../../context/AuthContext.jsx'
import Footer from '../components/Footer.jsx'
import Header from '../components/Header.jsx'
import Sidebar from '../components/Sidebar.jsx'
import OrganizationAdminLayout from './OrganizationAdminLayout.jsx'
import '../css/admin.css'

const PAGE_META = [
  { match: (path) => path === '/super-admin', title: 'Super Admin Dashboard', subtitle: 'Platform performance and organization management.' },
  { match: (path) => path === '/super-admin/organizations', title: 'Organizations', subtitle: 'Every workspace registered on the platform.' },
  { match: (path) => path.includes('/directory/'), title: 'Workspace records', subtitle: 'Manage records for the selected organization.' },
  { match: (path) => /^\/super-admin\/organizations\/\d+/.test(path), title: 'Organization details', subtitle: 'Organization settings and usage.' },
  { match: (path) => path === '/super-admin/users', title: 'Users', subtitle: 'All platform users, their roles, and organization membership.' },
  { match: (path) => /^\/super-admin\/users\/\d+/.test(path), title: 'User details', subtitle: 'Account and permission management.' },
  { match: (path) => path === '/super-admin/whatsapp/accounts', title: 'WhatsApp Accounts', subtitle: 'Meta WhatsApp connections across organizations. Tokens are never shown.' },
  { match: (path) => path === '/super-admin/settings', title: 'Platform Settings', subtitle: 'Platform configuration and access management.' },
  { match: (path) => path.startsWith('/super-admin/operations/'), title: 'Platform Operations', subtitle: 'Monitor workspace resources and manage supported integrations.' },
  { match: (path) => path === '/super-admin/system-health', title: 'System Health', subtitle: 'Database and queue diagnostics.' },
  { match: (path) => path === '/super-admin/reports', title: 'Platform Reports', subtitle: 'Compare activity across selected periods.' },
]

function metaFor(path) {
  return PAGE_META.find((entry) => entry.match(path)) || {
    title: 'Super Admin',
    subtitle: 'Platform console.',
  }
}

export default function SuperAdminLayout({ children }) {
  const { url, props } = usePage()
  if (props.organizationContext) {
    return <OrganizationAdminLayout organization={props.organizationContext} Shell={AdminShell}>{children}</OrganizationAdminLayout>
  }
  return <AdminShell meta={metaFor(url.split('?')[0].replace(/\/$/, '') || '/super-admin')}>{children}</AdminShell>
}

function AdminShell({ children, meta, items, organization }) {
  const { user } = useAuth()
  const { url, props } = usePage()
  const [navOpen, setNavOpen] = useState(false)
  const path = (url.split('?')[0].replace(/\/$/, '') || '/super-admin')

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
      <Sidebar open={navOpen} onClose={() => setNavOpen(false)} items={items} organization={organization} />
      <div className="sa-main">
        <Header
          title={meta.title}
          subtitle={meta.subtitle}
          onOpenNav={() => setNavOpen(true)}
          breadcrumbs={organization ? [{ label: 'Organizations', href: '/super-admin/organizations' }, { label: organization.name, href: `/super-admin/organizations/${organization.id}/overview` }, { label: meta.title }]
            : path === '/super-admin' ? [] : [{ label: 'Super Admin', href: '/super-admin' }, { label: meta.title }]}
        />
        <main className="sa-content" id="super-admin-content">
          {props.flash?.success && <div className="sa-note" role="status">{props.flash.success}</div>}
          {children}
        </main>
        <Footer />
      </div>
    </div>
  )
}
