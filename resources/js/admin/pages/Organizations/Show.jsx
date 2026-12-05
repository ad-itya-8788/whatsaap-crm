import { useState } from 'react'
import AdminForm from '../../components/AdminForm.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import { Link, useForm } from '@inertiajs/react'
import { ArrowLeft, MessageCircle, MessagesSquare, ShieldCheck, Users, UsersRound } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function OrganizationShow({ organization, details, entitlements }) {
  const { owner, stats = {}, users = [], whatsapp = [], trend = [] } = details ?? {}
  return <OrganizationWorkspace organization={organization} owner={owner} stats={stats} users={users}
    whatsapp={whatsapp} trend={trend} entitlements={entitlements} loading={!details} />
}

function OrganizationWorkspace({ organization, owner, stats, users, whatsapp, trend, entitlements, loading }) {
  const [confirm, setConfirm] = useState(false)
  const form = useForm({ name: organization.name, status: organization.status, suspended_reason: organization.suspended_reason ?? '' })
  const save = () => form.put(`/super-admin/organizations/${organization.id}`, { onFinish: () => setConfirm(false) })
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
      render: (row) => Number(row.has_error)
        ? <span className="sa-muted">Registration needs attention</span>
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

      <div className="sa-stack-inline">
        <Link className="sa-button sa-button--ghost" href={'/super-admin/organizations/' + organization.id + '/directory/contacts'}>Contacts</Link>
        <Link className="sa-button sa-button--ghost" href={'/super-admin/organizations/' + organization.id + '/directory/tags'}>Tags</Link>
        <Link className="sa-button sa-button--ghost" href={'/super-admin/organizations/' + organization.id + '/directory/knowledge'}>Knowledge documents</Link>
        <Link className="sa-button sa-button--ghost" href={'/super-admin/organizations/' + organization.id + '/directory/templates'}>Templates</Link>
        <Link className="sa-button sa-button--ghost" href={'/super-admin/organizations/' + organization.id + '/directory/broadcasts'}>Broadcasts</Link>
      </div>
      <AdminForm title="Organization settings" form={form}
        onSubmit={() => form.data.status === 'suspended' && organization.status !== 'suspended' ? setConfirm(true) : save()}
        fields={[
          { name: 'name', label: 'Name', required: true, maxLength: 120 },
          { name: 'status', label: 'Status', options: [{ value: 'active', label: 'Active' }, { value: 'suspended', label: 'Suspended' }] },
          ...(form.data.status === 'suspended' ? [{ name: 'suspended_reason', label: 'Suspension reason', maxLength: 500 }] : []),
        ]} />
      {entitlements && <PermissionsForm key={organization.id} organization={organization} entitlements={entitlements} />}
      <ConfirmDialog open={confirm} title="Suspend organization?" message="Workspace access will be disabled until you reactivate this organization."
        busy={form.processing} onCancel={() => setConfirm(false)} onConfirm={save} />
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
          <Link className="sa-panel__link" href={`/super-admin/whatsapp/accounts?organization_id=${organization.id}`}>All accounts</Link>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={whatsappColumns}
            rows={whatsapp} loading={loading}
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
            rows={users} loading={loading}
            emptyTitle="No users"
            emptyMessage="This organization has no members."
            caption="Organization members"
          />
        </div>
      </section>
    </div>
  )
}

function PermissionsForm({ organization, entitlements }) {
  const permissions = useForm({ permission_ids: entitlements.selected_permission_ids })
  return (
      <AdminForm title="Workspace permissions" form={permissions} fields={[]}
        onSubmit={() => permissions.put('/super-admin/organizations/' + organization.id + '/entitlements')}>
        <fieldset><legend>Available permissions</legend>
          {entitlements.definitions.map((definition) => (
            <label className="sa-stack-inline" key={definition.id}>
              <input type="checkbox" checked={permissions.data.permission_ids.includes(definition.id)}
                onChange={(event) => permissions.setData('permission_ids', event.target.checked
                  ? [...permissions.data.permission_ids, definition.id]
                  : permissions.data.permission_ids.filter((id) => id !== definition.id))} />
              {definition.label || definition.key}
            </label>
          ))}
        </fieldset>
      </AdminForm>
  )
}
