import { Link, router } from '@inertiajs/react'
import { Search, ShieldCheck, UserRound, Users } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function UsersIndex({ users, filters, summary = {}, roles = [], organizations = [] }) {
  const { filters: values, setFilter, apply } = useAdminFilters(filters)
  const selectedOrganization = organizations.find((org) => String(org.id) === String(values.organization_id))

  const columns = [
    {
      key: 'name',
      header: 'User',
      render: (row) => (
        <div className="sa-entity">
          <span className="sa-entity__avatar" aria-hidden="true">{String(row.name || '?').charAt(0).toUpperCase()}</span>
          <span className="sa-entity__body">
            <Link className="sa-strong" href={`/super-admin/users/${row.id}`}>{row.name}</Link>
            <span>{row.email}</span>
          </span>
        </div>
      ),
    },
    {
      key: 'organization',
      header: 'Organization',
      render: (row) => row.organization_id ? (
        <Link href={`/super-admin/organizations/${row.organization_id}`}>{row.organization_name}</Link>
      ) : (
        <span className="sa-stack-inline">
          <StatusBadge status="neutral" label={row.is_super_admin ? 'Platform' : 'Unassigned'} />
        </span>
      ),
    },
    {
      key: 'role',
      header: 'Role',
      render: (row) => (
        <span className="sa-stack-inline">
          <StatusBadge
            status={row.is_owner ? 'owner' : row.role_slug}
            label={row.role_label || humanize(row.role_slug)}
          />
          {row.is_super_admin ? <span className="sa-tag"><ShieldCheck size={11} aria-hidden="true" /> Platform</span> : null}
        </span>
      ),
    },
    {
      key: 'modules',
      header: 'Module access',
      render: (row) => (
        <span className="sa-tag-list">
          {(row.module_access || []).slice(0, 4).map((module) => <span className="sa-tag" key={module}>{humanize(module)}</span>)}
          {(row.module_access || []).length > 4 ? <span className="sa-tag">+{(row.module_access || []).length - 4}</span> : null}
          {!(row.module_access || []).length ? <span className="sa-muted">—</span> : null}
        </span>
      ),
    },
    { key: 'status', header: 'Status', render: (row) => <StatusBadge status={row.is_active ? 'active' : 'inactive'} /> },
    { key: 'created_at', header: 'Created', render: (row) => formatDate(row.created_at) },
    { key: 'last_seen_at', header: 'Last seen', render: (row) => row.last_seen_at ? relativeTime(row.last_seen_at) : '—' },
  ]

  return (
    <div className="sa-stack">
      <div><Link className="sa-button sa-button--primary" href="/super-admin/users/create">Create user</Link></div>
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Total users" value={summary ? formatNumber(summary.total) : '?'} icon={Users} tone="info" />
        <StatCard label="Active" value={summary ? formatNumber(summary.active) : '?'} icon={UserRound} tone="good" />
        <StatCard label="Inactive" value={summary ? formatNumber(summary.inactive) : '?'} icon={UserRound} tone="warning" />
        <StatCard label="Super admins" value={summary ? formatNumber(summary.super_admins) : '?'} icon={ShieldCheck} tone="purple" />
      </div>

      <section className="sa-panel">
        <div className="sa-filters" role="search">
          <label className="sa-field sa-field--grow">
            <span className="sa-field__label">Search users</span>
            <span className="sa-search">
              <Search size={15} aria-hidden="true" />
              <input
                className="sa-input"
                type="search"
                placeholder="Name or email"
                value={values.search || ''}
                onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })}
              />
            </span>
          </label>
          <label className="sa-field">
            <span className="sa-field__label">Organization</span>
            <input className="sa-input" type="number" min="1" placeholder="Organization ID"
              value={values.organization_id || ''}
              onChange={(event) => setFilter('organization_id', event.target.value, { debounce: 300 })} />
          </label>
          <label className="sa-field">
            <span className="sa-field__label">Role</span>
            <select
              className="sa-select"
              value={values.role || ''}
              onChange={(event) => setFilter('role', event.target.value)}
            >
              <option value="">All roles</option>
              {roles.map((role) => (
                <option key={role.id} value={role.slug}>{role.name}</option>
              ))}
            </select>
          </label>
          <label className="sa-field">
            <span className="sa-field__label">Status</span>
            <select
              className="sa-select"
              value={values.status || ''}
              onChange={(event) => setFilter('status', event.target.value)}
            >
              <option value="">All statuses</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </label>
          <div className="sa-filter-actions">
            <button
              type="button"
              className="sa-button sa-button--ghost"
              onClick={() => apply({ search: undefined, organization_id: undefined, role: undefined, status: undefined, page: undefined })}
            >
              Reset
            </button>
          </div>
        </div>

        {selectedOrganization ? (
          <div className="sa-panel__body" style={{ paddingBottom: 0 }}>
            <span className="sa-chip">
              Organization: <strong>{selectedOrganization.name}</strong>
            </span>
          </div>
        ) : null}

        <DataTable
          columns={columns}
          rows={users?.data || []}
          loading={!users}
          onRowClick={(row) => router.visit(`/super-admin/users/${row.id}`)}
          emptyTitle="No users found"
          emptyMessage="Try a different search, role, status, or organization."
          caption="Platform users"
        />

        {users ? <Pagination paginator={users} onPage={(page) => apply({ page })} label="users" /> : null}
      </section>
    </div>
  )
}
