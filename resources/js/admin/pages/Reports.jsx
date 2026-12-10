import { useEffect, useState } from 'react'
import { AlertTriangle, BarChart3, Building2, CalendarDays, Check, CheckCheck, ChevronDown, Code2, FileSpreadsheet, FileText, House, Layers, Megaphone, MessageCircle, Percent, RefreshCw, Search, Send, Users, X } from 'lucide-react'
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import TemplateSendDetails from '../../components/chat/TemplateSendDetails.jsx'
import api from '../../api/client.js'
import './OrganizationReports.css'

const root = '/super-admin/reports'
const tabs = [
  ['overview', 'Overview', House], ['messages', 'Messages', MessageCircle], ['broadcasts', 'Broadcasts', Megaphone],
  ['api', 'API Usage', Code2], ['templates', 'Templates', Layers], ['contacts', 'Contacts', Users],
  ['template-sends', 'Template Send Details', Send],
  ['team', 'Team Activity', Users], ['errors', 'Errors', AlertTriangle],
]
const cards = [
  ['messages', 'Total Messages', Send, 'green'], ['delivered', 'Delivered', Check, 'green'],
  ['read', 'Read', CheckCheck, 'blue'], ['failed', 'Failed', X, 'red'],
  ['delivery_rate', 'Delivery Rate', Percent, 'green'], ['contacts', 'Total Contacts', Users, 'violet'],
  ['broadcasts', 'Broadcasts', Megaphone, 'amber'], ['api', 'API Requests', Code2, 'blue'],
]
const number = new Intl.NumberFormat()
const shortDate = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' })
const showNumber = (value) => value == null ? '—' : number.format(value)
const showRate = (value) => value == null ? '—' : value + '%'
const label = (value) => String(value).replaceAll('_', ' ').replace(/^./, (character) => character.toUpperCase())
const failure = (error) => error.response?.data?.message || 'The report request could not be completed.'
const colors = ['#17c983', '#ef6571', '#d4a23a']

function useReport(url) {
  const [state, setState] = useState({})
  useEffect(() => {
    if (!url) return
    const controller = new AbortController()
    api.get(url, { signal: controller.signal })
      .then(({ data }) => { if (!controller.signal.aborted) setState({ url, data }) })
      .catch((error) => { if (!controller.signal.aborted) setState({ url, error: failure(error) }) })
    return () => controller.abort()
  }, [url])
  return state.url === url ? state : {}
}

function OrganizationSelect({ value, locked, onSelect }) {
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const [search, setSearch] = useState('')
  useEffect(() => {
    const timeout = setTimeout(() => setSearch(query), 180)
    return () => clearTimeout(timeout)
  }, [query])
  const result = useReport(open && query === search ? root + '/organizations?q=' + encodeURIComponent(search) : null)
  return <div className="or-picker" onKeyDown={(event) => { if (event.key === 'Escape') setOpen(false) }}
    onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false) }}>
    <span className="or-label">Organization</span>
    <button type="button" className="or-field or-org-button" disabled={locked} aria-expanded={open} onClick={() => setOpen(!open)}>
      <Building2 size={16}/><span>{value?.name || 'Select an organization'}</span>
      {value && <span className="or-badge" data-status={value.status}>{label(value.status)}</span>}
      {!locked && <ChevronDown size={15}/>}
    </button>
    {open && <div className="or-picker-menu">
      <label className="or-search"><Search size={16}/><input autoFocus aria-label="Search organizations" placeholder="Search by name or ID" value={query} onChange={(event) => setQuery(event.target.value)}/></label>
      <div className="or-options">
        {result.error && <p role="alert">{result.error}</p>}
        {!result.data && !result.error && <p role="status">Searching organizations…</p>}
        {result.data?.length === 0 && <p>No matching organizations.</p>}
        {result.data?.map((item) => <button key={item.id} type="button" onClick={() => { onSelect(item); setOpen(false); setQuery('') }}>
          <span>{item.name} <small>#{item.id}</small></span><span className="or-badge" data-status={item.status}>{label(item.status)}</span>
        </button>)}
      </div>
    </div>}
  </div>
}

