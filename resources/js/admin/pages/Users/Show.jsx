import { Link } from '@inertiajs/react'
import { ArrowLeft, MessagesSquare, ShieldCheck, UserRound, UsersRound } from 'lucide-react'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function UserShow({ user, organization, organization_stats, recent_activity = [] }) {
  return (
    <div className="sa-stack">
      <div>
        <Link className="sa-panel__link" href="/super-admin/users">
          <ArrowLeft size={14} aria-hidden="true" style={{ marginRight: 4, verticalAlign: 'middle' }} />
          Back to users
        </Link>
      </div>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">{user.name}</h2>
            <p className="sa-panel__subtitle">Selected user · {user.email}</p>
          </div>
          <div className="sa-stack-inline">
            <StatusBadge status={user.is_active ? 'active' : 'inactive'} />
            {user.is_super_admin ? <span className="sa-chip sa-chip--shield"><ShieldCheck size={13} aria-hidden="true" /> Super Admin</span> : null}
            {user.is_owner ? <span className="sa-tag">Owner</span> : null}
          </div>
        </div>
        <div className="sa-panel__body">
          <div className="sa-kv">
            <div className="sa-kv__item">
              <span className="sa-kv__label">User ID</span>
              <span className="sa-kv__value">#{user.id}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Role</span>
              <span className="sa-kv__value">{user.role_name || humanize(user.role)}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Organization</span>
              <span className="sa-kv__value">
                {organization
                  ? <Link href={`/super-admin/organizations/${organization.id}`}>{organization.name}</Link>
                  : (user.is_super_admin ? 'Platform (no tenant)' : 'Unassigned')}
              </span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Email verified</span>
              <span className="sa-kv__value">{user.email_verified_at ? formatDate(user.email_verified_at, { withTime: true }) : 'Not verified'}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Created</span>
              <span className="sa-kv__value">{formatDate(user.created_at, { withTime: true })}</span>
            </div>
            <div className="sa-kv__item">
              <span className="sa-kv__label">Last seen</span>
              <span className="sa-kv__value">{user.last_seen_at ? relativeTime(user.last_seen_at) : '—'}</span>
            </div>
          </div>
        </div>
      </section>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">View permissions</h2>
            <p className="sa-panel__subtitle">Module-level view access only. This phase does not grant create, edit, or delete permissions.</p>
          </div>
        </div>
        <div className="sa-panel__body">
          {user.module_access?.length ? (
            <div className="sa-tag-list">
              {user.module_access.map((module) => <span className="sa-tag" key={module}>{humanize(module)}</span>)}
            </div>
          ) : <span className="sa-muted">No module access.</span>}
        </div>
      </section>

      {organization && organization_stats ? (
        <>
          <div className="sa-grid sa-grid--stats">
            <StatCard label="Organization users" value={formatNumber(organization_stats.users)} icon={UsersRound} tone="purple" />
            <StatCard label="Messages" value={formatNumber(organization_stats.messages)} icon={MessagesSquare} tone="good" />
            <StatCard label="Conversations" value={formatNumber(organization_stats.conversations)} hint={`${formatNumber(organization_stats.open_conversations)} open`} icon={UserRound} tone="info" />
          </div>

          <section className="sa-panel">
            <div className="sa-panel__header">
              <div>
                <h2 className="sa-panel__title">Recent audited access</h2>
                <p className="sa-panel__subtitle">Super Admin activity recorded for this organization</p>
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
                        <span>{log.actor?.name || 'Unknown actor'}</span>
                      </div>
                      <span className="sa-list__meta">{relativeTime(log.created_at)}</span>
                    </div>
                  ))}
                </div>
              ) : <div className="sa-empty-note">No audited access yet.</div>}
            </div>
          </section>
        </>
      ) : null}
    </div>
  )
}
