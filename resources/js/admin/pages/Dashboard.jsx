import { Link } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import {
  ChartNoAxesColumn,
  CircleAlert,
  LayoutDashboard,
  MessageCircle,
  MessagesSquare,
  ShieldCheck,
  Users,
  UsersRound,
} from 'lucide-react'
import DataTable from '../components/DataTable.jsx'
import StatCard from '../components/StatCard.jsx'
import StatusBadge from '../components/StatusBadge.jsx'
import { formatDate, formatNumber, formatPercent, humanize, relativeTime } from '../utils/format.js'

function TrendBars({ trend = [] }) {
  const max = Math.max(1, ...trend.map((item) => Number(item.count) || 0))
  return (
    <div className="sa-bars" role="img" aria-label="Message volume trend">
      {trend.map((item) => {
        const count = Number(item.count) || 0
        const height = Math.max(2, Math.round((count / max) * 100))
        let label = item.day
        try {
          label = new Date(`${item.day}T00:00:00`).toLocaleDateString(undefined, { weekday: 'short' })
        } catch {
          label = item.day
        }
        return (
          <div className="sa-bars__item" key={item.day} title={`${item.day}: ${count}`}>
            <span className="sa-bars__count">{count}</span>
            <span className="sa-bars__bar" style={{ height: `${height}%` }} />
            <span className="sa-bars__label">{label}</span>
          </div>
        )
      })}
    </div>
  )
}

const organizationColumns = [
  {
    key: 'name',
    header: 'Organization',
    render: (row) => (
      <div className="sa-entity">
        <span className="sa-entity__avatar" aria-hidden="true">{String(row.name || '?').charAt(0).toUpperCase()}</span>
        <span className="sa-entity__body">
          <strong>{row.name}</strong>
          <span>{row.owner_user?.email || 'No owner email'}</span>
        </span>
      </div>
    ),
  },
  { key: 'owner', header: 'Owner', render: (row) => row.owner_user?.name || '—' },
  { key: 'status', header: 'Status', render: (row) => <StatusBadge status={row.status} /> },
  { key: 'created_at', header: 'Created', render: (row) => formatDate(row.created_at) },
]

