import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { subscribeToMessageQueue } from '../lib/realtime.js'
import { usePoll } from '../lib/usePoll.js'
import { errorMessage } from '../lib/utils.js'
import MessageTraffic from '../components/common/MessageTraffic.jsx'
import '../styles/message-queue.css'

const statuses = { total: 'Total Queued Messages', pending: 'Pending', processing: 'Processing', sent: 'Sent', failed: 'Failed', cancelled: 'Cancelled' }
const sources = { broadcast: 'Broadcast', enquiry: 'External API Enquiry', inbox: 'Inbox', automation: 'Automation' }
const label = (status) => ({ queued: 'Queued', sending: 'Processing', skipped: 'Cancelled' }[status] ?? (status ? status[0].toUpperCase() + status.slice(1) : 'Unknown'))
const recordKey = (row) => row.kind + ':' + row.id
const formatDate = (date) => date ? new Date(String(date).replace(' ', 'T') + (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(date) ? 'Z' : '')).toLocaleString() : '—'
const canCancel = (row) => row.bucket === 'pending' && ['queued', 'pending'].includes(row.status)

export default function MessageQueuePage({ admin = false }) {
  const { user } = useAuth()
  const toast = useToast()
  const canManage = admin || hasPermission(user, 'message_queue', 'manage')
  const endpoint = admin ? '/super-admin/message-queue/data' : '/api/app/message-queue'
  const channelName = admin ? 'platform-message-queue' : user?.account_owner_id ? 'message-queue.' + user.account_owner_id : null
  const [filters, setFilters] = useState({ search: '', organization: '', account: '', status: '', source: '', page: 1 })
  const [search, setSearch] = useState('')
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState({})
  const [detail, setDetail] = useState(null)
  const [action, setAction] = useState(null)
  const [busy, setBusy] = useState(false)
  const [loadedScope, setLoadedScope] = useState(null)
  const pendingTraffic = useRef(new Map())
  const processingTraffic = useRef({ scope: null, keys: [] })
  const trafficScope = JSON.stringify([channelName, filters.organization, filters.account, filters.source, filters.search])
  const updateFilter = useCallback((values) => {
    setFilters((current) => ({ ...current, page: 1, ...values }))
    setSelected({})
    setLoading(true)
  }, [])

  useEffect(() => {
    if (search === filters.search) return
    const timer = window.setTimeout(() => updateFilter({ search }), 300)
    return () => window.clearTimeout(timer)
  }, [search, filters.search, updateFilter])

  const load = useCallback(async (signal) => {
    const batch = [...pendingTraffic.current].slice(0, 34)
    const trackingKeys = [...new Set([
      ...(processingTraffic.current.scope === trafficScope ? processingTraffic.current.keys : []),
      ...batch.map(([key]) => key),
    ])].slice(0, 40)
    try {
      const response = await api.get(endpoint, {
        params: { ...filters, ...(trackingKeys.length > 0 && { traffic_keys: trackingKeys }) }, signal, cache: false,
      })
      if (signal?.aborted) return
      processingTraffic.current = {
        scope: trafficScope,
        keys: (response.data.traffic?.processing ?? []).slice(0, 6).map(row => row.kind + ':' + row.id),
      }
      setData(response.data)
      setLoadedScope(trafficScope)
      for (const [key, event] of batch) {
        if (pendingTraffic.current.get(key) === event) pendingTraffic.current.delete(key)
      }
      if (pendingTraffic.current.size) window.dispatchEvent(new Event('crm:message-queue'))
      setError('')
    } catch (failure) {
      if (!signal?.aborted) setError(errorMessage(failure, 'Could not load the message queue.'))
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [endpoint, filters, trafficScope])

  const queueActive = Number(data?.summary.pending) > 0 || Number(data?.summary.processing) > 0
  usePoll(load, queueActive ? 3000 : 15000, { event: 'crm:message-queue' })
  useEffect(() => {
    let timer
    pendingTraffic.current.clear()
    const refresh = (event) => {
      for (const item of event?.recipients ?? [event]) {
        if (item?.id && ['broadcast', 'message'].includes(item.kind)) {
          pendingTraffic.current.set(item.kind + ':' + item.id, item)
        }
      }
      if (timer) return
      timer = window.setTimeout(() => {
        timer = undefined
        window.dispatchEvent(new Event('crm:message-queue'))
      }, 650)
    }
    const unsubscribe = subscribeToMessageQueue(channelName, refresh)
    return () => {
      window.clearTimeout(timer)
      unsubscribe()
    }
  }, [channelName])

  async function runAction() {
    setBusy(true)
    try {
      const { data: result } = await api.post(endpoint, {
        action: action.type, items: action.rows.map(({ id, kind }) => ({ id, kind })),
      })
      toast.success(action.type === 'retry' ? 'Message queued for retry.' : result.changed + ' message(s) cancelled.')
      setSelected({})
      setAction(null)
    } catch (failure) {
      toast.error(errorMessage(failure, failure.response?.status === 409
        ? 'The selected messages have changed status.' : 'Could not update the message queue.'))
      setAction(null)
    } finally {
      setBusy(false)
      window.dispatchEvent(new Event('crm:message-queue'))
    }
  }

  const rows = data?.page?.data ?? []
  const cancellable = rows.filter(canCancel)
  const selection = cancellable.filter((row) => selected[recordKey(row)])
  const currentDetail = detail && (rows.find((row) => recordKey(row) === recordKey(detail)) ?? detail)
  const organizations = Object.fromEntries((data?.organizations ?? []).map((org) => [org.owner_user_id, org.name]))
  const organizationStats = {}
  for (const { owner_id, bucket, total } of data?.perOrganization ?? []) {
    organizationStats[owner_id] ??= {}
    organizationStats[owner_id][bucket] = total
  }

  return <section className="message-queue">
    <header className="mq-header"><h1>Message Queue</h1><button type="button" className="button button-secondary" onClick={() => window.dispatchEvent(new Event('crm:message-queue'))}>Refresh</button></header>
    <div className="mq-counters" aria-busy={loading}>
      {Object.entries(statuses).map(([key, name]) => <button key={key} type="button" className="mq-panel mq-counter"
        aria-pressed={filters.status === (key === 'total' ? '' : key)}
        onClick={() => updateFilter({ status: key === 'total' || filters.status === key ? '' : key })}>
        <span>{name}</span><strong>{data ? Number(data.summary[key]).toLocaleString() : <span className="mq-skeleton" />}</strong>
      </button>)}
    </div>

    <MessageTraffic key={trafficScope} data={loadedScope === trafficScope ? data : null} onShowFailed={() => updateFilter({ status: 'failed' })} />

    {admin && data?.worker && <div className="mq-panel mq-worker">
      <strong>Database worker · {data.worker.queue}</strong>
      <span>Heartbeat {data.worker.heartbeat ? formatDate(new Date(data.worker.heartbeat * 1000).toISOString()) : 'unavailable'}</span>
      <span>Last job started {formatDate(data.worker.last_activity)}</span>
      <span>{data.worker.reserved_jobs} reserved jobs</span>
    </div>}

    {!!data?.active?.length && <section className="mq-panel mq-campaigns">
      <h2>Active broadcasts</h2>
      <div>{data.active.map((campaign) => <div key={campaign.id}>
        <span>{campaign.name} <span className="muted">{admin && organizations[campaign.owner_id]}</span></span>
        <span>{campaign.processed} / {campaign.total} processed</span>
        <div className="mq-progress" role="progressbar" aria-label={campaign.name} aria-valuemin={0}
          aria-valuemax={Number(campaign.total) || 1} aria-valuenow={Number(campaign.processed)}>
          <span style={{ width: Math.min(100, 100 * campaign.processed / Math.max(1, campaign.total)) + '%' }} />
        </div>
      </div>)}</div>
    </section>}

    {admin && Object.keys(organizationStats).length > 0 && <details className="mq-panel mq-orgs">
      <summary>Organization statistics</summary>
      <div className="mq-scroll"><table><thead><tr><th>Organization</th>{Object.entries(statuses).slice(1).map(([key, name]) => <th key={key}>{name}</th>)}</tr></thead>
        <tbody>{Object.entries(organizationStats).map(([owner, stats]) => <tr key={owner}><td>{organizations[owner]}</td>
          {Object.keys(statuses).slice(1).map((key) => <td key={key}>{Number(stats[key] ?? 0).toLocaleString()}</td>)}</tr>)}</tbody>
      </table></div>
    </details>}

    <div className="mq-panel">
      <div className="mq-filters">
        <label>Search<input className="input" type="search" value={search} onChange={(event) => setSearch(event.target.value)} maxLength={100} placeholder="Name, phone, broadcast, template" /></label>
        <label>Source<select className="input" value={filters.source} onChange={(event) => updateFilter({ source: event.target.value })}>
          <option value="">All sources</option>{Object.entries(sources).map(([key, name]) => <option key={key} value={key}>{name}</option>)}</select></label>
        {admin && <label>Organization<select className="input" value={filters.organization} onChange={(event) => updateFilter({ organization: event.target.value, account: '' })}>
          <option value="">All organizations</option>{data?.organizations.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
        <label>WhatsApp account<select className="input" value={filters.account} onChange={(event) => updateFilter({ account: event.target.value })}>
          <option value="">All accounts</option>{data?.accounts.map((item) => <option key={item.id} value={item.id}>{item.phone_number_id}</option>)}</select></label>
        {selection.length > 0 && <button className="button button-danger" type="button" onClick={() => setAction({ type: 'cancel', rows: selection })}>Cancel selected ({selection.length})</button>}
      </div>
      {error && <p className="alert alert-error" role="alert">{error}</p>}
      <div className="mq-scroll" aria-busy={loading}>
        <table><thead><tr>
          {canManage && <th><input type="checkbox" aria-label="Select all pending messages on this page" disabled={!cancellable.length}
            checked={!!cancellable.length && selection.length === cancellable.length}
            onChange={(event) => setSelected(event.target.checked ? Object.fromEntries(cancellable.map((row) => [recordKey(row), true])) : {})} /></th>}
          <th>Recipient</th><th>Source</th><th>Broadcast / Template</th><th>Status</th><th>Attempts</th><th>Scheduled</th><th>Processed</th><th>Error</th><th>Actions</th>
        </tr></thead><tbody>
          {loading && !data ? Array.from({ length: 5 }, (_, index) => <tr key={index}><td colSpan={canManage ? 10 : 9}><div className="mq-skeleton" /></td></tr>) :
            rows.map((row) => <tr key={recordKey(row)}>
              {canManage && <td>{canCancel(row) && <input type="checkbox" aria-label={'Select ' + (row.recipient || row.phone || 'message ' + row.id)}
                checked={Boolean(selected[recordKey(row)])} onChange={(event) => setSelected({ ...selected, [recordKey(row)]: event.target.checked })} />}</td>}
              <td><strong>{row.recipient || '—'}</strong><small>{row.phone || '—'}</small>{admin && <small>{organizations[row.owner_id]}</small>}</td>
              <td>{sources[row.source]}</td><td>{row.broadcast || '—'}<small>{row.template}</small></td>
              <td><span className={'mq-status mq-' + row.bucket}>{row.status === 'pending' && row.bucket === 'failed' ? 'Unconfirmed' : label(row.status)}</span></td>
              <td>{row.attempts}</td><td>{formatDate(row.scheduled_at)}</td><td>{formatDate(row.processed_at)}</td><td className="mq-error" title={row.error || undefined}>{row.error || '—'}</td>
              <td><button type="button" className="mq-link" onClick={() => setDetail(row)}>Details</button>
                {canManage && canCancel(row) && <button type="button" className="mq-link" onClick={() => setAction({ type: 'cancel', rows: [row] })}>Cancel</button>}
                {canManage && Number(row.retryable) === 1 && <button type="button" className="mq-link" onClick={() => setAction({ type: 'retry', rows: [row] })}>Retry</button>}</td>
            </tr>)}
          {!loading && !rows.length && !error && <tr><td colSpan={canManage ? 10 : 9} className="mq-empty">No messages match these filters.</td></tr>}
        </tbody></table>
      </div>
      {data && <footer className="mq-pagination page-controls">
        <button className="button button-secondary" type="button" disabled={loading || filters.page <= 1} onClick={() => updateFilter({ page: filters.page - 1 })}>Previous</button>
        <span>Page {filters.page}</span>
        <button className="button button-secondary" type="button" disabled={loading || !data.page.next_page_url} onClick={() => updateFilter({ page: filters.page + 1 })}>Next</button>
      </footer>}
    </div>

    {currentDetail && <div className="modal-backdrop" onClick={() => setDetail(null)}>
      <section className="confirm-dialog mq-detail" role="dialog" aria-modal="true" aria-label="Message details" onClick={(event) => event.stopPropagation()} onKeyDown={(event) => { if (event.key === 'Escape') setDetail(null) }}>
        <h2>Message details</h2>
        <dl>{Object.entries({
          Recipient: [currentDetail.recipient, currentDetail.phone].filter(Boolean).join(' · '), Source: sources[currentDetail.source],
          Broadcast: currentDetail.broadcast, Template: currentDetail.template, Status: currentDetail.status === 'pending' && currentDetail.bucket === 'failed' ? 'Unconfirmed' : label(currentDetail.status),
          Attempts: currentDetail.attempts, Scheduled: formatDate(currentDetail.scheduled_at), Processed: formatDate(currentDetail.processed_at),
          'WhatsApp message ID': currentDetail.provider_id, 'Error code': currentDetail.error_code, Error: currentDetail.error, Message: currentDetail.content,
        }).map(([key, value]) => value != null && value !== '' && <div key={key}><dt>{key}</dt><dd>{value}</dd></div>)}</dl>
        <button type="button" className="button button-secondary" autoFocus onClick={() => setDetail(null)}>Close</button>
      </section>
    </div>}
    <ConfirmDialog open={Boolean(action)} title={action?.type === 'retry' ? 'Retry message?' : 'Cancel pending messages?'}
      message={action?.type === 'retry' ? 'The message will be put back in the queue.' : 'Only messages still waiting to be processed will be cancelled.'}
      confirmLabel={action?.type === 'retry' ? 'Retry message' : 'Cancel messages'} busy={busy}
      onCancel={() => { if (!busy) setAction(null) }} onConfirm={runAction} />
  </section>
}
