import { useEffect, useRef, useState } from 'react'
import api from '../../api/client.js'
import Icon from '../common/Icon.jsx'
import { errorMessage } from '../../lib/utils.js'

const endpoint = '/api/app/api-reports'
const defaults = { records: 'messages', period: 'all', status: '', search: '', application_name: '', enquiry_type: '', template_name: '', from: '', to: '' }
const periods = [
  ['all', 'All Time'], ['today', 'Today'], ['yesterday', 'Yesterday'], ['last7', 'Last 7 Days'],
  ['last30', 'Last 30 Days'], ['month', 'This Month'], ['custom', 'Custom Date Range'],
]
const statuses = [
  ['successful', 'Successful Messages'], ['failed', 'Failed Messages'], ['pending', 'Pending Messages'],
  ['delivered', 'Delivered Messages'], ['read', 'Read Messages'], ['accepted', 'Accepted Messages'], ['sent', 'Sent Messages'],
]
const metrics = [
  ['total', 'Total Messages', 'chart'], ['successful', 'Successful Messages', 'send'],
  ['delivered', 'Delivered Messages', 'check'], ['read', 'Read Messages', 'checks'],
  ['failed', 'Failed Messages', 'close'], ['pending', 'Pending Messages', 'clock'],
]
const testMetrics = [['total', 'API Tests', 'chart'], ['completed', 'Completed Requests', 'check'], ['failed', 'Failed Requests', 'close']]
const testStatuses = [['completed', 'Completed Requests'], ['failed', 'Failed Requests']]
const selections = [['application_name', 'API Application'], ['enquiry_type', 'Enquiry Type'], ['template_name', 'Template Name']]
const reportTimezone = 'Asia/Kolkata'
const dateTime = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: reportTimezone })
const formatDate = (value) => value ? dateTime.format(new Date(value)) : '—'

function reportParams(filters) {
  return {
    ...Object.fromEntries(Object.entries(filters).filter(([key, value]) => value && (filters.period === 'custom' || !['from', 'to'].includes(key)))),
    timezone: reportTimezone,
  }
}

function Status({ value }) {
  const status = value === 'sending' ? 'pending' : value
  return <span className={`api-status api-status-${status}`}>{status}</span>
}

function ReportDetails({ record, onClose }) {
  const dialog = useRef(null)
  useEffect(() => { dialog.current.showModal() }, [])
  const fields = [
    ['Parent or recipient', record.recipient_name], ['Phone number', record.phone],
    ['Enquiry type', record.enquiry_type], ['Template', record.template_name], ['Application', record.application_name],
    ['API key reference', record.api_key_id], ['API source', record.source],
    ['Requested at', formatDate(record.created_at)], ['Status updated at', formatDate(record.status_at)],
    ['WhatsApp message ID', record.whatsapp_message_id], ['Error code', record.error_code], ['Failure reason', record.error_reason],
    ['Request method', record.request_method], ['Endpoint', record.request_endpoint], ['HTTP status', record.http_status],
    ['Duration', record.duration_ms == null ? null : record.duration_ms + ' ms'],
  ]
  return (
    <dialog ref={dialog} className="api-report-dialog" aria-labelledby="api-report-detail-title" onClose={onClose}>
      <h3 id="api-report-detail-title">{record.source === 'integration_test' ? 'API test details' : 'Message details'}</h3>
      <Status value={record.status} />
      <dl>{fields.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value || '—'}</dd></div>)}</dl>
      <form method="dialog"><button className="button button-secondary">Close</button></form>
    </dialog>
  )
}

