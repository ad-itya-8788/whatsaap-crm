import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import ConfirmDialog from '../components/ConfirmDialog.jsx'
import DataTable from '../components/DataTable.jsx'
import { useAdminFilters } from '../hooks/useAdminFilters.js'
import { formatDate, humanize } from '../utils/format.js'

const actions = { 'api-keys': 'Revoke key', 'ai-configurations': 'Disable auto-replies', webhooks: 'Disable endpoint' }
const names = { 'api-keys': 'API keys', 'api-requests': 'API reports', 'ai-configurations': 'AI configurations', 'failed-messages': 'Failed messages' }
const emptyTitles = { messages: 'No messages recorded yet', 'failed-messages': 'No failed messages found', 'api-requests': 'No API requests recorded yet', 'webhook-events': 'No webhook events received yet' }

function canDisable(resource, row) {
  if (resource === 'api-keys') return row.revoked_at == null
  return Boolean(Number(resource === 'ai-configurations' ? row.auto_reply_enabled : row.is_active))
}

export function operationsTitle(resource) {
  return names[resource] || humanize(resource)
}

function display(key, value) {
  if (value == null) return '—'
  if (key === 'is_active' || key === 'auto_reply_enabled') return Number(value) ? 'Enabled' : 'Disabled'
  if (key.endsWith('_at')) return formatDate(value, { withTime: true })
  return String(value)
}

export default function Operations({ resource, report, statuses, columns, records, filters: initialFilters, organizationContext }) {
  const { filters, setFilter } = useAdminFilters(initialFilters)
  const [target, setTarget] = useState(null)
  const [details, setDetails] = useState(null)
  const form = useForm({})
  const action = actions[resource]
  const exportQuery = new URLSearchParams(Object.entries(initialFilters).filter(([, value]) => value != null && value !== ''))
  exportQuery.set('export', '1')
  exportQuery.set('format', 'xlsx')
  const table = [
    { key: 'organization', header: 'Organization', render: (row) =>
      <Link href={`/super-admin/organizations/${row.organization_id}`}>{row.organization}</Link> },
    { key: 'id', header: 'ID' },
    ...columns.map((key) => ({ key, header: humanize(key), render: (row) => display(key, row[key]) })),
    ...(resource === 'api-requests' ? [{ key: 'details', header: 'Details', render: (row) =>
      <button className="sa-button sa-button--ghost" type="button" onClick={() => setDetails(row)}>View details</button> }] : []),
    ...(action ? [{ key: 'action', header: 'Action', render: (row) =>
      canDisable(resource, row)
        ? <button type="button" className="sa-button sa-button--ghost" onClick={() => setTarget(row)}>{action}</button>
        : '—' }] : []),
  ]

  return <section className="sa-panel">
    <header className="sa-panel__header">
      <h2 className="sa-panel__title">{operationsTitle(resource)}</h2>
      <div className="sa-stack-inline">
        {report && <a className="sa-button sa-button--ghost" href={`?${exportQuery}`}>Export Excel</a>}
        <button className="sa-button sa-button--ghost" type="button" onClick={() => router.reload()}>Refresh</button>
      </div>
    </header>
    <div className="sa-panel__body sa-stack-inline">
      {!organizationContext && <label>Organization ID <input className="sa-input" type="number" min="1" value={filters.organization_id ?? ''}
        onChange={(event) => setFilter('organization_id', event.target.value, { debounce: 350 })} /></label>}
      {report && [['from', 'From'], ['to', 'Through']].map(([key, label]) => <label className="sa-field" key={key}>
        <span className="sa-field__label">{label}</span>
        <input className="sa-input" type="date" value={filters[key] ?? ''} onChange={(event) => setFilter(key, event.target.value)} />
      </label>)}
      {statuses.length > 0 && <label className="sa-field"><span className="sa-field__label">Status</span>
        <select className="sa-select" value={filters.status ?? ''} onChange={(event) => setFilter('status', event.target.value)}>
          <option value="">All statuses</option>
          {statuses.map((value) => <option key={value} value={value}>{humanize(value)}</option>)}
        </select>
      </label>}
    </div>
    <div className="sa-panel__body sa-panel__body--flush">
      <DataTable columns={table} rows={records.data} caption={operationsTitle(resource)}
        emptyTitle={emptyTitles[resource] ?? `No ${operationsTitle(resource).toLowerCase()} recorded`}
        emptyMessage="There are no records in the selected scope and date range." />
    </div>
    {(records.prev_page_url || records.next_page_url) && <nav className="sa-panel__body sa-stack-inline" aria-label="Results pages">
      {records.prev_page_url && <Link className="sa-button sa-button--ghost" href={records.prev_page_url}>Previous</Link>}
      {records.next_page_url && <Link className="sa-button sa-button--ghost" href={records.next_page_url}>Next</Link>}
    </nav>}
    {details && <section className="sa-panel__body">
      <header className="sa-stack-inline"><h3>API request #{details.id}</h3>
        <button type="button" className="sa-button sa-button--ghost" onClick={() => setDetails(null)}>Close details</button></header>
      <dl className="sa-kv">{columns.map((key) => <div className="sa-kv__item" key={key}>
        <dt className="sa-kv__label">{humanize(key)}</dt><dd className="sa-kv__value">{display(key, details[key])}</dd>
      </div>)}</dl>
    </section>}
    {target && <ConfirmDialog open title={action} message={`${action} for record #${target.id} in ${target.organization}?`}
      busy={form.processing} onCancel={() => setTarget(null)} onConfirm={() => {
        form.patch(`/super-admin/organizations/${target.organization_id}/operations/${resource}/${target.id}/disable`, {
          preserveScroll: true, onSuccess: () => setTarget(null),
        })
      }} />}
  </section>
}
