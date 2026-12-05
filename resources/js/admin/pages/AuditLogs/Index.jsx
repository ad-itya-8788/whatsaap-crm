import { Link } from '@inertiajs/react'
import { Search } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, humanize, relativeTime } from '../../utils/format.js'

export default function AuditLogsIndex({ logs, filters, actions = [], organizations = [] }) {
  const { filters: values, setFilter, apply } = useAdminFilters(filters)
  const selectedOrganization = organizations.find((org) => String(org.id) === String(values.organization_id))

  const columns = [
    {
      key: 'created_at',
      header: 'When',
      render: (row) => (
        <div className="sa-entity__body">
          <strong>{relativeTime(row.created_at)}</strong>
          <span>{formatDate(row.created_at, { withTime: true })}</span>
        </div>
      ),
    },
    {
      key: 'actor',
      header: 'Actor',
      render: (row) => row.actor ? (
        <div className="sa-entity__body">
          <strong>{row.actor.name}</strong>
          <span>{row.actor.email}</span>
        </div>
      ) : <span className="sa-muted">System / deleted</span>,
    },
    { key: 'action', header: 'Action', render: (row) => <span className="sa-strong">{humanize(row.action)}</span> },
    {
      key: 'organization',
      header: 'Organization',
      render: (row) => row.organization ? (
        <Link href={`/super-admin/organizations/${row.organization.id}`}>{row.organization.name}</Link>
      ) : <span className="sa-muted">—</span>,
    },
    {
      key: 'target',
      header: 'Target',
      render: (row) => row.target_type
        ? <span className="sa-mono">{row.target_type}{row.target_id ? ` #${row.target_id}` : ''}</span>
        : <span className="sa-muted">—</span>,
    },
    {
      key: 'reason',
      header: 'Reason',
      render: (row) => row.reason ? <span className="sa-muted">{row.reason}</span> : <span className="sa-muted">—</span>,
    },
    { key: 'ip_address', header: 'IP', render: (row) => <span className="sa-mono sa-muted">{row.ip_address || '—'}</span> },
  ]

  return (
    <section className="sa-panel">
      <div className="sa-filters" role="search">
        <label className="sa-field sa-field--grow">
          <span className="sa-field__label">Search logs</span>
          <span className="sa-search">
            <Search size={15} aria-hidden="true" />
            <input
              className="sa-input"
              type="search"
              placeholder="Action, actor, organization, or reason"
              value={values.search || ''}
              onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })}
            />
          </span>
        </label>
        <label className="sa-field">
          <span className="sa-field__label">Action</span>
          <select className="sa-select" value={values.action || ''} onChange={(event) => setFilter('action', event.target.value)}>
            <option value="">All actions</option>
            {actions.map((action) => <option key={action} value={action}>{humanize(action)}</option>)}
          </select>
        </label>
        <label className="sa-field">
          <span className="sa-field__label">Organization</span>
          <select className="sa-select" value={values.organization_id || ''} onChange={(event) => setFilter('organization_id', event.target.value)}>
            <option value="">All organizations</option>
            {organizations.map((org) => <option key={org.id} value={org.id}>{org.name}</option>)}
          </select>
        </label>
        <label className="sa-field">
          <span className="sa-field__label">From</span>
          <input className="sa-input" type="date" value={values.from || ''} onChange={(event) => setFilter('from', event.target.value)} />
        </label>
        <label className="sa-field">
          <span className="sa-field__label">To</span>
          <input className="sa-input" type="date" value={values.to || ''} onChange={(event) => setFilter('to', event.target.value)} />
        </label>
        <div className="sa-filter-actions">
          <button
            type="button"
            className="sa-button sa-button--ghost"
            onClick={() => apply({ search: undefined, action: undefined, organization_id: undefined, from: undefined, to: undefined, page: undefined })}
          >
            Reset
          </button>
        </div>
      </div>

      <div className="sa-panel__body" style={{ paddingBottom: 0 }}>
        <p className="sa-muted" style={{ margin: 0, fontSize: 12 }}>
          Passwords, tokens, API keys, and secrets are never written to audit metadata.
        </p>
        {selectedOrganization ? (
          <p style={{ margin: '8px 0 0' }}>
            <span className="sa-chip">Organization: <strong>{selectedOrganization.name}</strong></span>
          </p>
        ) : null}
      </div>

      <div className="sa-panel__body sa-panel__body--flush">
        <DataTable
          columns={columns}
          rows={logs.data || []}
          emptyTitle="No audit logs found"
          emptyMessage="Try a different search, action, organization, or date range."
          caption="Audit logs"
        />
      </div>

      <Pagination paginator={logs} onPage={(page) => apply({ page })} label="log entries" />
    </section>
  )
}
