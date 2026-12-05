import { Link } from '@inertiajs/react'
import { ChartNoAxesColumn, Search } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'
import StatCard from '../../components/StatCard.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'
import { formatNumber, formatPercent } from '../../utils/format.js'

function QuotaBar({ percent }) {
  if (percent === null || percent === undefined) {
    return <span className="sa-muted">Unlimited</span>
  }
  const tone = percent >= 90 ? ' sa-progress__bar--danger' : percent >= 70 ? ' sa-progress__bar--warning' : ''
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 8, minWidth: 120 }}>
      <div className="sa-progress" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} style={{ flex: 1 }}>
        <div className={`sa-progress__bar${tone}`} style={{ width: `${Math.min(100, percent)}%` }} />
      </div>
      <span className="sa-muted" style={{ fontSize: 11, minWidth: 34, textAlign: 'right' }}>{formatPercent(percent)}</span>
    </div>
  )
}

export default function QuotasIndex({ organizations, filters, summary = {} }) {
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
            <span>{row.owner_user?.email || `Owner #${row.owner_user_id}`}</span>
          </span>
        </div>
      ),
    },
    {
      key: 'message_quota',
      header: 'Limit',
      align: 'right',
      render: (row) => row.message_quota === null ? <span className="sa-muted">Unlimited</span> : formatNumber(row.message_quota),
    },
    { key: 'quota_used', header: 'Used', align: 'right', render: (row) => formatNumber(row.quota_used) },
    {
      key: 'quota_remaining',
      header: 'Remaining',
      align: 'right',
      render: (row) => row.quota_remaining === null ? <span className="sa-muted">—</span> : formatNumber(row.quota_remaining),
    },
    { key: 'quota_percent', header: 'Usage', render: (row) => <QuotaBar percent={row.quota_percent} /> },
  ]

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Organizations with quota" value={formatNumber(summary.organizations_with_quota)} icon={ChartNoAxesColumn} tone="info" />
        <StatCard label="Allocated" value={formatNumber(summary.allocated)} icon={ChartNoAxesColumn} tone="purple" />
        <StatCard label="Used" value={formatNumber(summary.used)} icon={ChartNoAxesColumn} tone="good" />
        <StatCard label="Remaining" value={formatNumber(summary.remaining)} hint={`${formatPercent(summary.percent)} of allocated quota used`} icon={ChartNoAxesColumn} tone={(summary.percent || 0) >= 90 ? 'danger' : 'neutral'} />
      </div>

      <section className="sa-panel">
        <div className="sa-filters" role="search">
          <label className="sa-field sa-field--grow">
            <span className="sa-field__label">Search organizations</span>
            <span className="sa-search">
              <Search size={15} aria-hidden="true" />
              <input
                className="sa-input"
                type="search"
                placeholder="Organization, owner name, or email"
                value={values.search || ''}
                onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })}
              />
            </span>
          </label>
          <label className="sa-field">
            <span className="sa-field__label">Quota type</span>
            <select className="sa-select" value={values.quota || ''} onChange={(event) => setFilter('quota', event.target.value)}>
              <option value="">All organizations</option>
              <option value="limited">With limit</option>
              <option value="unlimited">Unlimited</option>
            </select>
          </label>
          <div className="sa-filter-actions">
            <button type="button" className="sa-button sa-button--ghost" onClick={() => apply({ search: undefined, quota: undefined, page: undefined })}>Reset</button>
          </div>
        </div>

        <div className="sa-panel__body" style={{ paddingBottom: 0 }}>
          <p className="sa-muted" style={{ margin: 0, fontSize: 12 }}>
            Quotas are read-only in this phase. Values reflect the stored allocation and lifetime message usage per organization.
          </p>
        </div>

        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={columns}
            rows={organizations.data || []}
            emptyTitle="No organizations found"
            emptyMessage="Try a different search or quota filter."
            caption="Organization quotas"
          />
        </div>

        <Pagination paginator={organizations} onPage={(page) => apply({ page })} label="organizations" />
      </section>
    </div>
  )
}
