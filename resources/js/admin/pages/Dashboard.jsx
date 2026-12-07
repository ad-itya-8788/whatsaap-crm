import { useEffect, useState } from 'react'
import { Link } from '@inertiajs/react'
import {
  MessageCircle,
  MessagesSquare,
  Users,
  UsersRound,
} from 'lucide-react'
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import DataTable from '../components/DataTable.jsx'
import StatCard from '../components/StatCard.jsx'
import StatusBadge from '../components/StatusBadge.jsx'
import api from '../../api/client.js'
import { errorMessage } from '../../lib/utils.js'
import { formatDate, formatNumber, relativeTime } from '../utils/format.js'

function MessageActivity({ trend }) {
  return (
    <div className="sa-dashboard-chart" role="img" aria-label="Daily sent and received WhatsApp messages">
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={trend} margin={{ top: 8, right: 12, bottom: 6, left: -10 }}>
          <CartesianGrid vertical={false} stroke="#e4ede7" />
          <XAxis dataKey="day" tickFormatter={(day) => formatDate(day + 'T00:00:00')} minTickGap={23} tick={{ fontSize: 11 }} />
          <YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
          <Tooltip />
          <Legend />
          <Area name="Sent messages" dataKey="sent" stroke="#087b50" fill="#a6e6bd" fillOpacity={0.42} type="monotone" isAnimationActive={false} />
          <Area name="Received messages" dataKey="received" stroke="#66ad30" fill="#d7edbc" fillOpacity={0.42} type="monotone" isAnimationActive={false} />
        </AreaChart>
      </ResponsiveContainer>
    </div>
  )
}

function OrganizationGrowth({ rows }) {
  return <div className="sa-dashboard-chart" role="img" aria-label="Organizations registered each day">
    <ResponsiveContainer width="100%" height="100%">
      <BarChart data={rows} margin={{ top: 8, right: 12, bottom: 6, left: -10 }}>
        <CartesianGrid vertical={false} stroke="#e4ede7" />
        <XAxis dataKey="day" minTickGap={25} tickFormatter={(day) => formatDate(day + 'T00:00:00')} tick={{ fontSize: 11 }} />
        <YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
        <Tooltip />
        <Bar name="New organizations" dataKey="total" fill="#20a963" radius={[4, 4, 0, 0]} isAnimationActive={false} />
      </BarChart>
    </ResponsiveContainer>
  </div>
}

