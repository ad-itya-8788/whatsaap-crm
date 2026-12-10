import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, router, usePage } from '@inertiajs/react'
import api, { getCachedApiResponse, invalidateApiCache } from '../api/client.js'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import Icon from '../components/common/Icon.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { errorMessage, extractList, extractPaginator, relativeTime } from '../lib/utils.js'

const PAGE_SIZES = [25, 50, 100]

const STATS = [
  { label: 'Total', key: 'total', icon: 'users', tone: 'total' },
  { label: 'Sent', key: 'sent', icon: 'send', tone: 'sent' },
  { label: 'Delivered', key: 'delivered', icon: 'checkCircle', tone: 'delivered' },
  { label: 'Read', key: 'read', icon: 'eye', tone: 'read' },
  { label: 'Replied', key: 'replied', icon: 'reply', tone: 'replied' },
  { label: 'Failed', key: 'failed', icon: 'alertCircle', tone: 'failed' },
]

const FUNNEL = [
  { label: 'Sent', key: 'sent', tone: 'sent' },
  { label: 'Delivered', key: 'delivered', tone: 'delivered' },
  { label: 'Read', key: 'read', tone: 'read' },
  { label: 'Replied', key: 'replied', tone: 'replied' },
]

function percent(value, total) {
  return total > 0 ? Math.round((Number(value || 0) / total) * 100) : 0
}

function duration(seconds) {
  const value = Math.max(0, Number(seconds || 0))
  const hours = Math.floor(value / 3600)
  const minutes = Math.floor((value % 3600) / 60)
  const remainder = Math.floor(value % 60)
  return hours > 0 ? `${hours}h ${minutes}m` : minutes > 0 ? `${minutes}m ${remainder}s` : `${remainder}s`
}

function statusTone(status) {
  if (status === 'completed_with_failures') return 'failed'
  if (status === 'completed') return 'delivered'
  if (status === 'sending') return 'sent'
  if (status === 'queued') return 'pending'
  if (status === 'paused' || status === 'stalled') return 'pending'
  if (status === 'scheduled') return 'pending'
  if (status === 'failed') return 'failed'
  return 'neutral'
}

function recipientTone(status) {
  if (status === 'failed') return 'failed'
  if (status === 'replied') return 'replied'
  if (status === 'read') return 'read'
  if (status === 'delivered') return 'delivered'
  if (status === 'sent') return 'sent'
  if (status === 'pending' || status === 'queued' || status === 'processing') return 'pending'
  return 'neutral'
}

function DeliveryFunnel({ broadcast }) {
  const total = Number(broadcast?.total || 0)

  return (
    <section className="dash-card bcd-panel bcd-funnel">
      <div className="bcd-panel-heading">
        <h2>Delivery funnel</h2>
        <p>Cumulative progress against all recipients</p>
      </div>
      <ul>
        {FUNNEL.map((step) => {
          const value = Number(broadcast?.[step.key] || 0)
          const valuePercent = percent(value, total)
          return (
            <li key={step.key}>
              <span className="bcd-funnel-label">{step.label}</span>
              <span className="bcd-track" aria-hidden="true">
                <span className={`bcd-fill bcd-tone-${step.tone}`} style={{ width: `${valuePercent}%` }} />
              </span>
              <span className="bcd-funnel-value">
                <strong>{value}</strong>
                <small>{valuePercent}%</small>
              </span>
            </li>
          )
        })}
      </ul>
    </section>
  )
}

