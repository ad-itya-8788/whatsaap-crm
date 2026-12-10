import { useCallback, useEffect, useMemo, useState } from 'react'
import TemplateSendDetails from '../components/chat/TemplateSendDetails.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { Link } from '@inertiajs/react'
import {
  Bar,
  Area,
  ComposedChart,
  CartesianGrid,
  Cell,
  Legend,
  Line,
  Pie,
  PieChart,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import api, { getCachedApiResponse } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import PageHeader from '../components/common/PageHeader.jsx'
import { errorMessage, relativeTime } from '../lib/utils.js'

const PRESETS = [
  { key: 'today', label: 'Today' },
  { key: 'yesterday', label: 'Yesterday' },
  { key: 'last7', label: 'Last 7 Days' },
  { key: 'last30', label: 'Last 30 Days' },
  { key: 'month', label: 'This Month' },
  { key: 'custom', label: 'Custom Date Range' },
]

const STATUS_META = [
  { key: 'sent', label: 'Sent', icon: 'send', color: 'var(--accent-blue)' },
  { key: 'delivered', label: 'Delivered', icon: 'checkCircle', color: 'var(--accent-green)' },
  { key: 'read', label: 'Read', icon: 'checks', color: 'var(--accent-purple)' },
  { key: 'failed', label: 'Failed', icon: 'alertCircle', color: 'var(--accent-red)' },
  { key: 'pending', label: 'Pending', icon: 'clock', color: 'var(--accent-amber)' },
]

const ACTIVITY_ICONS = {
  sent: 'send',
  delivered: 'checkCircle',
  read: 'checks',
  failed: 'alertCircle',
}

export function localDate(date) {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

export function presetRange(preset, today = new Date()) {
  const end = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  let start = new Date(end)

  switch (preset) {
    case 'today':
      break
    case 'yesterday':
      start.setDate(start.getDate() - 1)
      end.setDate(end.getDate() - 1)
      break
    case 'last7':
      start.setDate(start.getDate() - 6)
      break
    case 'month':
      start = new Date(end.getFullYear(), end.getMonth(), 1)
      break
    case 'custom':
      return { from: '', to: '' }
    case 'last30':
    default:
      start.setDate(start.getDate() - 29)
      break
  }

  return { from: localDate(start), to: localDate(end) }
}

export function toNumber(value) {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : 0
}

export function formatCount(value) {
  return new Intl.NumberFormat().format(toNumber(value))
}

export function formatRate(value) {
  if (value === null || value === undefined || value === '') return '—'
  return `${toNumber(value).toFixed(1)}%`
}

export function comparisonLabel(comparison) {
  if (!comparison || comparison.percent === null || comparison.percent === undefined) return null
  if (!comparison.direction) return null

  return {
    direction: comparison.direction,
    label: `${Math.abs(toNumber(comparison.percent)).toFixed(1)}%`,
  }
}

function unwrap(payload) {
  let value = payload
  while (
    value &&
    typeof value === 'object' &&
    !Array.isArray(value) &&
    value.data &&
    typeof value.data === 'object' &&
    !Array.isArray(value.data)
  ) {
    value = value.data
  }
  return value
}

function initials(name) {
  return String(name || '?')
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join('')
}

function countLoader(tone) {
  return (
    <span className={`count-dots tone-${tone}`} role="status" aria-label="Loading count">
      <span /><span /><span />
    </span>
  )
}

function SummaryCard({ card, comparison, loading = false, error = false }) {
  const delta = comparisonLabel(comparison)

  return (
    <article className={`rp-summary-card rp-tone-${card.tone}`}>
      <div className="rp-summary-top">
        <span className="rp-summary-icon"><Icon name={card.icon} size={17} /></span>
        <span className="rp-summary-label">{card.label}</span>
      </div>
      <div className="rp-summary-value">
        <span className="count-value">{loading ? countLoader(card.tone) : error ? '—' : card.value == null ? '—' : formatCount(card.value)}</span>
      </div>
      <div className="rp-summary-foot">
        <span>{loading ? 'Loading report data…' : card.description}</span>
        {delta && (
          <span className={`rp-delta rp-delta-${delta.direction}`}>
            <Icon name={delta.direction === 'down' ? 'trendingDown' : delta.direction === 'up' ? 'trendingUp' : 'clock'} size={12} />
            {delta.label}
          </span>
        )}
      </div>
    </article>
  )
}

function ReportsSkeleton() {
  return (
    <div className="rp-chart-grid">
      {['Daily trend', 'Delivery status'].map((title) => (
        <section className="card rp-panel" key={title}>
          <header className="panel-header">
            <div className="rp-panel-heading">
              <span className="rp-panel-icon"><Icon name="chart" size={16} /></span>
              <div><h2>{title}</h2><p>Loading report data</p></div>
            </div>
          </header>
          <div className="rp-chart-body">
            <div className="loading-state loading-state--compact rp-report-loading-chart" role="status" aria-label={`Loading ${title.toLowerCase()}`}>
              <span className="loading-state__ring" aria-hidden="true" />
              <span className="loading-state__title">Loading Report Data</span>
            </div>
          </div>
        </section>
      ))}
    </div>
  )
}

function PerformanceCard({ icon, label, rate, count, countLabel, detail, tone, loading = false, error = false }) {
  const numericRate = rate === null || rate === undefined ? 0 : Math.min(100, Math.max(0, toNumber(rate)))

  return (
    <article className="rp-performance-card">
      <span className={`rp-performance-icon rp-tone-${tone}`}><Icon name={icon} size={18} /></span>
      <div className="rp-performance-copy">
        <div className="rp-performance-head">
          <div>
            <h3>{label}</h3>
            <p><span className="count-value">{loading ? countLoader(tone) : error ? '—' : formatCount(count)}</span> {countLabel}</p>
          </div>
          <strong><span className="count-value">{loading ? countLoader(tone) : error ? '—' : formatRate(rate)}</span></strong>
        </div>
        <div className="rp-progress" role="progressbar" aria-label={label} aria-valuenow={loading || error ? undefined : numericRate} aria-valuemin={0} aria-valuemax={100}>
          <span className={`rp-progress-fill rp-progress-${tone}`} style={{ width: `${numericRate}%` }} />
        </div>
        <p className="rp-performance-detail">{loading ? 'Loading performance data…' : error ? 'Performance data unavailable.' : detail}</p>
      </div>
    </article>
  )
}

function TrendTooltip({ active, payload, label }) {
  if (!active || !payload?.length) return null

  return (
    <div className="rp-tooltip">
      <strong>{label}</strong>
      {payload.map((entry) => (
        <div key={entry.dataKey}>
          <span className="rp-tooltip-dot" style={{ background: entry.color }} />
          <span>{entry.name}</span>
          <b>{formatCount(entry.value)}</b>
        </div>
      ))}
    </div>
  )
}

function EmptyState({ icon, title, description }) {
  return (
    <div className="rp-empty">
      <span className="rp-empty-icon"><Icon name={icon} size={20} /></span>
      <strong>{title}</strong>
      <p>{description}</p>
    </div>
  )
}

export default function ReportsPage() {
  const { user } = useAuth()
  const isOwner = user?.is_owner ?? user?.role === 'owner'
  const [section, setSection] = useState('overview')
  const initial = useMemo(() => presetRange('last30'), [])
  const [preset, setPreset] = useState('last30')
  const [from, setFrom] = useState(initial.from)
  const [to, setTo] = useState(initial.to)
  const [applied, setApplied] = useState(initial)
  const cachedReport = getCachedApiResponse('/api/app/reports/overview', {
    params: { from: initial.from, to: initial.to },
  })
  const [snapshot, setReport] = useState(() => cachedReport ? unwrap(cachedReport.data) : null)
  const [loading, setLoading] = useState(() => !cachedReport)
  const [error, setError] = useState('')
  const [refresh, setRefresh] = useState(false)
  const report = snapshot?.range?.from === applied.from && snapshot?.range?.to === applied.to ? snapshot : null

  const load = useCallback(async (signal) => {
    const params = { from: applied.from, to: applied.to }
    const cached = getCachedApiResponse('/api/app/reports/overview', { params })
    if (cached && !refresh) setReport(unwrap(cached.data))
    setLoading(refresh || !cached)
    setError('')
    try {
      const result = await api.get('/api/app/reports/overview', {
        params,
        signal,
        cache: !refresh,
      })
      if (!signal.aborted) setReport(unwrap(result.data))
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setError(errorMessage(requestError, 'Unable to load reports.'))
      }
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [applied, refresh])

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const requestRange = (range, force = false) => {
    setLoading(true)
    setError('')
    setRefresh(force)
    setApplied({ ...range })
  }

  const selectPreset = (key) => {
    setPreset(key)
    if (key === 'custom') return
    const range = presetRange(key)
    setFrom(range.from)
    setTo(range.to)
    if (range.from !== applied.from || range.to !== applied.to) requestRange(range)
  }

  const apply = (event) => {
    event.preventDefault()
    if (!from || !to) {
      setError('Choose both a start and an end date.')
      return
    }
    if (from > to) {
      setError('The start date must be before the end date.')
      return
    }
    if (from !== applied.from || to !== applied.to) requestRange({ from, to })
  }

  const reset = () => {
    const range = presetRange('last30')
    setPreset('last30')
    setFrom(range.from)
    setTo(range.to)
    if (range.from !== applied.from || range.to !== applied.to) requestRange(range)
  }

  const summary = report?.summary ?? report ?? {}
  const comparisons = report?.comparisons ?? {}
  const delivery = report?.delivery ?? {}
  const statuses = report?.statuses ?? {}
  const trend = Array.isArray(report?.trend) ? report.trend : []
  const agents = Array.isArray(report?.agents) ? report.agents : []
  const activity = Array.isArray(report?.activity) ? report.activity : []
  const statusRows = STATUS_META.map((meta) => ({
    ...meta,
    count: toNumber(statuses[meta.key]?.count),
    percent: toNumber(statuses[meta.key]?.percent),
  }))
  const statusTotal = statusRows.reduce((total, row) => total + row.count, 0)
  const pieData = statusRows.filter((row) => row.count > 0)
  const hasTrend = trend.some((day) => toNumber(day.messages) || toNumber(day.conversations) || toNumber(day.failed))

  const summaryCards = [
    { key: 'conversations', label: 'Conversations', value: summary.conversations, description: 'Threads created', icon: 'chat', tone: 'green' },
    { key: 'messages', label: 'Total Messages', value: summary.messages, description: 'Inbound and outbound', icon: 'messages', tone: 'blue' },
    { key: 'inbound', label: 'Inbound Messages', value: summary.inbound, description: 'Received from contacts', icon: 'inboxIcon', tone: 'purple' },
    { key: 'outbound', label: 'Outbound Messages', value: summary.outbound, description: 'Sent by the workspace', icon: 'send', tone: 'amber' },
  ]

  const exportParams = new URLSearchParams({ from: applied.from, to: applied.to })
  const canExport = Boolean(report)

  return (
    <div className="rp-page">
      <PageHeader
        title={
          <span className="rp-page-title">
            <span className="rp-page-title-icon"><Icon name="chart" size={20} /></span>
            <span>Reports</span>
          </span>
        }
        subtitle="Track conversations, delivery, agent workload, and recent activity across your workspace."
        actions={
          <>
            <button type="button" className="button button-secondary" onClick={() => requestRange(applied, true)} disabled={loading}>
              <Icon name="refresh" size={15} /> {loading && report ? 'Refreshing…' : 'Refresh'}
            </button>
            {canExport && <>
              <a className="button button-secondary" href={`/api/app/reports/overview?${exportParams}&format=pdf`}>
                <Icon name="download" size={15} /> Export PDF
              </a>
              <a className="button button-primary" href={`/api/app/reports/overview?${exportParams}&format=xlsx`}>
                <Icon name="download" size={15} /> Export Excel
              </a>
            </>}
          </>
        }
      />

      {isOwner && <nav className="rp-presets" aria-label="Report sections">
        <button type="button" className="button button-secondary" aria-current={section === 'overview' ? 'page' : undefined} onClick={() => setSection('overview')}>Overview</button>
        <button type="button" className="button button-secondary" aria-current={section === 'template-sends' ? 'page' : undefined} onClick={() => setSection('template-sends')}>Template Send Details</button>
      </nav>}
      <section className="rp-filter-card">
        <div className="rp-presets" role="group" aria-label="Date range presets">
          {PRESETS.map((item) => (
            <button
              key={item.key}
              type="button"
              className={`button button-sm ${preset === item.key ? 'button-primary' : 'button-secondary'}`}
              aria-pressed={preset === item.key}
              onClick={() => selectPreset(item.key)}
            >
              {item.label}
            </button>
          ))}
        </div>
        <form className="rp-filter-form" onSubmit={apply}>
          <div className="field">
            <label className="field-label" htmlFor="report-from">From</label>
            <input
              id="report-from"
              className="input"
              type="date"
              value={from}
              max={to || undefined}
              onChange={(event) => { setFrom(event.target.value); setPreset('custom') }}
            />
          </div>
          <div className="field">
            <label className="field-label" htmlFor="report-to">To</label>
            <input
              id="report-to"
              className="input"
              type="date"
              value={to}
              min={from || undefined}
              onChange={(event) => { setTo(event.target.value); setPreset('custom') }}
            />
          </div>
          <button type="submit" className="button button-primary"><Icon name="search" size={15} /> Apply</button>
          <button type="button" className="button button-secondary" onClick={reset}>Reset</button>
          <span className="rp-range-note" role="status">{loading && !report ? 'Loading' : 'Date range'} {applied.from} to {applied.to}</span>
        </form>
      </section>
      {section === 'template-sends' && isOwner
        ? <TemplateSendDetails key={applied.from + applied.to} endpoint="/api/app/reports/template-sends" range={applied} />
        : <>


      {error && <div className="alert alert-error" role="alert">{error}</div>}
      <div className="rp-summary-grid" aria-busy={loading && !report}>
        {summaryCards.map((card) => (
          <SummaryCard
            key={card.key}
            card={card}
            comparison={comparisons[card.key]}
            loading={!report && loading}
            error={!report && Boolean(error)}
          />
        ))}
      </div>

      <div className="rp-performance-grid" aria-busy={loading && !report}>
        <PerformanceCard
          icon="checkCircle"
          label="Delivery Rate"
          rate={delivery.rate}
          count={delivery.delivered ?? 0}
          countLabel="delivered"
          detail={`${formatCount(delivery.eligible ?? 0)} eligible outbound messages · ${formatCount(delivery.read ?? 0)} read`}
          tone="success"
          loading={!report && loading}
          error={!report && Boolean(error)}
        />
        <PerformanceCard
          icon="alertCircle"
          label="Failure Rate"
          rate={delivery.failure_rate ?? report?.failure_rate}
          count={delivery.failed ?? 0}
          countLabel="failed"
          detail={delivery.eligible ? 'Failed messages are measured against eligible outbound messages only.' : 'No eligible outbound messages in this period.'}
          tone="danger"
          loading={!report && loading}
          error={!report && Boolean(error)}
        />
      </div>

      {loading && !report && <ReportsSkeleton />}
      {!loading && !report && error && (
        <div className="rp-unavailable" role="alert">
          <Icon name="errorCircle" size={22} />
          <span>Report data is unavailable.</span>
          <button type="button" className="button button-secondary" onClick={() => requestRange(applied, true)}>
            <Icon name="refresh" size={15} /> Retry
          </button>
        </div>
      )}

      {report && (
        <>
          <div className="rp-chart-grid">
            <section className="card rp-panel">
              <header className="panel-header">
                <div className="rp-panel-heading">
                  <span className="rp-panel-icon"><Icon name="chart" size={16} /></span>
                  <div><h2>Daily trend</h2><p>Message volume and outcomes by date</p></div>
                </div>
              </header>
              <div className="rp-chart-body">
                {hasTrend ? (
                  <ResponsiveContainer width="100%" height={232}>
                    <ComposedChart data={trend} margin={{ top: 8, right: 12, left: 0, bottom: 2 }}>
                      <defs>
                        <linearGradient id="workspace-report-volume" x1="0" x2="0" y1="0" y2="1">
                          <stop offset="0%" stopColor="var(--primary)" stopOpacity={0.35} />
                          <stop offset="100%" stopColor="var(--primary)" stopOpacity={0.03} />
                        </linearGradient>
                      </defs>
                      <CartesianGrid stroke="var(--border)" strokeDasharray="3 3" vertical={false} />
                      <XAxis
                        dataKey="date"
                        tickFormatter={(value) => String(value).slice(5)}
                        minTickGap={24}
                        tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                      />
                      <YAxis
                        width={44}
                        allowDecimals={false}
                        tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                      />
                      <Tooltip content={<TrendTooltip />} cursor={{ fill: 'var(--hover)' }} />
                      <Legend wrapperStyle={{ paddingTop: 8, fontSize: 12 }} />
                      {trend.length === 1
                        ? <Bar dataKey="messages" name="Messages" fill="var(--primary)" radius={[4, 4, 0, 0]} maxBarSize={44} isAnimationActive={false} />
                        : <Area type="monotone" dataKey="messages" name="Messages" stroke="var(--primary)" strokeWidth={2} fill="url(#workspace-report-volume)" isAnimationActive={false} />}
                      <Bar dataKey="conversations" name="Conversations" fill="var(--accent-blue)" radius={[4, 4, 0, 0]} maxBarSize={trend.length === 1 ? 44 : 20} isAnimationActive={false} />
                      {trend.length === 1
                        ? <Bar dataKey="failed" name="Failed" fill="var(--accent-red)" radius={[4, 4, 0, 0]} maxBarSize={44} isAnimationActive={false} />
                        : <Line type="monotone" dataKey="failed" name="Failed" stroke="var(--accent-red)" strokeWidth={2} dot={false} isAnimationActive={false} />}
                    </ComposedChart>
                  </ResponsiveContainer>
                ) : (
                  <EmptyState icon="chart" title="No trend data" description="No conversations or messages were recorded in this period." />
                )}
              </div>
            </section>

            <section className="card rp-panel">
              <header className="panel-header">
                <div className="rp-panel-heading">
                  <span className="rp-panel-icon"><Icon name="checks" size={16} /></span>
                  <div><h2>Message statuses</h2><p>Current outbound message status</p></div>
                </div>
              </header>
              <div className="rp-status-body">
                {statusTotal ? (
                  <>
                    <div className="rp-donut-wrap">
                      <ResponsiveContainer width="100%" height="100%">
                        <PieChart>
                          <Pie
                            data={pieData}
                            dataKey="count"
                            nameKey="label"
                            innerRadius="69%"
                            outerRadius="94%"
                            paddingAngle={2}
                            stroke="var(--card)"
                            strokeWidth={2}
                            isAnimationActive={false}
                          >
                            {pieData.map((row) => <Cell key={row.key} fill={row.color} />)}
                          </Pie>
                          <Tooltip content={<TrendTooltip />} />
                        </PieChart>
                      </ResponsiveContainer>
                      <div className="rp-donut-center">
                        <strong>{formatCount(statusTotal)}</strong>
                        <span>Messages</span>
                      </div>
                    </div>
                    <ul className="rp-status-legend">
                      {statusRows.map((row) => (
                        <li key={row.key}>
                          <span className="rp-status-dot" style={{ background: row.color }} />
                          <span className="rp-status-name"><Icon name={row.icon} size={13} /> {row.label}</span>
                          <strong>{formatCount(row.count)}</strong>
                          <span className="rp-status-percent">{row.percent.toFixed(1)}%</span>
                        </li>
                      ))}
                    </ul>
                  </>
                ) : (
                  <EmptyState icon="checks" title="No message statuses" description="Outbound messages in this period will appear here." />
                )}
              </div>
            </section>
          </div>

          <div className="rp-lower-grid">
            <section className="card rp-panel">
              <header className="panel-header">
                <div className="rp-panel-heading">
                  <span className="rp-panel-icon"><Icon name="users" size={16} /></span>
                  <div><h2>Agent workload</h2><p>Conversations and replies in the selected period</p></div>
                </div>
              </header>
              {agents.length ? (
                <div className="table-wrap">
                  <table className="data-table rp-table">
                    <thead>
                      <tr>
                        <th>Agent</th>
                        <th>Assigned</th>
                        <th>Active</th>
                        <th>Closed</th>
                        <th>Replies</th>
                      </tr>
                    </thead>
                    <tbody>
                      {agents.map((agent) => (
                        <tr key={agent.user_id ?? agent.name}>
                          <td>
                            <div className="rp-agent">
                              {agent.avatar_url
                                ? <img className="rp-avatar" src={agent.avatar_url} alt="" />
                                : <span className="rp-avatar rp-avatar-initials">{initials(agent.name)}</span>}
                              <span className="rp-agent-name">{agent.name || 'Unknown agent'}</span>
                            </div>
                          </td>
                          <td>{formatCount(agent.assigned)}</td>
                          <td>{formatCount(agent.active_conversations)}</td>
                          <td>{formatCount(agent.closed)}</td>
                          <td>{formatCount(agent.replies)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <EmptyState icon="users" title="No agent activity" description="Assigned conversations and replies will appear here." />
              )}
            </section>

            <section className="card rp-panel rp-activity-panel">
              <header className="panel-header">
                <div className="rp-panel-heading">
                  <span className="rp-panel-icon"><Icon name="clock" size={16} /></span>
                  <div><h2>Recent activity</h2><p>Latest outbound message updates</p></div>
                </div>
                <Link className="rp-view-all" href="/inbox">View all <Icon name="arrowRight" size={14} /></Link>
              </header>
              {activity.length ? (
                <ul className="rp-activity-list">
                  {activity.map((item) => (
                    <li key={item.id}>
                      <span className={`rp-activity-icon rp-activity-${item.status}`}>
                        <Icon name={ACTIVITY_ICONS[item.status] || 'send'} size={15} />
                      </span>
                      <div className="rp-activity-copy">
                        <strong>{item.recipient}</strong>
                        <span>{item.template_name ? `Template: ${item.template_name}` : `Message ${item.status}`}</span>
                      </div>
                      <div className="rp-activity-meta">
                        <span className={`badge ${item.status === 'failed' ? 'badge-failed' : item.status === 'read' ? 'badge-complete' : 'badge-neutral'}`}>{item.status}</span>
                        <time dateTime={item.at || undefined}>{relativeTime(item.at)}</time>
                      </div>
                    </li>
                  ))}
                </ul>
              ) : (
                <EmptyState icon="clock" title="No recent activity" description="Sent messages in this period will appear here." />
              )}
            </section>
          </div>
        </>
      )}
      </>}
    </div>
  )
}