const organizationColumns = [
  {
    key: 'name',
    header: 'Organization',
    render: (row) => (
      <div className="sa-entity">
        <span className="sa-entity__avatar" aria-hidden="true">{String(row.name || '?').charAt(0).toUpperCase()}</span>
        <span className="sa-entity__body">
          <Link className="sa-strong" href={`/super-admin/organizations/${row.id}`}>{row.name}</Link>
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
    render: () => <span className="sa-muted">Registration needs attention</span>,
  },
  { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
]

export default function Dashboard({ dashboard: initialDashboard }) {
  const [dashboard, setDashboard] = useState(initialDashboard ?? null)
  const [loading, setLoading] = useState(!initialDashboard)
  const [loadError, setLoadError] = useState('')
  const [retry, setRetry] = useState(0)
  const [days, setDays] = useState(30)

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
          params: { days },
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
  }, [initialDashboard, retry, days])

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
    <div className="sa-stack sa-dashboard">
      <section className="sa-panel sa-dashboard__controls" aria-labelledby="platform-controls">
        <div className="sa-panel__header">
          <h2 className="sa-panel__title" id="platform-controls">Platform controls</h2>
          <button type="button" className="sa-button sa-button--ghost" disabled={loading} onClick={() => setRetry((value) => value + 1)}>Refresh dashboard</button>
        </div>
        <div className="sa-panel__body sa-stack-inline">
          <Link className="sa-button sa-button--primary" href="/super-admin/organizations">Manage organizations</Link>
          <Link className="sa-button sa-button--ghost" href="/super-admin/users">Manage users</Link>
          <Link className="sa-button sa-button--ghost" href="/super-admin/roles">Review roles and modules</Link>
          <Link className="sa-button sa-button--ghost" href="/super-admin/whatsapp/accounts">Review WhatsApp connections</Link>
          <Link className="sa-button sa-button--ghost" href="/super-admin/reports">Platform reports</Link>
          <Link className="sa-button sa-button--ghost" href="/super-admin/system-health">System health</Link>
        </div>
      </section>
      <div className="sa-grid sa-dashboard__kpis">
        <StatCard label="Organizations" value={val(organizations.total)} hint={isLoading ? 'Loading...' : `${formatNumber(organizations.active)} active · ${formatNumber(organizations.suspended)} suspended`} icon={UsersRound} tone="info" />
        <StatCard label="Users" value={val(users.total)} hint={isLoading ? 'Loading...' : `${formatNumber(users.active)} active · ${formatNumber(users.platform_admins)} platform admins`} icon={Users} tone="purple" />
        <StatCard label="WhatsApp accounts" value={val(whatsapp.total)} hint={isLoading ? 'Loading...' : `${formatNumber(whatsapp.connected)} connected · ${formatNumber(whatsapp.errors)} with errors`} icon={MessageCircle} tone={whatsapp.errors > 0 ? 'warning' : 'good'} />
        <StatCard label="Total messages" value={val(messages.total)} icon={MessagesSquare} tone="good" />
        <StatCard label="Active organizations" value={val(organizations.active)} icon={UsersRound} tone="good" />
        <StatCard label="Suspended organizations" value={val(organizations.suspended)} icon={UsersRound} tone="warning" />
        <StatCard label="Failed messages" value={val(messages.failed)} icon={MessagesSquare} tone="warning" />
        <StatCard label="Active broadcasts" value={val(dashboard?.broadcasts?.active)} icon={MessageCircle} tone="info" />
      </div>

      <details className="sa-panel sa-dashboard__details">
        <summary className="sa-panel__header">Delivery and operations</summary>
        <dl className="sa-panel__body sa-kv">
          {[
            ['WhatsApp accounts not connected', whatsapp.disconnected],
            ['Contacts', dashboard?.contacts], ['Open conversations', conversations.open], ['Total conversations', conversations.total],
            ['Received', messages.received], ['Sent status', messages.sent],
            ['Delivered status', messages.delivered], ['Read status', messages.read], ['Failed messages', messages.failed],
            ['Templates', dashboard?.templates?.total], ['Approved templates', dashboard?.templates?.approved], ['Pending templates', dashboard?.templates?.pending],
            ['Active broadcasts', dashboard?.broadcasts?.active], ['Completed broadcasts', dashboard?.broadcasts?.completed], ['Failed broadcasts', dashboard?.broadcasts?.failed],
            ['External API records', dashboard?.api_records], ['Failed jobs', dashboard?.failed_jobs],
          ].map(([label, count]) => <div className="sa-kv__item" key={label}>
            <dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{val(count)}</dd>
          </div>)}
        </dl>
      </details>
      <div className="sa-grid sa-dashboard__charts">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Message activity</h2>
              <p className="sa-panel__subtitle">Sent and received across the platform</p>
            </div>
            <select className="sa-select" aria-label="Message date range" value={days} onChange={(event) => setDays(Number(event.target.value))}>
              {[7, 14, 30].map((period) => <option key={period} value={period}>Last {period} days</option>)}
            </select>
          </div>
          <div className="sa-panel__body">
            {loading ? <div className="sa-dashboard-chart sa-dashboard-chart--loading" role="status">Loading chart…</div>
              : loadError ? <div className="sa-empty-note" role="alert">{loadError}</div>
                : dashboard?.trend?.length ? <MessageActivity trend={dashboard.trend} /> : <div className="sa-empty-note">No message activity yet.</div>}
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header"><h2 className="sa-panel__title">Organization growth</h2></div>
          <div className="sa-panel__body">
            {loading ? <div className="sa-dashboard-chart sa-dashboard-chart--loading" role="status">Loading organization growth…</div>
              : loadError ? <p role="alert">{loadError}</p> : <OrganizationGrowth rows={dashboard.organization_growth ?? []} />}
          </div>
        </section>
      </div>
      <div className="sa-grid sa-dashboard__activity">
        <section className="sa-panel sa-dashboard__organizations">
          <div className="sa-panel__header">
            <h2 className="sa-panel__title">Recent organizations</h2>
            <Link className="sa-panel__link" href="/super-admin/organizations">View all</Link>
          </div>
          <div className="sa-panel__body sa-panel__body--flush">
            <DataTable columns={organizationColumns} rows={dashboard?.recent_organizations || []} loading={isLoading} emptyTitle="No organizations yet" emptyMessage="Organizations appear here after owners sign up." caption="Recently added organizations" />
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
  )
}
