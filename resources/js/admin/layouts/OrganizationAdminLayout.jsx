// Ye layout selected organization ka header, navigation aur tabs dikhata hai.
import { Link, usePage } from '@inertiajs/react'
import { Activity, ArrowLeft, ChevronDown, Database, LayoutDashboard, MessageCircle, Settings, UsersRound } from 'lucide-react'
import StatusBadge from '../components/StatusBadge.jsx'
import { initials } from '../utils/format.js'

// Current route se sidebar section aur active tab select karta hai.
export default function OrganizationAdminLayout({ organization, Shell, children }) {
  const { url } = usePage()
  const base = `/super-admin/organizations/${organization.id}`
  const path = url.split('?')[0].slice(base.length)
  const matches = (...prefixes) => (value) => prefixes.some((prefix) => value.startsWith(base + prefix))
  const items = [
    { href: base + '/overview', label: 'Overview', icon: LayoutDashboard },
    { href: base + '/users', label: 'Users & Access', icon: UsersRound, matches: matches('/users', '/access/') },
    { href: base + '/whatsapp', label: 'WhatsApp', icon: MessageCircle },
    { href: base + '/directory/contacts', label: 'CRM Management', icon: Database, matches: matches('/directory/', '/broadcasts/', '/operations/conversations') },
    { href: base + '/reports', label: 'Reports', icon: Activity, matches: matches('/reports', '/operations/api-requests', '/operations/webhook-events', '/operations/failed-messages') },
    { href: base + '/settings', label: 'Settings', icon: Settings, matches: matches('/settings', '/operations/api-keys', '/operations/ai-configurations', '/operations/webhooks', '/operations/enquiry-mappings') },
  ]
  const active = items.find((item) => item.matches?.(base + path) || item.href === base + path)
  const groups = {
    'Users & Access': [['Users', '/users'], ['Roles', '/access/roles'], ['Permissions', '/access/permissions'], ['Module Access', '/access/module-access']],
    'CRM Management': [['Contacts', '/directory/contacts'], ['Conversations', '/operations/conversations'], ['Templates', '/directory/templates'], ['Broadcasts', '/directory/broadcasts'], ['Quick Replies', '/directory/quick-replies'], ['Tags', '/directory/tags']],
    Settings: [['General', '/settings'], ['Integrations', '/operations/webhooks'], ['API Keys', '/operations/api-keys'], ['Enquiry Mappings', '/operations/enquiry-mappings'], ['AI Configuration', '/operations/ai-configurations'], ['Account Management', '/settings#danger-zone']],
    Reports: [['Overview', '/reports'], ['Messages', '/reports?tab=messages'], ['Broadcasts', '/reports?tab=broadcasts'], ['Templates', '/reports?tab=templates'], ['External API', '/operations/api-requests'], ['Webhooks', '/operations/webhook-events'], ['Failed Messages', '/operations/failed-messages']],
  }
  const reportTab = new URLSearchParams(url.split('?')[1]).get('tab')
  const activeTab = path === '/reports' && reportTab ? `/reports?tab=${reportTab}` : path
  const isOverview = active?.label === 'Overview'
  return <Shell meta={{ title: active?.label || 'Organization' }} items={items} organization={organization}>
    <div className="sa-stack">
      <section className={`sa-panel sa-panel__header sa-organization-heading${isOverview ? ' sa-organization-heading--overview' : ''}`}>
        <div className="sa-entity">
          <span className="sa-entity__avatar" aria-hidden="true">{initials(organization.name)}</span>
          <div className="sa-entity__body">
            <strong>{organization.name}</strong>
            <Link href="/super-admin/organizations">{isOverview && <ArrowLeft size={14} />} All organizations</Link>
          </div>
        </div>
        <div className="sa-stack-inline">
          <StatusBadge status={organization.status} />
          <StatusBadge status={organization.whatsapp_connected ? 'connected' : 'disconnected'}
            label={organization.whatsapp_connected ? 'WhatsApp connected' : 'WhatsApp disconnected'} />
          <details className="sa-organization-actions">
            <summary className="sa-button sa-button--ghost">Actions {isOverview && <ChevronDown size={16} />}</summary>
            <div className="sa-panel"><Link href={base + '/settings'}>Edit organization</Link><Link href={base + '/settings#danger-zone'}>Account management</Link></div>
          </details>
        </div>
      </section>
      {groups[active?.label] && <nav className="sa-org-tabs" aria-label={active.label + ' tabs'}>
        {groups[active.label].map(([label, href]) => <Link key={href} href={base + href}
          aria-current={activeTab === href ? 'page' : undefined}>{label}</Link>)}
      </nav>}
      <div key={organization.id}>{children}</div>
    </div>
  </Shell>
}