function Panel({ title, action, children, className = '' }) {
  return <section className={'or-panel ' + className}>
    <div className="or-panel-header"><h2>{title}</h2>{action}</div>
    {children}
  </section>
}

function Table({ columns, rows }) {
  if (!rows.length) return <p className="or-empty">No records in this date range.</p>
  return <div className="or-table-scroll" tabIndex={0} aria-label="Report table"><table>
    <thead><tr>{columns.map(([key, title]) => <th key={key} scope="col">{title}</th>)}</tr></thead>
    <tbody>{rows.map((row, index) => <tr key={row.id ?? row.member_id ?? row.template_name ?? index}>
      {columns.map(([key, , render]) => <td key={key}>{render ? render(row[key]) : row[key] ?? '—'}</td>)}
    </tr>)}</tbody>
  </table></div>
}

function Bars({ rows, empty = 'No activity in this date range.' }) {
  if (!rows.length) return <p className="or-empty">{empty}</p>
  const maximum = Math.max(1, ...rows.map(([, count]) => count))
  return <div className="or-bars">{rows.map(([name, count]) => <div key={name}>
    <span title={name}>{name}</span><span className="or-track"><span style={{ width: count / maximum * 100 + '%' }}/></span><strong>{showNumber(count)}</strong>
  </div>)}</div>
}

