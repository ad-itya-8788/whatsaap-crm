import { useState } from 'react'
import AdminForm from '../../components/AdminForm.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import { Link, useForm } from '@inertiajs/react'
import { ArrowLeft, MessagesSquare, ShieldCheck, UserRound, UsersRound } from 'lucide-react'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function UserShow({ user, organization, organization_stats, roles = [], canRevokeSessions, organizationContext }) {
  const [confirm, setConfirm] = useState(false)
  const [confirmRevoke, setConfirmRevoke] = useState(false)
  const form = useForm({ name: user.name, email: user.email, role_id: user.role_id ?? '', is_active: user.is_active })
  const revoke = useForm({})
  const reset = useForm({})
  const url = `/super-admin/users/${user.id}`
  const save = () => form.put(url, { onFinish: () => setConfirm(false) })
  return (
    <div className="sa-stack">
      <div>
        <Link className="sa-panel__link" href={organizationContext ? `/super-admin/organizations/${organizationContext.id}/users` : '/super-admin/users'}>
          <ArrowLeft size={14} aria-hidden="true" style={{ marginRight: 4, verticalAlign: 'middle' }} />
          Back to users
        </Link>
      </div>

      {roles.length > 0 && <AdminForm title="Manage member" form={form}
        onSubmit={() => user.is_active && !form.data.is_active ? setConfirm(true) : save()}
        fields={[
          { name: 'name', label: 'Name', required: true, maxLength: 120 },
          { name: 'email', label: 'Email address', type: 'email', required: true, maxLength: 255 },
          { name: 'role_id', label: 'Role', options: [{ value: '', label: 'Select?' }, ...roles.map((role) => ({ value: role.id, label: role.name }))], required: true },
          { name: 'is_active', label: 'Active', type: 'checkbox' },
        ]} />}
      <ConfirmDialog open={confirm} title="Deactivate user?" message="The user will be signed out and lose access until reactivated."
        busy={form.processing} onCancel={() => setConfirm(false)} onConfirm={save} />
      {canRevokeSessions && <div>
        <button className="sa-button sa-button--ghost" type="button" onClick={() => setConfirmRevoke(true)}>Revoke sessions</button>
        <ConfirmDialog open={confirmRevoke} title="Revoke user sessions?" message="This signs the user out and revokes their personal access tokens."
          busy={revoke.processing} onCancel={() => setConfirmRevoke(false)}
          onConfirm={() => revoke.post(`${url}/revoke-sessions`, { onSuccess: () => setConfirmRevoke(false) })} />
      </div>}
      {user.is_active && !user.is_super_admin && <div>
        <button className="sa-button sa-button--ghost" disabled={reset.processing} onClick={() => reset.post(`${url}/password-reset`)}>Send password reset email</button>
        {reset.errors.reset && <p role="alert">{reset.errors.reset}</p>}
      </div>}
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
            <p className="sa-panel__subtitle">Modules this user can open under their current role and organization entitlements.</p>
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
        </>
      ) : null}
    </div>
  )
}
