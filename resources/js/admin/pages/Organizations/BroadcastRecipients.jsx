import { Link } from '@inertiajs/react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatDate, formatNumber, humanize } from '../../utils/format.js'

const columns = [
  { key: 'id', header: 'Recipient ID' },
  { key: 'contact_id', header: 'Contact ID' },
  { key: 'status', header: 'Delivery', render: (row) => <StatusBadge status={row.status} /> },
  { key: 'sent_at', header: 'Sent at', render: (row) => formatDate(row.sent_at, { withTime: true }) },
]

export default function BroadcastRecipients({ organizationContext, broadcast, recipients, totals, status }) {
  const { filters, setFilter, apply } = useAdminFilters({ status })
  return <section className="sa-panel">
    <header className="sa-panel__header"><h2 className="sa-panel__title">{broadcast.name} recipients</h2>
      <Link className="sa-panel__link" href={`/super-admin/organizations/${organizationContext.id}/directory/broadcasts`}>Back to broadcasts</Link>
    </header>
    <div className="sa-panel__body sa-stack-inline">
      <label>Delivery status <select className="sa-select" value={filters.status || ''}
        onChange={(event) => setFilter('status', event.target.value)}>
        <option value="">All statuses</option>
        {Object.entries(totals).map(([key, total]) => <option value={key} key={key}>{humanize(key)} ({formatNumber(total)})</option>)}
      </select></label>
    </div>
    <DataTable columns={columns} rows={recipients.data} caption="Broadcast recipients" emptyTitle="No recipients match" />
    <Pagination paginator={recipients} onPage={(page) => apply({ page })} label="recipients" />
  </section>
}