function DeliveryOverview({ broadcast }) {
  const total = Number(broadcast?.total || 0)
  const replied = Number(broadcast?.replied || 0)
  const readOnly = Math.max(0, Number(broadcast?.read || 0) - replied)
  const deliveredOnly = Math.max(0, Number(broadcast?.delivered || 0) - Number(broadcast?.read || 0))
  const sentOnly = Math.max(0, Number(broadcast?.sent || 0) - Number(broadcast?.delivered || 0))
  const failed = Number(broadcast?.failed || 0)
  const pending = Math.max(0, total - replied - readOnly - deliveredOnly - sentOnly - failed)
  const legend = [
    { label: 'Replied', value: replied, tone: 'replied' },
    { label: 'Read', value: readOnly, tone: 'read' },
    { label: 'Delivered', value: deliveredOnly, tone: 'delivered' },
    { label: 'Sent', value: sentOnly, tone: 'sent' },
    { label: 'Failed', value: failed, tone: 'failed' },
    { label: 'Pending', value: pending, tone: 'pending' },
  ]
  const circumference = 2 * Math.PI * 42
  let offset = 0
  const slices = legend.map((item) => {
    const length = total > 0 ? (item.value / total) * circumference : 0
    const slice = { ...item, length, start: offset }
    offset += length
    return slice
  }).filter((item) => item.length > 0)

  return (
    <section className="dash-card bcd-panel bcd-overview">
      <div className="bcd-panel-heading">
        <h2>Delivery overview</h2>
        <p>Mutually exclusive recipient statuses</p>
      </div>
      <div className="bcd-overview-body">
        <div className="bcd-donut" role="img" aria-label={`${total} recipients in delivery overview`}>
          <svg viewBox="0 0 100 100" aria-hidden="true">
            <circle className="bcd-donut-track" cx="50" cy="50" r="42" />
            {slices.map((item) => (
              <circle
                key={item.label}
                className="bcd-donut-slice"
                cx="50"
                cy="50"
                r="42"
                transform="rotate(-90 50 50)"
                style={{
                  stroke: `var(--bcd-${item.tone})`,
                  strokeDasharray: `${item.length} ${circumference - item.length}`,
                  strokeDashoffset: -item.start,
                }}
              />
            ))}
          </svg>
          <div className="bcd-donut-center">
            <strong>{total}</strong>
            <small>Recipients</small>
          </div>
        </div>
        <ul className="bcd-legend">
          {legend.map((item) => (
            <li key={item.label}>
              <span className={`bcd-dot bcd-tone-${item.tone}`} aria-hidden="true" />
              <span>{item.label}</span>
              <strong>{item.value}</strong>
              <small>{percent(item.value, total)}%</small>
            </li>
          ))}
        </ul>
      </div>
    </section>
  )
}