const errorColumns = [
  {
    key: 'organization',
    header: 'Organization',
    render: (row) => (
      <div className="sa-entity__body">
        <strong>{row.organization_name || row.owner_name || `Owner #${row.owner_id}`}</strong>
        <span>{row.owner_email || '—'}</span>
      </div>
    ),
  },
  { key: 'phone_number_id', header: 'Phone Number ID', render: (row) => <span className="sa-mono">{row.phone_number_id || '—'}</span> },
  { key: 'status', header: 'Status', render: (row) => <StatusBadge status={row.status} /> },
  {
    key: 'error',
    header: 'Error',
    render: (row) => (
      <span className="sa-muted">
        Registration needs attention
      </span>
    ),
  },
  { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
]

export default function Dashboard({ widgets }) {
  const [dashboard, setDashboard] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(null)

  useEffect(() => {
    const controller = new AbortController()
    setLoading(true)
    fetch('/super-admin/dashboard-data', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: controller.signal })
      .then(async (res) => {
        if (!res.ok) throw new Error('Failed to load dashboard data.')
        return res.json()
      })
      .then((data) => { if (!controller.signal.aborted) setDashboard(data.dashboard || null) })
      .catch((e) => { if (!controller.signal.aborted && e.name !== 'AbortError') setError(e.message || 'Failed to load dashboard.') })
      .finally(() => { if (!controller.signal.aborted) setLoading(false) })
    return () => controller.abort()
  }, []) // initial load only

  const organizations = dashboard?.organizations || {}
  const users = dashboard?.users || {}
  const whatsapp = dashboard?.whatsapp || {}
  const messages = dashboard?.messages || {}
  const conversations = dashboard?.conversations || {}
  const val = (v) => (dashboard ? formatNumber(v) : (loading ? '…' : '—'))

  return (
    <div className="sa-stack">
      {error && <div className="sa-table-state sa-table-state--error" role="alert"><strong>Could not load dashboard</strong><span>{error}</span></div>}
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Organizations" value={val(organizations.total)} hint={dashboard ? `${formatNumber(organizations.active)} active · ${formatNumber(organizations.suspended)} suspended` : 'Loading...'} icon={UsersRound} tone="info" />
        <StatCard label="Users" value={val(users.total)} hint={dashboard ? `${formatNumber(users.active)} active · ${formatNumber(users.platform_admins)} platform admins` : 'Loading...'} icon={Users} tone="purple" />
        <StatCard label="WhatsApp accounts" value={val(whatsapp.total)} hint={dashboard ? `${formatNumber(whatsapp.connected)} connected · ${formatNumber(whatsapp.errors)} with errors` : 'Loading...'} icon={MessageCircle} tone={whatsapp.errors > 0 ? 'warning' : 'good'} />
        <StatCard label="Messages (30 days)" value={val(messages.last_30_days)} hint={dashboard ? `${formatNumber(messages.total)} total messages` : 'Loading...'} icon={MessagesSquare} tone="good" />
        <StatCard label="Open conversations" value={val(conversations.open)} hint={dashboard ? `${formatNumber(conversations.total)} conversations total` : 'Loading...'} icon={LayoutDashboard} tone="info" />
        <StatCard label="Contacts" value={val(dashboard?.contacts)} hint="Across every organization" icon={ChartNoAxesColumn} tone="neutral" />
      </div>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Message volume</h2>
              <p className="sa-panel__subtitle">Last 7 days across the platform</p>
            </div>
          </div>
          <div className="sa-panel__body">
            {!widgets ? <div className="sa-empty-note">Loading chart…</div> : (widgets?.trend?.length ? <TrendBars trend={widgets.trend} /> : <div className="sa-empty-note">No message activity yet.</div>)}
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Platform access</h2>
              <p className="sa-panel__subtitle">Roles and organization entitlements</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/roles">Manage roles</Link>
          </div>
          <div className="sa-panel__body sa-stack">
            <div className="sa-kv">
              <div className="sa-kv__item"><span className="sa-kv__label">Global roles</span><span className="sa-kv__value">{val(dashboard?.roles)}</span></div>
              <div className="sa-kv__item"><span className="sa-kv__label">Entitled organizations</span><span className="sa-kv__value">{val(dashboard?.entitled_organizations)}</span></div>
              <div className="sa-kv__item"><span className="sa-kv__label">Suspended orgs</span><span className="sa-kv__value">{val(organizations.suspended)}</span></div>
              <div className="sa-kv__item"><span className="sa-kv__label">Integration errors</span><span className="sa-kv__value">{val(whatsapp.errors)}</span></div>
            </div>
            <p className="sa-muted" style={{ margin: 0, fontSize: 12 }}>Super Admin grants module/action entitlements per organization. Organization owners assign those granted permissions to roles/users inside their own workspace.</p>
          </div>
        </section>
      </div>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">Recently added organizations</h2>
            <p className="sa-panel__subtitle">Newest workspaces on the platform</p>
          </div>
          <Link className="sa-panel__link" href="/super-admin/organizations">View all</Link>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable columns={organizationColumns} rows={widgets?.recent_organizations || []} loading={!widgets} emptyTitle="No organizations yet" emptyMessage="Organizations appear here after owners sign up." caption="Recently added organizations" />
        </div>
      </section>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Integration attention</h2>
              <p className="sa-panel__subtitle">WhatsApp configs with registration errors</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/whatsapp/accounts">WhatsApp accounts</Link>
          </div>
          <div className="sa-panel__body sa-panel__body--flush">
            <DataTable columns={errorColumns} rows={widgets?.integration_errors || []} loading={!widgets} emptyTitle="No integration errors" emptyMessage="WhatsApp registration errors will appear here." caption="Integration errors" />
          </div>
        </section>
      </div>

      <div className="sa-note" role="status">
        <ShieldCheck size={16} aria-hidden="true" />
        <span>Super Admin data is read for monitoring and control. </span>
      </div>
    </div>
  )
}
