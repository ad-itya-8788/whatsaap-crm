import { Link } from '@inertiajs/react'
import WhatsAppList from './List.jsx'
import WorkspaceConnection from './WorkspaceConnection.jsx'
import Diagnostics from './Diagnostics.jsx'

export default function WhatsAppAccounts(props) {
  const { organizationContext: organization, tab, diagnostics } = props
  if (!organization) return <WhatsAppList {...props} />
  const base = `/super-admin/organizations/${organization.id}/whatsapp`

  return <div className="sa-stack">
    <nav className="sa-org-tabs" aria-label="WhatsApp tabs">
      {[['configuration', 'Configuration'], ['webhook', 'Webhook'], ['diagnostics', 'Connection & Diagnostics']].map(([name, label]) =>
        <Link key={name} href={name === 'configuration' ? base : base + '?tab=' + name} aria-current={tab === name ? 'page' : undefined}>{label}</Link>)}
    </nav>
    <Diagnostics key={tab} tab={tab} data={diagnostics} organization={organization} />
    {tab === 'configuration' && <WorkspaceConnection key={organization.id} organization={organization} account={props.workspaceAccount} />}
  </div>
}
