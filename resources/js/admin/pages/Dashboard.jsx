import { useEffect, useState } from 'react'
import { Link } from '@inertiajs/react'
import {
  ChartNoAxesColumn,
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
import api from '../../api/client.js'
import { errorMessage } from '../../lib/utils.js'
import { formatDate, formatNumber, humanize, relativeTime } from '../utils/format.js'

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
      <span className="sa-muted" title={row.last_registration_error}>
        {String(row.last_registration_error || '').slice(0, 80)}{String(row.last_registration_error || '').length > 80 ? '…' : ''}
      </span>
    ),
  },
  { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
]

export default function Dashboard({ dashboard: initialDashboard }) {
  const [dashboard, setDashboard] = useState(initialDashboard ?? null)
  const [loading, setLoading] = useState(!initialDashboard)
  const [loadError, setLoadError] = useState('')
  const [retry, setRetry] = useState(0)

  useEffect(() => {
    if (initialDashboard) {
      setDashboard(initialDashboard)
      setLoadError('')
      setLoading(false)
      return undefined
    }

    const controller = new AbortController()
    const load = async () => {
      setLoading(true)
      setLoadError('')
      try {
        const { data } = await api.get('/super-admin/dashboard-data', {
          signal: controller.signal,
          timeout: 30000,
        })
        if (!controller.signal.aborted) {
          if (!data?.dashboard) {
            setLoadError('The dashboard response did not contain data.')
          } else {
            setDashboard(data.dashboard)
          }
        }
      } catch (requestError) {
        if (!controller.signal.aborted) {
          setLoadError(errorMessage(requestError, 'Unable to load platform dashboard data.'))
        }
      } finally {
        if (!controller.signal.aborted) setLoading(false)
      }
    }

    void load()
    return () => controller.abort()
  }, [initialDashboard, retry])

  if (!dashboard && loadError) {
    return (
      <section className="sa-panel sa-stack" role="alert">
        <strong>Could not load platform dashboard</strong>
        <span className="sa-muted">{loadError}</span>
        <div><button type="button" className="sa-button sa-button--primary" onClick={() => setRetry((value) => value + 1)}>Try again</button></div>
      </section>
    )
  }

  const isLoading = loading && !dashboard
  const organizations = dashboard?.organizations || {}
  const users = dashboard?.users || {}
  const whatsapp = dashboard?.whatsapp || {}
  const messages = dashboard?.messages || {}
  const conversations = dashboard?.conversations || {}
  const val = (v) => (dashboard ? formatNumber(v) : isLoading ? '…' : '—')

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Organizations" value={val(organizations.total)} hint={isLoading ? 'Loading...' : `${formatNumber(organizations.active)} active · ${formatNumber(organizations.suspended)} suspended`} icon={UsersRound} tone="info" />
        <StatCard label="Users" value={val(users.total)} hint={isLoading ? 'Loading...' : `${formatNumber(users.active)} active · ${formatNumber(users.platform_admins)} platform admins`} icon={Users} tone="purple" />
        <StatCard label="WhatsApp accounts" value={val(whatsapp.total)} hint={isLoading ? 'Loading...' : `${formatNumber(whatsapp.connected)} connected · ${formatNumber(whatsapp.errors)} with errors`} icon={MessageCircle} tone={whatsapp.errors > 0 ? 'warning' : 'good'} />
        <StatCard label="Messages (30 days)" value={val(messages.last_30_days)} hint={isLoading ? 'Loading...' : `${formatNumber(messages.total)} total messages`} icon={MessagesSquare} tone="good" />
        <StatCard label="Open conversations" value={val(conversations.open)} hint={isLoading ? 'Loading...' : `${formatNumber(conversations.total)} conversations total`} icon={LayoutDashboard} tone="info" />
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
            {isLoading ? <div className="sa-empty-note">Loading chart…</div> : (dashboard?.trend?.length ? <TrendBars trend={dashboard.trend} /> : <div className="sa-empty-note">No message activity yet.</div>)}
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
          <DataTable columns={organizationColumns} rows={dashboard?.recent_organizations || []} loading={isLoading} emptyTitle="No organizations yet" emptyMessage="Organizations appear here after owners sign up." caption="Recently added organizations" />
        </div>
      </section>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Recent platform activity</h2>
              <p className="sa-panel__subtitle">Latest super-admin audit entries</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/audit-logs">Audit logs</Link>
          </div>
          <div className="sa-panel__body">
            {isLoading ? <div className="sa-empty-note">Loading activity…</div> : (dashboard?.recent_activity?.length ? (
              <ul className="sa-activity">
                {dashboard.recent_activity.map((item) => (
                  <li className="sa-activity__item" key={item.id}>
                    <span className="sa-activity__dot" aria-hidden="true" />
                    <div className="sa-activity__body">
                      <strong>{humanize(item.action)}</strong>
                      <span>
                        {item.actor?.name || 'System'}
                        {item.organization?.name ? ` · ${item.organization.name}` : ''}
                        {item.target_type ? ` · ${humanize(item.target_type)}` : ''}
                      </span>
                    </div>
                    <span className="sa-activity__time">{relativeTime(item.created_at)}</span>
                  </li>
                ))}
              </ul>
            ) : <div className="sa-empty-note">No admin activity recorded yet.</div>)}
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Integration attention</h2>
              <p className="sa-panel__subtitle">WhatsApp configs with registration errors</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/whatsapp/accounts">WhatsApp accounts</Link>
          </div>
          <div className="sa-panel__body sa-panel__body--flush">
            <DataTable columns={errorColumns} rows={dashboard?.integration_errors || []} loading={isLoading} emptyTitle="No integration errors" emptyMessage="WhatsApp registration errors will appear here." caption="Integration errors" />
          </div>
        </section>
      </div>

      <div className="sa-note" role="status">
        <ShieldCheck size={16} aria-hidden="true" />
        <span>Super Admin data is read for monitoring and control. Cross-organization access is explicit and audited.</span>
      </div>
    </div>
  )
}
