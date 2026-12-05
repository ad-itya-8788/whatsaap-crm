import { Link } from '@inertiajs/react'
import { ArrowLeft, MessageCircle, MessagesSquare, ShieldCheck, Users, UsersRound } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { formatDate, formatNumber, formatPercent, humanize, relativeTime } from '../../utils/format.js'

export default function OrganizationShow({ organization, owner, stats = {}, users = [], whatsapp = [], quota = {}, trend = [], recent_activity = [] }) {
  const whatsappColumns = [
    {
      key: 'phone_number_id',
      header: 'Phone Number ID',
      render: (row) => (
        <div className="sa-entity__body">
          <strong className="sa-mono">{row.phone_number_id || '—'}</strong>
          <span className="sa-mono">WABA {row.waba_id || '—'}</span>
        </div>
      ),
    },
    { key: 'status', header: 'Status', render: (row) => <StatusBadge status={row.status} /> },
    { key: 'connected_at', header: 'Connected', render: (row) => formatDate(row.connected_at, { withTime: true }) },
    { key: 'registered_at', header: 'Registered', render: (row) => formatDate(row.registered_at, { withTime: true }) },
    {
      key: 'error',
      header: 'Registration error',
      render: (row) => row.last_registration_error
        ? <span className="sa-muted" title={row.last_registration_error}>{String(row.last_registration_error).slice(0, 60)}…</span>
        : <span className="sa-muted">None</span>,
    },
  ]

  const userColumns = [
    {
      key: 'name',
      header: 'User',
      render: (row) => (
        <div className="sa-entity__body">
          <strong>{row.name}</strong>
          <span>{row.email}</span>
        </div>
      ),
    },
    {
      key: 'role',
      header: 'Role',
      render: (row) => (
        <span className="sa-stack-inline">
          <StatusBadge status={row.is_owner ? 'owner' : row.role} label={row.role_name || humanize(row.role)} />
        </span>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => <StatusBadge status={row.is_active ? 'active' : 'inactive'} />,
    },
    {
      key: 'modules',
      header: 'Module access',
      render: (row) => (
        <span className="sa-tag-list">
          {(row.module_access || []).slice(0, 5).map((module) => <span className="sa-tag" key={module}>{humanize(module)}</span>)}
          {(row.module_access || []).length > 5 ? <span className="sa-tag">+{(row.module_access || []).length - 5}</span> : null}
        </span>
      ),
    },
    { key: 'last_seen_at', header: 'Last seen', render: (row) => row.last_seen_at ? relativeTime(row.last_seen_at) : '—' },
  ]

  const maxTrend = Math.max(1, ...trend.map((item) => Number(item.count) || 0))

  return (
    <div className="sa-stack">
      <div>
        <Link className="sa-panel__link" href="/super-admin/organizations">
          <ArrowLeft size={14} aria-hidden="true" style={{ marginRight: 4, verticalAlign: 'middle' }} />
          Back to organizations
        </Link>
      </div>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">{organization.name}</h2>
            <p className="sa-panel__subtitle">
              Selected organization · Owner {owner?.name || '—'} ({owner?.email || 'no email'})
            </p>
          </div>
          <div className="sa-stack-inline">
            <StatusBadge status={organization.status} />
            <span className="sa-chip">Org #{organization.id}</span>
          </div>
        </div>
        <div className="sa-panel__body">
          <div className="sa-kv">
            <div className="sa-kv__item">
              <span className="sa-kv__label">Owner user ID</span>
              <span className="sa-kv__value">#{organization.owner_user_id}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Owner status</span>
              <span className="sa-kv__value">{owner?.is_active ? 'Active' : 'Inactive'}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Created</span>
              <span className="sa-kv__value">{formatDate(organization.created_at, { withTime: true })}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Last message</span>
              <span className="sa-kv__value">{stats.last_message_at ? relativeTime(stats.last_message_at) : '—'}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Suspended at</span>
              <span className="sa-kv__value">{organization.suspended_at ? formatDate(organization.suspended_at, { withTime: true }) : 'Not suspended'}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Suspension reason</span>
              <span className="sa-kv__value">{organization.suspended_reason || '—'}</span>
            </div>
          </div>
        </div>
      </section>

      <div className="sa-grid sa-grid--stats">
        <StatCard label="Users" value={formatNumber(stats.users)} icon={Users} tone="purple" />
        <StatCard label="Messages" value={formatNumber(stats.messages)} icon={MessagesSquare} tone="good" />
        <StatCard label="Conversations" value={formatNumber(stats.conversations)} hint={`${formatNumber(stats.open_conversations)} open`} icon={MessageCircle} tone="info" />
        <StatCard label="Contacts" value={formatNumber(stats.contacts)} icon={UsersRound} tone="neutral" />
        <StatCard
          label="WhatsApp accounts"
          value={formatNumber(stats.whatsapp_accounts)}
          hint={`${formatNumber(stats.whatsapp_connected)} connected`}
          icon={ShieldCheck}
          tone={stats.integration_errors > 0 ? 'warning' : 'good'}
        />
      </div>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Quota usage</h2>
              <p className="sa-panel__subtitle">Read-only allocation for this organization</p>
            </div>
          </div>
          <div className="sa-panel__body sa-stack">
            <div className="sa-kv">
              <div className="sa-kv__item">
                <span className="sa-kv__label">Limit</span>
                <span className="sa-kv__value">{quota.limit === null || quota.limit === undefined ? 'Unlimited' : formatNumber(quota.limit)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Used</span>
                <span className="sa-kv__value">{formatNumber(quota.used)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Remaining</span>
                <span className="sa-kv__value">{quota.remaining === null || quota.remaining === undefined ? '—' : formatNumber(quota.remaining)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Usage</span>
                <span className="sa-kv__value">{formatPercent(quota.percent)}</span>
              </div>
            </div>
            <div className="sa-progress" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={quota.percent || 0}>
              <div
                className={`sa-progress__bar${(quota.percent || 0) >= 90 ? ' sa-progress__bar--danger' : (quota.percent || 0) >= 70 ? ' sa-progress__bar--warning' : ''}`}
                style={{ width: `${Math.min(100, quota.percent || 0)}%` }}
              />
            </div>
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Message trend</h2>
              <p className="sa-panel__subtitle">Last 14 days</p>
            </div>
          </div>
          <div className="sa-panel__body">
            {trend.length ? (
              <div className="sa-bars" role="img" aria-label="Organization message trend">
                {trend.map((item) => {
                  const count = Number(item.count) || 0
                  let label = item.day
                  try { label = new Date(`${item.day}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) } catch { label = item.day }
                  return (
                    <div className="sa-bars__item" key={item.day} title={`${item.day}: ${count}`}>
                      <span className="sa-bars__bar" style={{ height: `${Math.max(2, Math.round((count / maxTrend) * 100))}%` }} />
                      <span className="sa-bars__label">{label}</span>
                    </div>
                  )
                })}
              </div>
            ) : <div className="sa-empty-note">No messages in the last 14 days.</div>}
          </div>
        </section>
      </div>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">WhatsApp connections</h2>
            <p className="sa-panel__subtitle">Access tokens and verify tokens are never exposed</p>
          </div>
          <Link className="sa-panel__link" href="/super-admin/whatsapp/accounts">All accounts</Link>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={whatsappColumns}
            rows={whatsapp}
            emptyTitle="No WhatsApp connection"
            emptyMessage="This organization has not connected a WhatsApp account."
            caption="WhatsApp connections"
          />
        </div>
      </section>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">Members</h2>
            <p className="sa-panel__subtitle">{users.length} user{users.length === 1 ? '' : 's'} in this organization</p>
          </div>
          <Link className="sa-panel__link" href={`/super-admin/users?organization_id=${organization.id}`}>Filter users</Link>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={userColumns}
            rows={users}
            emptyTitle="No users"
            emptyMessage="This organization has no members."
            caption="Organization members"
          />
        </div>
      </section>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">Audit activity</h2>
            <p className="sa-panel__subtitle">Recorded Super Admin access for this organization</p>
          </div>
          <Link className="sa-panel__link" href={`/super-admin/audit-logs?organization_id=${organization.id}`}>Open audit logs</Link>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          {recent_activity.length ? (
            <div className="sa-list">
              {recent_activity.map((log) => (
                <div className="sa-list__item" key={log.id}>
                  <div className="sa-list__main">
                    <strong>{humanize(log.action)}</strong>
                    <span>{log.actor?.name || 'Unknown actor'} · {log.reason || 'No reason recorded'}</span>
                  </div>
                  <span className="sa-list__meta">{relativeTime(log.created_at)}</span>
                </div>
              ))}
            </div>
          ) : <div className="sa-empty-note">No audited access yet.</div>}
        </div>
      </section>
    </div>
  )
}
