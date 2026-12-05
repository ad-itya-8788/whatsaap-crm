import { Link } from '@inertiajs/react'
import { MessageCircle, Search, ShieldAlert } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function WhatsAppList({ accounts, filters, totals = {}, statuses = [], organizations = [], mode = 'accounts' }) {
  const { filters: values, setFilter, apply } = useAdminFilters(filters)
  const selectedOrganization = organizations.find((org) => String(org.id) === String(values.organization_id))
  const isNumbers = mode === 'numbers'

  const columns = [
    {
      key: 'organization',
      header: 'Organization',
      render: (row) => row.organization_id ? (
        <div className="sa-entity__body">
          <Link className="sa-strong" href={`/super-admin/organizations/${row.organization_id}`}>{row.organization_name}</Link>
          <span>{row.owner_email || row.owner_name || `Owner #${row.owner_id}`}</span>
        </div>
      ) : (
        <div className="sa-entity__body">
          <strong>{row.owner_name || `Owner #${row.owner_id}`}</strong>
          <span>{row.owner_email || 'No organization record'}</span>
        </div>
      ),
    },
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
    ...(isNumbers ? [] : [{
      key: 'connected_at',
      header: 'Connection',
      render: (row) => (
        <div className="sa-entity__body">
          <strong>{row.is_connected ? 'Connected' : 'Not connected'}</strong>
          <span>Registered {row.registered_at ? formatDate(row.registered_at, { withTime: true }) : '—'}</span>
        </div>
      ),
    }]),
    {
      key: 'error',
      header: 'Registration error',
      render: (row) => row.has_error ? (
        <span className="sa-stack-inline" title={row.last_registration_error}>
          <ShieldAlert size={14} aria-hidden="true" color="var(--accent-amber)" />
          <span className="sa-muted">{String(row.last_registration_error || '').slice(0, 42)}{String(row.last_registration_error || '').length > 42 ? '…' : ''}</span>
        </span>
      ) : <span className="sa-muted">None</span>,
    },
    { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
  ]

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Total accounts" value={formatNumber(totals.total)} icon={MessageCircle} tone="info" />
        <StatCard label="Connected" value={formatNumber(totals.connected)} icon={MessageCircle} tone="good" />
        <StatCard label="With errors" value={formatNumber(totals.errors)} icon={ShieldAlert} tone={totals.errors > 0 ? 'warning' : 'neutral'} />
      </div>

      <section className="sa-panel">
        <div className="sa-filters" role="search">
          <label className="sa-field sa-field--grow">
            <span className="sa-field__label">Search {isNumbers ? 'numbers' : 'accounts'}</span>
            <span className="sa-search">
              <Search size={15} aria-hidden="true" />
              <input
                className="sa-input"
                type="search"
                placeholder="Phone number ID, WABA, organization, or owner"
                value={values.search || ''}
                onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })}
              />
            </span>
          </label>
          <label className="sa-field">
            <span className="sa-field__label">Organization</span>
            <select
              className="sa-select"
              value={values.organization_id || ''}
              onChange={(event) => setFilter('organization_id', event.target.value)}
            >
              <option value="">All organizations</option>
              {organizations.map((org) => <option key={org.id} value={org.id}>{org.name}</option>)}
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
              {statuses.map((status) => <option key={status} value={status}>{humanize(status)}</option>)}
            </select>
          </label>
          <div className="sa-filter-actions">
            <button
              type="button"
              className="sa-button sa-button--ghost"
              onClick={() => apply({ search: undefined, status: undefined, organization_id: undefined, page: undefined })}
            >
              Reset
            </button>
          </div>
        </div>

        {selectedOrganization ? (
          <div className="sa-panel__body" style={{ paddingBottom: 0 }}>
            <span className="sa-chip">Organization: <strong>{selectedOrganization.name}</strong></span>
          </div>
        ) : null}

        <div className="sa-panel__body" style={{ paddingBottom: 0 }}>
          <p className="sa-muted" style={{ margin: 0, fontSize: 12 }}>
            Meta access tokens and verify tokens are masked and never included in this read-only view.
          </p>
        </div>

        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={columns}
            rows={accounts.data || []}
            emptyTitle={isNumbers ? 'No WhatsApp numbers found' : 'No WhatsApp accounts found'}
            emptyMessage="Try a different search, status, or organization filter."
            caption={isNumbers ? 'WhatsApp numbers' : 'WhatsApp accounts'}
          />
        </div>

        <Pagination
          paginator={accounts}
          onPage={(page) => apply({ page })}
          label={isNumbers ? 'numbers' : 'accounts'}
        />
      </section>
    </div>
  )
}
