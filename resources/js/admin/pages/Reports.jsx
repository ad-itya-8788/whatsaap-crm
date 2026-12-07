import { useState } from 'react'
import { Link, router } from '@inertiajs/react'
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import DataTable from '../components/DataTable.jsx'
import Pagination from '../components/Pagination.jsx'
import { formatDate, formatNumber, humanize } from '../utils/format.js'

const columns = [
  { key: 'label', header: 'Metric' },
  { key: 'current', header: 'Current period', render: (item) => formatNumber(item.current) },
  { key: 'previous', header: 'Previous period', render: (item) => formatNumber(item.previous) },
]

export default function Reports({ metrics, filters, organization, organizationContext, records, recordColumns }) {
  const url = organizationContext ? `/super-admin/organizations/${organizationContext.id}/reports` : '/super-admin/reports'
  const [days, setDays] = useState(filters.days)
  const [organizationId, setOrganizationId] = useState(filters.organization_id ?? '')
  const exportParams = new URLSearchParams({ export: 1 })
  if (filters.days) exportParams.set('days', filters.days)
  if (filters.tab) exportParams.set('tab', filters.tab)
  if (filters.organization_id) exportParams.set('organization_id', filters.organization_id)

  return <div className="sa-stack">
    <section className="sa-panel">
      <div className="sa-panel__header">
        <div>
          <h2 className="sa-panel__title">Period comparison</h2>
          <p className="sa-panel__subtitle">{organization || 'All organizations'} · {filters.days ? `Last ${filters.days} days vs. preceding period` : 'All available records'}</p>
        </div>
        <a className="sa-button sa-button--ghost" href={`${url}?${exportParams}`}>Export CSV</a>
      </div>
      <form className="sa-panel__body sa-stack-inline" onSubmit={(event) => {
        event.preventDefault()
        router.get(url, { ...(Number(days) ? { days } : {}), ...(filters.tab ? { tab: filters.tab } : {}), ...(!organizationContext && organizationId ? { organization_id: organizationId } : {}) }, { preserveState: true })
      }}>
        <label>Period <select className="sa-select" value={days} onChange={(event) => setDays(event.target.value)}>
          <option value={0}>All time</option>
          {[7, 30, 90].map((period) => <option key={period} value={period}>Last {period} days</option>)}
        </select></label>
        {!organizationContext && <label>Organization ID <input className="sa-input" type="number" min="1" value={organizationId} onChange={(event) => setOrganizationId(event.target.value)} /></label>}
        <button className="sa-button sa-button--primary" type="submit">Apply filters</button>
      </form>
      <div className="sa-panel__body">
        <div style={{ width: '100%', height: 316 }}>
          <ResponsiveContainer width="100%" height="100%">
            <BarChart data={metrics} layout="vertical" margin={{ right: 18 }}>
              <CartesianGrid strokeDasharray="3 3" />
              <XAxis type="number" allowDecimals={false} />
              <YAxis type="category" dataKey="label" hide />
              <Tooltip />
              <Legend />
              <Bar dataKey="current" name="Current period" fill="#087b50" isAnimationActive={false} />
              {filters.days > 0 && <Bar dataKey="previous" name="Previous period" fill="#8bb9a5" isAnimationActive={false} />}
            </BarChart>
          </ResponsiveContainer>
        </div>
      </div>
      <DataTable columns={filters.days ? columns : columns.slice(0, 2)} rows={metrics} rowKey={(item) => item.label} caption="Report metrics" />
    </section>
    {records && <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title">{humanize(filters.tab)} records</h2></header>
      <DataTable rows={records.data} caption={`${filters.tab} records`} emptyTitle={`No ${filters.tab} recorded yet`}
        emptyMessage="The selected organization and date range returned no records."
        columns={recordColumns.map((key) => ({ key, header: humanize(key), render: (row) =>
          key === 'name' && filters.tab === 'broadcasts' ? <Link href={`/super-admin/organizations/${organizationContext.id}/broadcasts/${row.id}/recipients`}>{row[key]}</Link>
            : key === 'created_at' ? formatDate(row[key], { withTime: true })
              : key === 'sender_type' ? (row[key] === 'customer' ? 'Incoming' : 'Outgoing') : (row[key] ?? '—') }))} />
      <Pagination paginator={records} onPage={(page) => router.reload({ data: { page } })} />
    </section>}
  </div>
}