export default function ApiReportsTab() {
  const [draft, setDraft] = useState(defaults)
  const [applied, setApplied] = useState(defaults)
  const [page, setPage] = useState(1)
  const [revision, setRevision] = useState(0)
  const [result, setResult] = useState(null)
  const [options, setOptions] = useState({})
  const [loading, setLoading] = useState(true)
  const [exporting, setExporting] = useState(false)
  const [error, setError] = useState('')
  const [optionsError, setOptionsError] = useState('')
  const [detailsId, setDetailsId] = useState(null)
  const visibleReport = result?.report.current_page === page ? result.report : null
  const details = visibleReport?.data.find((row) => row.id === detailsId)

  useEffect(() => {
    const controller = new AbortController()
    api.get(`${endpoint}/options`, { signal: controller.signal })
      .then(({ data }) => setOptions(data))
      .catch((failure) => { if (!controller.signal.aborted) setOptionsError(errorMessage(failure, 'Unable to load report filter options.')) })
    return () => controller.abort()
  }, [])

  useEffect(() => {
    const controller = new AbortController()
    const load = async () => {
      setLoading(true)
      setError('')
      try {
        const { data } = await api.get(endpoint, { params: { ...reportParams(applied), page }, signal: controller.signal, cache: false })
        if (!controller.signal.aborted) {
          if (page > data.report.last_page) setPage(data.report.last_page)
          else setResult(data)
          setError('')
        }
      } catch (failure) {
        if (!controller.signal.aborted) setError(errorMessage(failure, 'Unable to load API message reports.'))
      } finally {
        if (!controller.signal.aborted) setLoading(false)
      }
    }
    load()
    return () => controller.abort()
  }, [applied, page, revision])

  const change = (event) => {
    const { name, value } = event.target
    setDraft((current) => ({ ...current, [name]: value, ...(name === 'records' && { status: '' }) }))
  }
  const apply = (filters) => {
    setResult(null)
    setDetailsId(null)
    setPage(1)
    setApplied({ ...filters })
  }
  const exportCsv = async () => {
    if (exporting) return
    setExporting(true)
    setError('')
    try {
      const { data } = await api.get(`${endpoint}/export`, { params: { ...reportParams(applied), format: 'xlsx' }, responseType: 'blob' })
      const url = URL.createObjectURL(data)
      const link = document.createElement('a')
      link.href = url
      link.download = 'api-message-reports.xlsx'
      link.click()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to export API message reports.'))
    } finally {
      setExporting(false)
    }
  }

  return (
    <div className="settings-panel-stack api-reports">
      <div className="settings-actions api-report-heading">
        <h3>API Message Reports</h3>
        <div className="settings-actions">
          <button type="button" className="button button-secondary" disabled={loading} onClick={() => setRevision((value) => value + 1)}>
            <Icon name="refresh" size={15} /> Refresh
          </button>
          <button type="button" className="button button-secondary" onClick={exportCsv} disabled={loading || exporting}>
            <Icon name="download" size={15} /> {exporting ? 'Exporting…' : 'Export Excel'}
          </button>
        </div>
      </div>
      {(error || optionsError) && <p className="alert alert-error" role="alert">{error || optionsError}</p>}
      <form className="api-report-filters" onSubmit={(event) => { event.preventDefault(); apply(draft) }}>
        <label className="field">Records<select className="select" name="records" value={draft.records} onChange={change}>
          <option value="messages">Messages</option><option value="tests">API tests</option>
        </select></label>
        <label className="field">Date range<select className="select" name="period" value={draft.period} onChange={change}>{periods.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
        {draft.period === 'custom' && <>
          <label className="field">From<input className="input" name="from" type="date" value={draft.from} onChange={change} required /></label>
          <label className="field">To<input className="input" name="to" type="date" min={draft.from || undefined} value={draft.to} onChange={change} required /></label>
        </>}
        <label className="field">Status<select className="select" name="status" value={draft.status} onChange={change}>
          <option value="">All statuses</option>{(draft.records === 'tests' ? testStatuses : statuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select></label>
        {selections.map(([name, label]) => <label className="field" key={name}>{label}<select className="select" name={name} value={draft[name]} onChange={change}>
          <option value="">All</option>{(options[name] || []).map((value) => <option key={value}>{value}</option>)}
        </select></label>)}
        <label className="field">Search<input className="input" type="search" name="search" maxLength={100} placeholder="Recipient name or phone" value={draft.search} onChange={change} /></label>
        <div className="settings-actions">
          <button className="button button-primary">Apply Filters</button>
          <button type="button" className="button button-ghost" onClick={() => { setDraft(defaults); apply(defaults) }}>Reset Filters</button>
        </div>
      </form>
      <div className="api-report-metrics" aria-label="Report totals">
        {(applied.records === 'tests' ? testMetrics : metrics).map(([key, label, icon]) => <div key={key} className="api-report-metric">
          <Icon name={icon} size={16} /><span>{label}</span><strong>{result?.summary[key] ?? '—'}</strong>
        </div>)}
      </div>
      {loading && (
        <div className="loading-state loading-state--purple loading-state--compact" role="status" aria-label="Loading API reports">
          <span className="loading-state__ring"><Icon name="chart" /></span>
          <span className="loading-state__title">Loading API Reports</span>
          <span className="loading-state__message">Preparing your message analytics.</span>
        </div>
      )}
      {!loading && visibleReport?.data.length === 0 && <p className="muted">No records match these filters.</p>}
      {visibleReport?.data.length > 0 && (
        <div className="api-report-table api-data-scroll" role="region" aria-label="API report records" tabIndex={0} aria-busy={loading}>
          <table className="data-table">
            <thead><tr>{['Sr. No.', 'Parent Name', 'Phone Number', 'Enquiry Type', 'Template Name', 'Application', 'Status', 'Date & Time', 'Actions'].map((label) => <th scope="col" key={label}>{label}</th>)}</tr></thead>
            <tbody>{visibleReport.data.map((row, index) => <tr key={row.id}>
              <td>{visibleReport.from + index}</td><td>{row.recipient_name || '—'}</td><td>{row.phone || '—'}</td>
              <td>{row.enquiry_type || '—'}</td><td>{row.template_name || '—'}</td><td>{row.application_name}</td>
              <td><Status value={row.status} /></td><td>{formatDate(row.created_at)}</td>
              <td><button type="button" className="button button-sm button-secondary" onClick={() => setDetailsId(row.id)}>View Details</button></td>
            </tr>)}</tbody>
          </table>
        </div>
      )}
      {result?.report.total > 0 && <nav className="api-pagination page-controls" aria-label="API report pages">
        <button type="button" className="button button-secondary" disabled={loading || page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
        <span aria-live="polite">Page {page} of {result.report.last_page} · {result.report.total} records</span>
        <button type="button" className="button button-secondary" disabled={loading || page >= result.report.last_page} onClick={() => setPage(page + 1)}>Next</button>
      </nav>}
      {details && <ReportDetails record={details} onClose={() => setDetailsId(null)} />}
    </div>
  )
}
