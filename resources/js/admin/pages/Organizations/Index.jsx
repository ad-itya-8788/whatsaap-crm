import { Link, router } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, formatNumber, humanize } from '../../utils/format.js'

export default function OrganizationsIndex({ organizations, filters, statuses = [] }) {
  const { filters: values, setFilter, apply } = useAdminFilters(filters)

  const columns = [
    {
      key: 'name',
      header: 'Organization',
      render: (row) => (
        <div className="sa-entity">
          <span className="sa-entity__avatar" aria-hidden="true">{String(row.name || '?').charAt(0).toUpperCase()}</span>
          <span className="sa-entity__body">
            <Link className="sa-strong" href={`/super-admin/organizations/${row.id}/overview`}>{row.name}</Link>
          </span>
        </div>
      ),
    },
    { key: 'email', header: 'Email', render: (row) => row.owner_user?.email || '—' },
    {
      key: 'owner',
      header: 'Owner',
      render: (row) => (
        <span className="sa-entity__body">
          <strong>{row.owner_user?.name || '—'}</strong>
          <span>User #{row.owner_user_id}</span>
        </span>
      ),
    },
    { key: 'users', header: 'Users', align: 'right', render: (row) => formatNumber(row.stats?.users) },
    { key: 'messages', header: 'Messages', align: 'right', render: (row) => formatNumber(row.stats?.messages) },
    {
      key: 'whatsapp',
      header: 'WhatsApp',
      render: (row) => (
        <span className="sa-stack-inline">
          <StatusBadge status={row.stats?.whatsapp_connected > 0 ? 'connected' : 'pending'} label={`${formatNumber(row.stats?.whatsapp_connected)} / ${formatNumber(row.stats?.whatsapp_accounts)}`} />
        </span>
      ),
    },
    { key: 'status', header: 'Status', render: (row) => <StatusBadge status={row.status} /> },
    { key: 'created_at', header: 'Created', render: (row) => formatDate(row.created_at) },
    { key: 'actions', header: 'Actions', render: (row) => <div className="sa-stack-inline">
      <Link className="sa-panel__link" href={`/super-admin/organizations/${row.id}/overview`}>Manage organization</Link>
      <Link className="sa-panel__link" href={`/super-admin/organizations/${row.id}/settings`}>Edit</Link>
    </div> },
  ]

  return (
    <section className="sa-panel">
      <div className="sa-filters">
        <label className="sa-field">
          <span className="sa-field__label">Status</span>
          <select
            className="sa-select"
            value={values.status || ''}
            onChange={(event) => setFilter('status', event.target.value)}
          >
            <option value="">All statuses</option>
            {statuses.map((status) => (
              <option key={status} value={status}>{humanize(status)}</option>
            ))}
          </select>
        </label>
        <div className="sa-filter-actions">
          <Link className="sa-button sa-button--primary" href="/super-admin/organizations/create">
            <Plus size={16} aria-hidden="true" /> Create organization
          </Link>
          <button
            type="button"
            className="sa-button sa-button--ghost"
            onClick={() => apply({ status: undefined, from: undefined, to: undefined, page: undefined })}
          >
            Reset
          </button>
        </div>
        {[['from', 'Registered from'], ['to', 'Registered through']].map(([key, label]) =>
          <label className="sa-field" key={key}><span className="sa-field__label">{label}</span>
            <input className="sa-input" type="date" value={values[key] ?? ''}
              onChange={(event) => setFilter(key, event.target.value)} /></label>)}
      </div>

      <DataTable
        columns={columns}
        rows={organizations?.data || []}
        loading={!organizations}
        onRowClick={(row) => router.visit(`/super-admin/organizations/${row.id}/overview`)}
        emptyTitle="No organizations found"
        emptyMessage="Review the selected or status filter."
        caption="Organizations"
      />

      {organizations ? <Pagination
        paginator={organizations}
        onPage={(page) => apply({ page })}
        label="organizations"
      /> : null}
    </section>
  )
}
