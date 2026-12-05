import { Link, router } from '@inertiajs/react'
import { Search } from 'lucide-react'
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
            <Link className="sa-strong" href={`/super-admin/organizations/${row.id}`}>{row.name}</Link>
            <span>{row.owner_user?.email || 'No owner email'}</span>
          </span>
        </div>
      ),
    },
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
  ]

  return (
    <section className="sa-panel">
      <div className="sa-filters" role="search">
        <label className="sa-field sa-field--grow">
          <span className="sa-field__label">Search organizations</span>
          <span className="sa-search">
            <Search size={15} aria-hidden="true" />
            <input
              className="sa-input"
              type="search"
              placeholder="Name, owner name, or email"
              value={values.search || ''}
              onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })}
            />
          </span>
        </label>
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
          <button
            type="button"
            className="sa-button sa-button--ghost"
            onClick={() => apply({ search: undefined, status: undefined, page: undefined })}
          >
            Reset
          </button>
        </div>
      </div>

      <DataTable
        columns={columns}
        rows={organizations?.data || []}
        loading={!organizations}
        onRowClick={(row) => router.visit(`/super-admin/organizations/${row.id}`)}
        emptyTitle="No organizations found"
        emptyMessage="Try a different search or status filter."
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