function Overview({ data, onTab }) {
  const delivery = Object.entries(data.delivery).map(([name, value]) => ({ name: label(name), value }))
  const tooltip = { contentStyle: { background: 'var(--surface)', color: 'var(--ink)', borderColor: 'var(--border-strong)', borderRadius: 10 }, itemStyle: { color: 'var(--ink)' } }
  return <>
    <div className="or-kpis">{cards.map(([key, name, Icon, color]) => {
      const { current, previous } = data.metrics[key]
      const delta = current == null || previous == null ? null : key === 'delivery_rate' ? current - previous : previous ? 100 * (current - previous) / previous : null
      const change = delta == null ? null : Math.abs(delta) < 0.05 ? 0 : delta
      return <article className="or-kpi" key={key} data-color={color}>
        <div className="or-kpi-label"><span className="or-icon"><Icon size={16}/></span>{name}</div>
        <strong>{key === 'delivery_rate' ? showRate(current) : showNumber(current)}</strong>
        <small className={change ? ((change < 0) === (key === 'failed') ? 'or-positive' : 'or-negative') : ''} title="Compared with the preceding period of the same length">
          {change == null ? (current == null ? 'Unavailable' : 'No comparison') : (change > 0 ? '↑ +' : change < 0 ? '↓ −' : '') + Math.abs(change).toFixed(1) + (key === 'delivery_rate' ? ' pp' : '%')}
        </small>
      </article>
    })}</div>
    <div className="or-charts">
      <Panel title="Message Activity">
        <div className="or-chart"><ResponsiveContainer width="100%" height="100%">
          <AreaChart data={data.trend} margin={{ top: 6, right: 12, bottom: 0, left: 0 }}>
            <defs><linearGradient id="or-activity-fill" x1="0" x2="0" y1="0" y2="1">
              <stop offset="0%" stopColor="#15cc83" stopOpacity={0.46}/><stop offset="100%" stopColor="#15cc83" stopOpacity={0.02}/>
            </linearGradient></defs>
            <CartesianGrid vertical={false} stroke="var(--border-strong)" strokeDasharray="3 3"/>
            <XAxis dataKey="date" tickFormatter={(date) => shortDate.format(new Date(date))} minTickGap={22} tick={{ fill: 'var(--muted)', fontSize: 10 }}/>
            <YAxis width={38} allowDecimals={false} tick={{ fill: 'var(--muted)', fontSize: 10 }}/>
            <Tooltip {...tooltip} labelFormatter={(date) => shortDate.format(new Date(date))}/>
            <Area type="monotone" dataKey="messages" name="Messages" stroke="#12b878" strokeWidth={2} fill="url(#or-activity-fill)" dot={data.trend.length < 3} isAnimationActive={false}/>
          </AreaChart>
        </ResponsiveContainer></div>
        <div className="or-chart-note">Sent {showNumber(data.trend.reduce((sum, day) => sum + day.outgoing, 0))} · Received {showNumber(data.trend.reduce((sum, day) => sum + day.received, 0))}</div>
      </Panel>
      <Panel title="Message Delivery Status">
        <div className="or-donut-row"><div className="or-donut">
          <ResponsiveContainer width="100%" height="100%"><PieChart>
            <Pie data={delivery.some(({ value }) => value) ? delivery : [{ name: 'No outgoing messages', value: 1 }]}
              dataKey="value" innerRadius="69%" outerRadius="96%" stroke="none" isAnimationActive={false}>
              {delivery.some(({ value }) => value) ? delivery.map((item, index) => <Cell key={item.name} fill={colors[index]}/>) : <Cell fill="var(--border-strong)"/>}
            </Pie>
            {delivery.some(({ value }) => value) && <Tooltip {...tooltip}/>}
          </PieChart></ResponsiveContainer>
          <div className="or-donut-label"><strong>{showRate(data.metrics.delivery_rate.current)}</strong><small>Delivery rate</small></div>
        </div><ul className="or-legend">{delivery.map(({ name, value }, index) => <li key={name}><i style={{ background: colors[index] }}/>{name}<strong>{showNumber(value)}</strong></li>)}</ul></div>
        <p className="or-chart-note">Read rate {showRate(data.read_rate)} · Based on outbound attempts</p>
      </Panel>
      <Panel title="Messages by Module"><Bars rows={Object.entries(data.channels)}/></Panel>
    </div>
    <div className="or-lists">
      <Panel title="Recent Broadcasts" action={<button onClick={() => onTab('broadcasts')}>View all →</button>}>
        <Table rows={data.broadcasts} columns={[
          ['name', 'Campaign'], ['template', 'Template'], ['recipients', 'Recipients', showNumber],
          ['delivered', 'Delivered', showNumber], ['failed', 'Failed', showNumber], ['delivery_rate', 'Rate', showRate],
        ]}/>
      </Panel>
      <Panel title="Top Templates" action={<button onClick={() => onTab('templates')}>View all →</button>}>
        <Table rows={data.templates} columns={[[ 'template_name', 'Template'], ['used', 'Used', showNumber], ['delivery_rate', 'Delivery rate', showRate]]}/>
        {data.templates.length > 0 && <Bars rows={data.templates.map((item) => [item.template_name, item.used])}/>}
      </Panel>
      <Panel title="Broadcast Performance"><Bars rows={data.broadcasts.map((item) => [item.name + ' · #' + item.id, item.delivered])}/></Panel>
      <Panel title="API Usage" action={<button onClick={() => onTab('api')}>View all →</button>}>
        <Bars rows={Object.entries(data.api).map(([name, value]) => [label(name), value])}/>
        <p className="or-chart-note">Recorded message and enquiry API requests</p>
      </Panel>
    </div>
  </>
}