export default function BroadcastDetailPage() {
  const { user } = useAuth()
  const canSend = hasPermission(user, 'broadcasts', 'send')
  const canDelete = hasPermission(user, 'broadcasts', 'delete')
  const canExport = hasPermission(user, 'broadcasts', 'export')
  const { id } = usePage().props
  const toast = useToast()
  const [perPage, setPerPage] = useState(50)
  const initialParams = { per_page: perPage, page: 1, status: '', search: '' }
  const cachedBroadcast = getCachedApiResponse(`/api/app/broadcasts/${id}`, { params: initialParams })
  const [broadcast, setBroadcast] = useState(() => cachedBroadcast?.data?.broadcast ?? null)
  const [recipients, setRecipients] = useState(() => extractList(cachedBroadcast?.data?.recipients))
  const [pagination, setPagination] = useState(() => cachedBroadcast
    ? extractPaginator(cachedBroadcast.data.recipients)
    : { currentPage: 1, lastPage: 1, total: 0 })
  const [status, setStatus] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(() => !cachedBroadcast)
  const [busy, setBusy] = useState('')
  const [confirmDelete, setConfirmDelete] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [progress, setProgress] = useState(null)
  const [progressError, setProgressError] = useState('')
  const request = useRef(null)
  const progressRequest = useRef(null)
  const lastActivityKey = useRef('')

  const load = useCallback(async (page = 1, background = false, refresh = false) => {
    if (background && request.current) return
    request.current?.abort()
    const controller = new AbortController()
    request.current = controller
    const params = { per_page: perPage, page, status, search }
    if (refresh) invalidateApiCache(`/api/app/broadcasts/${id}`)
    const cached = getCachedApiResponse(`/api/app/broadcasts/${id}`, { params })
    if (!background) {
      setError('')
      if (cached) {
        setBroadcast(cached.data.broadcast)
        setRecipients(extractList(cached.data.recipients))
        setPagination(extractPaginator(cached.data.recipients))
      }
      setLoading(!cached)
    }
    try {
      const { data } = await api.get(`/api/app/broadcasts/${id}`, {
        params,
        signal: controller.signal,
      })
      if (controller.signal.aborted) return
      setError('')
      setBroadcast(data.broadcast)
      setRecipients(extractList(data.recipients))
      setPagination(extractPaginator(data.recipients))
    } catch (requestError) {
      if (!controller.signal.aborted && requestError.code !== 'ERR_CANCELED' && !background) {
        setError(errorMessage(requestError, 'Unable to load this broadcast.'))
      }
    } finally {
      if (request.current === controller) {
        request.current = null
        setLoading(false)
      }
    }
  }, [id, perPage, status, search])

  useEffect(() => {
    load()
    return () => {
      request.current?.abort()
      request.current = null
      progressRequest.current?.abort()
      progressRequest.current = null
    }
  }, [load])

  useEffect(() => {
    const timer = window.setTimeout(() => setSearch(searchInput.trim()), 200)
    return () => window.clearTimeout(timer)
  }, [searchInput])

  const active = broadcast && ['queued', 'sending', 'scheduled', 'paused', 'stalled'].includes(broadcast.status)
  useEffect(() => {
    let disposed = false
    const updateProgress = async () => {
      if (disposed || document.visibilityState !== 'visible' || progressRequest.current) return
      const controller = new AbortController()
      progressRequest.current = controller
      try {
        const { data } = await api.get(`/api/app/broadcasts/${id}/progress`, { signal: controller.signal })
        if (disposed || controller.signal.aborted) return
        setProgress(data)
        setProgressError('')
        setBroadcast((current) => current ? {
          ...current,
          status: data.status,
          sent: data.counts.sent,
          delivered: data.counts.delivered,
          read: data.counts.read,
          replied: data.counts.replied,
          failed: data.counts.failed,
          pending: data.counts.pending,
          processing: data.counts.processing,
        } : current)
        const activityKey = data.activity?.[0]
          ? `${data.activity[0].id}:${data.activity[0].updated_at}:${data.activity[0].status}`
          : ''
        if (activityKey && activityKey !== lastActivityKey.current) {
          lastActivityKey.current = activityKey
          if (!busy && !loading) load(pagination.currentPage, true, true)
        }
      } catch (requestError) {
        if (!disposed && !controller.signal.aborted && requestError.code !== 'ERR_CANCELED') {
          setProgressError(errorMessage(requestError, 'Live campaign status is temporarily unavailable.'))
        }
      } finally {
        if (progressRequest.current === controller) progressRequest.current = null
      }
    }
    updateProgress()
    const timer = active ? window.setInterval(updateProgress, 2500) : null
    return () => {
      disposed = true
      if (timer) window.clearInterval(timer)
      progressRequest.current?.abort()
      progressRequest.current = null
    }
  }, [active, id, busy, loading, pagination.currentPage, load])

  const action = async (name) => {
    if (busy) return
    let payload
    if (name === 'send' && broadcast?.audience?.type === 'csv' && !broadcast?.audience?.opt_in_confirmed) {
      if (!window.confirm('Confirm that every imported recipient has explicitly opted in to WhatsApp messages.')) return
      payload = { opt_in_confirmed: true }
    }
    setBusy(name)
    try {
      const { data } = await api.post(`/api/app/broadcasts/${id}/${name}`, payload)
      const messages = {
        send: data.status === 'scheduled' ? 'Broadcast scheduled.' : 'Broadcast queued.',
        resume: `${data.queued} failed recipient(s) queued again.`,
        'retry-pending': `${data.queued} pending recipient(s) queued again.`,
        pause: data.paused ? 'Campaign paused. In-flight sends may finish.' : 'Campaign is not active.',
        'resume-campaign': `${data.queued} recipient(s) queued to resume.`,
        cancel: data.cancelled ? 'Remaining recipients cancelled.' : 'Campaign is not active.',
      }
      if ((name === 'pause' || name === 'cancel') && !Object.values(data)[0]) toast.error(messages[name])
      else toast.success(messages[name])
      await load(pagination.currentPage)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to update this broadcast.'))
    } finally {
      setBusy('')
    }
  }

  const remove = async () => {
    if (busy) return
    setBusy('delete')
    try {
      await api.delete(`/api/app/broadcasts/${id}`)
      toast.success('Broadcast deleted.')
      router.visit('/broadcasts')
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to delete this broadcast.'))
    } finally {
      setBusy('')
    }
  }

  const pending = progress?.counts?.pending ?? broadcast?.pending ?? 0
  const failed = broadcast?.failed || 0
  const running = broadcast && ['queued', 'sending'].includes(broadcast.status)
  const canResumeCampaign = broadcast && ['paused', 'stalled'].includes(broadcast.status)
  const exportParams = new URLSearchParams({ format: 'xlsx' })
  if (status) exportParams.set('status', status)
  if (search) exportParams.set('search', search)
  const exportUrl = `/api/app/broadcasts/${id}/export${exportParams.toString() ? `?${exportParams.toString()}` : ''}`

  return (
    <div className="dash-page bcd-page">
      <header className="dash-header bcd-header">
        <div className="bcd-title-group">
          <Link className="bcd-back" href="/broadcasts" aria-label="Back to broadcasts" title="Back to broadcasts"><Icon name="back" size={16} /></Link>
          <div>
            <h1>Broadcast Details</h1>
            <p>Monitor delivery, engagement, and recipient activity for this campaign.</p>
          </div>
        </div>
        <div className="bcd-actions">
          <button type="button" className="button button-secondary" disabled={loading} onClick={() => load(pagination.currentPage, false, true)}>
            <Icon name="refresh" size={14} /> Refresh
          </button>
          {canSend && broadcast?.status === 'draft' && (
            <button type="button" className="button button-primary" disabled={Boolean(busy)} onClick={() => action('send')}>
              <Icon name="send" size={14} /> Send now
            </button>
          )}
          {canSend && running && (
            <button type="button" className="button button-secondary" disabled={Boolean(busy)} onClick={() => action('pause')}>
              Pause
            </button>
          )}
          {canSend && canResumeCampaign && (
            <button type="button" className="button button-primary" disabled={Boolean(busy)} onClick={() => action('resume-campaign')}>
              Resume campaign
            </button>
          )}
          {canSend && (running || ['scheduled', 'paused', 'stalled'].includes(broadcast?.status)) && (
            <button type="button" className="button button-danger" disabled={Boolean(busy)} onClick={() => setConfirmCancel(true)}>
              Cancel remaining
            </button>
          )}
          {canExport && broadcast && (
            <a className="button button-secondary" href={exportUrl}><Icon name="download" size={14} /> Export Excel</a>
          )}
          {canDelete && broadcast && (
            <button type="button" className="button button-danger" disabled={Boolean(busy)} onClick={() => setConfirmDelete(true)}>
              <Icon name="trash" size={14} /> Delete
            </button>
          )}
        </div>
      </header>

      {error && <div className="alert alert-error">{error} <button type="button" className="link-button" onClick={() => load(pagination.currentPage, false, true)}>Retry</button></div>}
      {!broadcast && loading && (
        <div className="loading-state loading-state--orange bcd-loading" role="status" aria-label="Loading broadcast">
          <span className="loading-state__ring"><Icon name="megaphone" /></span>
          <span className="loading-state__title">Loading Broadcasts</span>
          <span className="loading-state__message">Preparing your campaign details.</span>
        </div>
      )}

      {broadcast && (
        <section className="dash-card bcd-summary">
          <div className="bcd-campaign">
            <span className="bcd-campaign-icon"><Icon name="template" size={20} /></span>
            <div className="bcd-campaign-text">
              <div className="bcd-campaign-title">
                <h2>{broadcast.name}</h2>
                <span className={`bcd-status bcd-status-${statusTone(broadcast.status)}`}>{broadcast.status.replaceAll('_', ' ')}</span>
              </div>
              <p>Campaign summary</p>
            </div>
          </div>
          <div className="bcd-summary-details">
            <div className="bcd-summary-item">
              <small>Template</small>
              <strong>{broadcast.template?.name || broadcast.template_name || 'Unavailable'}</strong>
            </div>
            <div className="bcd-summary-item">
              <small>Recipients</small>
              <strong>{broadcast.total || 0}</strong>
            </div>
            <div className="bcd-summary-item">
              <small>{broadcast.status === 'completed' ? 'Completed' : 'Created'}</small>
              <strong>{relativeTime(broadcast.status === 'completed' ? broadcast.updated_at : broadcast.created_at) || '—'}</strong>
            </div>
          </div>
          {broadcast.last_error && (
            <div className="bcd-warning" role="alert">{broadcast.last_error}</div>
          )}
          {progress?.warning && (
            <div className="bcd-warning" role="status">{progress.warning}</div>
          )}
          {progressError && <div className="bcd-warning" role="status">{progressError}</div>}
          {broadcast && (pending > 0 || failed > 0) && (
            <div className="bcd-recovery">
              <span>{pending} pending · {progress?.counts?.processing ?? broadcast.processing ?? 0} processing · {failed} failed</span>
              <div className="bcd-actions">
                {canSend && canResumeCampaign && pending > 0 && <button type="button" className="button button-sm button-secondary" disabled={Boolean(busy)} onClick={() => action('resume-campaign')}>Resume pending</button>}
                {canSend && failed > 0 && <button type="button" className="button button-sm button-secondary" disabled={Boolean(busy)} onClick={() => action('resume')}>Retry failed</button>}
              </div>
            </div>
          )}
        </section>
      )}

      {broadcast && (
        <section className="dash-card bcd-monitor" aria-label="Live campaign progress">
          <div className="bcd-monitor-heading">
            <div>
              <h2>Live campaign progress</h2>
              <p>{progress?.counts?.processed ?? 0} of {broadcast.total || 0} recipients processed</p>
            </div>
            <span className={`bcd-worker bcd-worker-${progress?.worker?.status || 'unknown'}`}>
              <span className="bcd-live-dot" />
              Worker {progress?.worker?.status || 'checking'}
            </span>
          </div>
          <div
            className="bcd-progress-track"
            role="progressbar"
            aria-valuenow={Number(progress?.progress_percent || 0)}
            aria-valuemin="0"
            aria-valuemax="100"
            aria-label="Recipients processed"
          >
            <span className="bcd-progress-fill" style={{ width: `${Math.min(100, Number(progress?.progress_percent || 0))}%` }} />
          </div>
          <div className="bcd-monitor-counts">
            <span><strong>{progress?.counts?.processed ?? 0}</strong> processed</span>
            <span><strong>{pending}</strong> pending</span>
            <span><strong>{progress?.counts?.processing ?? 0}</strong> processing</span>
            <span><strong>{broadcast.sent || 0}</strong> accepted</span>
            <span><strong>{broadcast.delivered || 0}</strong> delivered</span>
            <span><strong>{broadcast.read || 0}</strong> read</span>
            <span><strong>{failed}</strong> failed</span>
            <span><strong>{Number(progress?.messages_per_second || 0).toFixed(2)}</strong>/sec</span>
            <span><strong>{duration(progress?.elapsed_seconds)}</strong> elapsed</span>
            <span><strong>{progress?.eta_seconds == null ? '—' : duration(progress.eta_seconds)}</strong> remaining</span>
          </div>
          <div className="bcd-monitor-foot">
            <span>Last activity: {relativeTime(progress?.last_processed_at) || '—'}</span>
            <span>Last API acceptance: {relativeTime(progress?.last_accepted_at) || '—'}</span>
            <span>{progress?.worker?.heartbeat_at ? `Worker heartbeat ${relativeTime(new Date(progress.worker.heartbeat_at * 1000).toISOString())}` : 'No recent worker heartbeat'}</span>
          </div>
        </section>
      )}

      {broadcast && (
        <section className="bcd-stats" aria-label="Broadcast statistics">
          {STATS.map((item) => {
            const value = Number(broadcast?.[item.key] || 0)
            return (
              <article className="dash-card bcd-stat" key={item.key}>
                <div className="bcd-stat-head">
                  <span className={`bcd-stat-icon bcd-tone-${item.tone}`}><Icon name={item.icon} size={15} /></span>
                  <span className="bcd-stat-label">{item.label}</span>
                </div>
                <div className="bcd-stat-value">
                  <strong>{value}</strong>
                  <small>{item.key === 'total' ? 'All recipients' : `${percent(value, Number(broadcast?.total || 0))}%`}</small>
                </div>
              </article>
            )
          })}
        </section>
      )}

      {broadcast && (
        <section className="dash-card bcd-activity">
          <div className="bcd-panel-heading">
            <h2>Recent recipient activity</h2>
            <p>Latest recipient state changes from the database</p>
          </div>
          {!progress?.activity?.length ? (
            <div className="bcd-table-state">No recipient processing activity yet.</div>
          ) : (
            <ul className="bcd-activity-list">
              {progress.activity.map((item) => (
                <li key={item.id}>
                  <span className={`bcd-activity-icon bcd-tone-${recipientTone(item.status)}`}>
                    {item.status === 'processing' ? <Icon name="refresh" size={13} className="bcd-processing-icon" /> : item.status === 'failed' ? <Icon name="alertCircle" size={13} /> : <Icon name="checkCircle" size={13} />}
                  </span>
                  <span className="bcd-activity-recipient">
                    <strong>{item.name || item.phone || 'Unknown recipient'}</strong>
                    <small>{item.name ? item.phone : item.status === 'processing' ? 'Processing' : ''}</small>
                  </span>
                  <span className={`bcd-status bcd-status-${recipientTone(item.status)}`}>{item.status}</span>
                  <span className="bcd-activity-attempt">Attempt {item.attempt_count || 0}</span>
                  <time>{relativeTime(item.updated_at) || '—'}</time>
                  {item.error && <details className="bcd-activity-error"><summary>Error details</summary><p>{item.error}</p></details>}
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {broadcast && (
        <div className="bcd-analytics">
          <DeliveryFunnel broadcast={broadcast} />
          <DeliveryOverview broadcast={broadcast} />
        </div>
      )}

      {broadcast && (
        <section className="dash-card bcd-recipients">
          <header className="bcd-recipients-header">
            <div>
              <h2>Recipients <span className="bcd-count">{pagination.total}</span></h2>
              <p>Search and review delivery results for this broadcast.</p>
            </div>
            <div className="bcd-filters">
              <label className="search-wrap bcd-search">
                <Icon name="search" size={14} />
                <input
                  className="input search-input"
                  type="search"
                  value={searchInput}
                  onChange={(event) => setSearchInput(event.target.value)}
                  placeholder="Search name or phone"
                  aria-label="Search recipients"
                />
              </label>
              <select className="input bc-filter bcd-filter" aria-label="Filter recipients by status" value={status} onChange={(event) => setStatus(event.target.value)}>
                <option value="">All statuses</option>
                {['pending', 'queued', 'processing', 'sent', 'delivered', 'read', 'replied', 'failed', 'skipped'].map((item) => <option key={item} value={item}>{item}</option>)}
              </select>
              <select className="input bc-filter bcd-filter" aria-label="Recipients per page" value={perPage} onChange={(event) => setPerPage(Number(event.target.value))}>
                {PAGE_SIZES.map((size) => <option key={size} value={size}>{size} per page</option>)}
              </select>
              {canExport && <a className="button button-sm button-secondary" href={exportUrl}><Icon name="download" size={14} /> Export Excel</a>}
            </div>
          </header>
          <div className="bcd-table-footer">
            <span aria-live="polite">
              {loading ? 'Loading recipients…' : recipients.length
                ? `Showing ${(pagination.currentPage - 1) * perPage + 1}–${(pagination.currentPage - 1) * perPage + recipients.length} of ${pagination.total} recipients`
                : `Showing 0 of ${pagination.total} recipients`}
            </span>
            <nav className="bcd-pagination page-controls" aria-label="Recipient pages">
              <button type="button" className="button button-sm button-secondary" disabled={loading || Boolean(busy) || pagination.currentPage <= 1} onClick={() => load(pagination.currentPage - 1)}>Previous</button>
              <span>Page {pagination.currentPage} of {pagination.lastPage}</span>
              <button type="button" className="button button-sm button-secondary" disabled={loading || Boolean(busy) || pagination.currentPage >= pagination.lastPage} onClick={() => load(pagination.currentPage + 1)}>Next</button>
            </nav>
          </div>
          <div className="bc-table-wrap bcd-table-wrap" aria-busy={loading}>
            <table className="bc-table bcd-table">
              <thead>
                <tr><th>#</th><th>Contact</th><th>Phone</th><th>Status</th><th>Attempt</th><th>Updated</th><th>Error</th></tr>
              </thead>
              <tbody>
                {!loading && recipients.map((item, index) => {
                  const name = item.contact?.name || ''
                  const initials = name ? name.trim().charAt(0).toUpperCase() : '—'
                  return (
                    <tr key={item.id}>
                      <td className="bcd-serial">{(pagination.currentPage - 1) * perPage + index + 1}</td>
                      <td>
                        <div className="bcd-contact">
                          <span className={`bcd-avatar${name ? ' bcd-avatar-named' : ''}`} aria-hidden="true">{initials}</span>
                          <span>{name || '—'}</span>
                        </div>
                      </td>
                      <td className="bcd-phone">{item.contact?.phone || item.contact?.phone_normalized || '—'}</td>
                      <td><span className={`bcd-status bcd-status-${recipientTone(item.status)}`}>{item.status}</span></td>
                      <td>{item.attempt_count || 0}</td>
                      <td>{relativeTime(item.updated_at) || '—'}</td>
                      <td className="bcd-error">
                        {item.error ? <details><summary>Error details</summary><p>{item.error}</p></details> : '—'}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
            {loading ? (
              <div className="loading-state loading-state--orange loading-state--compact" role="status" aria-label="Loading recipients">
                <span className="loading-state__ring"><Icon name="megaphone" /></span>
                <span className="loading-state__title">Loading recipients</span>
              </div>
            ) : !recipients.length ? (
              <div className="bcd-table-state">No recipients matched.</div>
            ) : null}
          </div>
        </section>
      )}

      <ConfirmDialog
        open={confirmDelete}
        title="Delete broadcast?"
        message="Delete this broadcast and cancel its pending messages? Delivery history stays available in Message Queue."
        confirmLabel="Delete"
        busy={busy === 'delete'}
        onCancel={() => setConfirmDelete(false)}
        onConfirm={remove}
      />
      <ConfirmDialog
        open={confirmCancel}
        title="Cancel remaining recipients?"
        message="Queued recipients will be skipped. Messages already being sent may finish."
        confirmLabel="Cancel campaign"
        busy={busy === 'cancel'}
        onCancel={() => setConfirmCancel(false)}
        onConfirm={async () => {
          setConfirmCancel(false)
          await action('cancel')
        }}
      />
    </div>
  )
}
