import { Link } from '@inertiajs/react'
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
      <span className="sa-muted" title={row.last_registration_error}>
        {String(row.last_registration_error || '').slice(0, 80)}{String(row.last_registration_error || '').length > 80 ? '…' : ''}
      </span>
    ),
  },
  { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
]

export default function Dashboard({ dashboard }) {
  const quota = dashboard.quota || {}
  const organizations = dashboard.organizations || {}
  const users = dashboard.users || {}
  const whatsapp = dashboard.whatsapp || {}
  const messages = dashboard.messages || {}
  const conversations = dashboard.conversations || {}

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard
          label="Organizations"
          value={formatNumber(organizations.total)}
          hint={`${formatNumber(organizations.active)} active · ${formatNumber(organizations.suspended)} suspended`}
          icon={UsersRound}
          tone="info"
        />
        <StatCard
          label="Users"
          value={formatNumber(users.total)}
          hint={`${formatNumber(users.active)} active · ${formatNumber(users.platform_admins)} platform admins`}
          icon={Users}
          tone="purple"
        />
        <StatCard
          label="WhatsApp accounts"
          value={formatNumber(whatsapp.total)}
          hint={`${formatNumber(whatsapp.connected)} connected · ${formatNumber(whatsapp.errors)} with errors`}
          icon={MessageCircle}
          tone={whatsapp.errors > 0 ? 'warning' : 'good'}
        />
        <StatCard
          label="Messages (30 days)"
          value={formatNumber(messages.last_30_days)}
          hint={`${formatNumber(messages.total)} total messages`}
          icon={MessagesSquare}
          tone="good"
        />
        <StatCard
          label="Open conversations"
          value={formatNumber(conversations.open)}
          hint={`${formatNumber(conversations.total)} conversations total`}
          icon={LayoutDashboard}
          tone="info"
        />
        <StatCard
          label="Contacts"
          value={formatNumber(dashboard.contacts)}
          hint="Across every organization"
          icon={ChartNoAxesColumn}
          tone="neutral"
        />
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
            {dashboard.trend?.length ? <TrendBars trend={dashboard.trend} /> : <div className="sa-empty-note">No message activity yet.</div>}
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Quota allocation</h2>
              <p className="sa-panel__subtitle">Organizations with a message quota</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/quotas">View quotas</Link>
          </div>
          <div className="sa-panel__body sa-stack">
            <div className="sa-kv">
              <div className="sa-kv__item">
                <span className="sa-kv__label">Organizations with quota</span>
                <span className="sa-kv__value">{formatNumber(quota.organizations_with_quota)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Allocated</span>
                <span className="sa-kv__value">{formatNumber(quota.allocated)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Used</span>
                <span className="sa-kv__value">{formatNumber(quota.used)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Remaining</span>
                <span className="sa-kv__value">{formatNumber(quota.remaining)}</span>
              </div>
            </div>
            <div>
              <div className="sa-stack-inline sa-muted" style={{ justifyContent: 'space-between', width: '100%', fontSize: 12 }}>
                <span>Usage</span>
                <span>{formatPercent(quota.percent)}</span>
              </div>
              <div className="sa-progress" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={quota.percent || 0}>
                <div
                  className={`sa-progress__bar${(quota.percent || 0) >= 90 ? ' sa-progress__bar--danger' : (quota.percent || 0) >= 70 ? ' sa-progress__bar--warning' : ''}`}
                  style={{ width: `${Math.min(100, quota.percent || 0)}%` }}
                />
              </div>
            </div>
            <p className="sa-muted" style={{ margin: 0, fontSize: 12 }}>
              Quotas are read-only in this phase. Ask an engineer to change allocation values.
            </p>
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
          <DataTable
            columns={organizationColumns}
            rows={dashboard.recent_organizations || []}
            emptyTitle="No organizations yet"
            emptyMessage="Organizations appear here after owners sign up."
            caption="Recently added organizations"
          />
        </div>
      </section>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Integration errors</h2>
              <p className="sa-panel__subtitle">WhatsApp registrations that need attention</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/whatsapp/accounts">View accounts</Link>
          </div>
          <div className="sa-panel__body sa-panel__body--flush">
            <DataTable
              columns={errorColumns}
              rows={dashboard.integration_errors || []}
              emptyTitle="No integration errors"
              emptyMessage="Every WhatsApp connection is healthy."
              caption="Integration errors"
            />
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Recent audit activity</h2>
              <p className="sa-panel__subtitle">Super Admin access and sensitive actions</p>
            </div>
            <Link className="sa-panel__link" href="/super-admin/audit-logs">All logs</Link>
          </div>
          <div className="sa-panel__body sa-panel__body--flush">
            {dashboard.recent_activity?.length ? (
              <div className="sa-list">
                {dashboard.recent_activity.map((log) => (
                  <div className="sa-list__item" key={log.id}>
                    <div className="sa-list__main">
                      <strong>{humanize(log.action)}</strong>
                      <span>
                        {log.actor?.name || 'Unknown actor'}
                        {log.organization?.name ? ` · ${log.organization.name}` : ''}
                      </span>
                    </div>
                    <span className="sa-list__meta">{relativeTime(log.created_at)}</span>
                  </div>
                ))}
              </div>
            ) : (
              <div className="sa-empty-note">
                <ShieldCheck size={18} aria-hidden="true" style={{ marginRight: 6, verticalAlign: 'middle' }} />
                No audited access yet.
              </div>
            )}
          </div>
        </section>
      </div>

      {dashboard.generated_at ? (
        <p className="sa-muted" style={{ margin: 0, fontSize: 11 }}>
          <CircleAlert size={12} aria-hidden="true" style={{ marginRight: 4, verticalAlign: 'middle' }} />
          Snapshot generated {formatDate(dashboard.generated_at, { withTime: true })}. Refreshing the page recalculates these read-only metrics.
        </p>
      ) : null}
    </div>
  )
}