function useExport() {
  const [state, setState] = useState(null)
  const [request, setRequest] = useState(null)
  useEffect(() => {
    if (!request) return
    const controller = new AbortController()
    let timer
    const accept = (data) => {
      if (controller.signal.aborted) return
      setState(data)
      if (['queued', 'processing'].includes(data.status)) {
        timer = setTimeout(() => api.get(root + '/exports/' + data.id, { signal: controller.signal })
          .then((response) => accept(response.data)).catch(reject), 1500)
      }
    }
    const reject = (error) => { if (!controller.signal.aborted) setState({ status: 'failed', error: failure(error) }) }
    api.post(root + '/' + request.id + '/exports', request.payload, { signal: controller.signal })
      .then(({ data }) => accept(data)).catch(reject)
    return () => { clearTimeout(timer); controller.abort() }
  }, [request])
  const start = (id, payload) => {
    setState({ status: 'starting' })
    setRequest({ id, payload })
  }
  return [state, start]
}

export default function Reports({ initialOrganization, organizationContext, filters, range: initialRange }) {
  const [organization, setOrganization] = useState(initialOrganization)
  const [range, setRange] = useState(initialRange)
  const [preset, setPreset] = useState(String(filters.days))
  const [tab, setTab] = useState(filters.tab)
  const [page, setPage] = useState(1)
  const [refresh, setRefresh] = useState(0)
  const [exportState, startExport] = useExport()
  const valid = Boolean(range.from && range.to && range.from <= range.to && range.to <= initialRange.to
    && (Date.parse(range.to) - Date.parse(range.from)) / 86400000 <= 365)
  const id = organization?.id
  const url = id && valid ? root + '/' + id + '/data?' + new URLSearchParams(range) : null
  const summary = useReport(url ? url + '&request=' + refresh + (refresh ? '&refresh=1' : '') : null)
  const detail = useReport(url && !['overview', 'template-sends'].includes(tab) ? url + '&tab=' + tab + '&page=' + page + '&request=' + refresh + (refresh ? '&refresh=1' : '') : null)
  const pendingExport = ['starting', 'queued', 'processing'].includes(exportState?.status)
  const info = summary.data?.organization
  const changeTab = (next) => { setTab(next); setPage(1) }
  const choosePreset = (value) => {
    setPreset(value)
    if (value === 'custom') return
    const start = new Date(initialRange.to)
    start.setUTCDate(start.getUTCDate() - Number(value) + 1)
    setRange({ from: start.toISOString().slice(0, 10), to: initialRange.to })
    setPage(1)
    setRefresh(0)
  }
  const changeDate = (key, value) => { setRange({ ...range, [key]: value }); setPage(1); setRefresh(0) }
  return <div className="or-report">
    <div className="or-title"><span className="or-icon"><BarChart3 size={26}/></span><div><h1>Organization Reports</h1><p>View activity and export reports for an organization.</p></div></div>
    <section className="or-filters or-panel" aria-label="Report filters">
      <OrganizationSelect value={organization} locked={Boolean(organizationContext)} onSelect={(selected) => { setOrganization(selected); setPage(1); setRefresh(0) }}/>
      <label><span className="or-label">Date range</span><span className="or-date-select or-field"><CalendarDays size={16}/><select value={preset} onChange={(event) => choosePreset(event.target.value)}>
        <option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="90">Last 90 days</option><option value="custom">Custom range</option>
      </select></span></label>
      {preset === 'custom' ? <div className="or-dates">
        <label><span className="or-label">From</span><input type="date" className="or-field" max={initialRange.to} value={range.from} onChange={(event) => changeDate('from', event.target.value)}/></label>
        <label><span className="or-label">To</span><input type="date" className="or-field" min={range.from} max={initialRange.to} value={range.to} onChange={(event) => changeDate('to', event.target.value)}/></label>
      </div> : <div className="or-range">{shortDate.format(new Date(range.from))} – {shortDate.format(new Date(range.to))}</div>}
      <button type="button" className="or-field or-refresh" aria-label="Refresh report" title="Refresh report" disabled={!url || (!summary.data && !summary.error)} onClick={() => setRefresh(refresh + 1)}><RefreshCw size={17}/></button>
      <div className="or-export-buttons">
        <button type="button" className="or-field or-excel" disabled={!url || pendingExport} onClick={() => startExport(id, { ...range, format: 'xlsx' })}><FileSpreadsheet size={17}/> Export Excel</button>
        <button type="button" className="or-field or-pdf" disabled={!url || pendingExport} onClick={() => startExport(id, { ...range, format: 'pdf' })}><FileText size={17}/> Export PDF</button>
      </div>
    </section>
    {exportState && <div className="or-export-state or-panel" role="status">
      {pendingExport && <><span className="or-spinner"/>Preparing overview report</>}
      {exportState.status === 'ready' && (exportState.download_url
        ? <>Report ready <a href={exportState.download_url}>Download {exportState.format === 'xlsx' ? 'Excel' : 'PDF'}</a></>
        : <span>Generate a new overview report to download.</span>)}
      {exportState.status === 'failed' && <span className="or-negative">{exportState.error || 'Report generation failed. Please try again.'}</span>}
    </div>}
    {!valid && <p role="alert" className="or-panel or-negative">Select a valid date range of up to 366 days, ending today or earlier.</p>}
    {!id && <Panel title="Select an organization"><p className="or-empty">Choose an organization to view its reports.</p></Panel>}
    {url && <>
      {summary.error && <p role="alert" className="or-panel or-negative">{summary.error}</p>}
      {info ? <section className="or-identity or-panel">
        <div className="or-identity-main"><img src="/assets/logo-vertical.png" alt="WhatsApp CRM"/><div><h2>{info.name}</h2>
          <p>Organization #{info.id} <span className="or-badge" data-status={info.status}>{label(info.status)}</span></p></div></div>
        <dl><div><dt>Users</dt><dd>{showNumber(info.users)}</dd></div><div><dt>WhatsApp</dt><dd className={info.whatsapp_connected ? 'or-positive' : ''}>{info.whatsapp_connected ? 'Connected' : 'Disconnected'}</dd></div>
          <div><dt>Plan</dt><dd>{info.plan ?? 'Unavailable'}</dd></div><div><dt>Created</dt><dd>{info.created_at ?? 'Unavailable'}</dd></div></dl>
        <small>Updated {new Date(summary.data.updated_at).toLocaleString(undefined, { timeZone: summary.data.range.timezone, timeZoneName: 'short' })}</small>
      </section> : !summary.error && <div className="or-skeleton or-skeleton-identity" role="status" aria-label="Loading organization summary"/>}
      <nav className="or-tabs" aria-label="Report sections">{tabs.map(([key, title, Icon]) =>
        <button type="button" key={key} aria-current={key === tab ? 'page' : undefined} onClick={() => changeTab(key)}><Icon size={16}/>{title}</button>)}</nav>
      {tab === 'overview' ? (summary.data ? <Overview data={summary.data} onTab={changeTab}/> : !summary.error && <div className="or-kpis" aria-hidden="true">{cards.map(([key]) => <div key={key} className="or-skeleton"/>)}</div>)
        : tab === 'template-sends'
          ? <TemplateSendDetails key={id + ':' + range.from + ':' + range.to} admin
              endpoint={root + '/' + id + '/template-sends'} inboxEndpoint={root + '/' + id + '/inbox'} range={range} />
          : <Panel title={tabs.find(([key]) => key === tab)?.[1]}>
          {detail.error ? <p role="alert" className="or-negative">{detail.error}</p> : detail.data ? <>
            <Table rows={detail.data.rows} columns={detail.data.columns.map((key) => [key, label(key)])}/>
            {detail.data.last_page > 1 && <div className="or-pagination"><span>Page {detail.data.page} of {detail.data.last_page} · {showNumber(detail.data.total)} records</span>
              <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
              <button type="button" disabled={page >= detail.data.last_page} onClick={() => setPage(page + 1)}>Next</button></div>}
          </> : <div className="or-skeleton" role="status" aria-label="Loading report records"/>}
        </Panel>}
    </>}
  </div>
}
