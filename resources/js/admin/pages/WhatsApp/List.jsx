import { Link, useForm, usePage } from '@inertiajs/react'
import { MessageCircle,  ShieldAlert } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, formatNumber, humanize, relativeTime } from '../../utils/format.js'

export default function WhatsAppList({ listing, filters }) {
  const { accounts, totals = {}, statuses = [], organizations = [] } = listing ?? {}
  const { organizationContext } = usePage().props
  const { filters: values, setFilter, apply } = useAdminFilters(filters)
  const selectedOrganization = organizations.find((org) => String(org.id) === String(values.organization_id))
  const verification = useForm({})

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
    {
      key: 'connected_at',
      header: 'Connection',
      render: (row) => (
        <div className="sa-entity__body">
          <strong>{row.is_connected ? 'Connected' : 'Not connected'}</strong>
          <span>Registered {row.registered_at ? formatDate(row.registered_at, { withTime: true }) : '—'}</span>
        </div>
      ),
    },
    {
      key: 'error',
      header: 'Registration error',
      render: (row) => row.has_error ? (
        <span className="sa-stack-inline">
          <ShieldAlert size={14} aria-hidden="true" color="var(--accent-amber)" />
          <span className="sa-muted">Registration needs attention</span>
        </span>
      ) : <span className="sa-muted">None</span>,
    },
    { key: 'updated_at', header: 'Updated', render: (row) => relativeTime(row.updated_at) },
    { key: 'verify', header: 'Connectivity', render: (row) =>
      <button type="button" className="sa-button sa-button--ghost" disabled={verification.processing}
        onClick={() => verification.post(`/super-admin/organizations/${row.organization_id}/whatsapp/${row.id}/verify`, { preserveScroll: true })}>
        Verify with Meta
      </button> },
  ]

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Total accounts" value={formatNumber(totals.total)} icon={MessageCircle} tone="info" />
        <StatCard label="Connected" value={formatNumber(totals.connected)} icon={MessageCircle} tone="good" />
        <StatCard label="With errors" value={formatNumber(totals.errors)} icon={ShieldAlert} tone={totals.errors > 0 ? 'warning' : 'neutral'} />
      </div>

      <section className="sa-panel">
        <div className="sa-filters">
          {!organizationContext && <label className="sa-field">
            <span className="sa-field__label">Organization</span>
            <input
              className="sa-input"
              type="number" min="1" placeholder="Organization ID"
              value={values.organization_id || ''}
              onChange={(event) => setFilter('organization_id', event.target.value, { debounce: 300 })}
            />
          </label>}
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
              onClick={() => apply({ status: undefined, organization_id: undefined, page: undefined })}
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
            Verification checks the saved credentials with Meta.
          </p>
        </div>
        {verification.errors.verification && <p className="sa-panel__body" role="alert">{verification.errors.verification}</p>}

        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={columns}
            rows={accounts?.data || []}
            loading={!listing}
            emptyTitle="No WhatsApp accounts found"
            emptyMessage="Review the selected status, or organization filter."
            caption="WhatsApp accounts"
          />
        </div>

        <Pagination
          paginator={accounts}
          onPage={(page) => apply({ page })}
            label="accounts"
        />
      </section>
    </div>
  )
}
