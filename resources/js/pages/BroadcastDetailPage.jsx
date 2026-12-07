import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, router, usePage } from '@inertiajs/react'
import api, { getCachedApiResponse, invalidateApiCache } from '../api/client.js'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import Icon from '../components/common/Icon.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { errorMessage, extractList, extractPaginator, relativeTime } from '../lib/utils.js'

const PER_PAGE = 50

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

function statusTone(status) {
  if (status === 'completed_with_failures') return 'failed'
  if (status === 'completed') return 'delivered'
  if (status === 'sending') return 'sent'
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
  if (status === 'pending') return 'pending'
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
  const initialParams = { per_page: PER_PAGE, page: 1, status: '', search: '' }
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
  const request = useRef(null)

  const load = useCallback(async (page = 1, background = false, refresh = false) => {
    if (background && request.current) return
    request.current?.abort()
    const controller = new AbortController()
    request.current = controller
    const params = { per_page: PER_PAGE, page, status, search }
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
  }, [id, status, search])

  useEffect(() => {
    load()
    return () => {
      request.current?.abort()
      request.current = null
    }
  }, [load])

  useEffect(() => {
    const timer = window.setTimeout(() => setSearch(searchInput.trim()), 200)
    return () => window.clearTimeout(timer)
  }, [searchInput])

  const active = broadcast && ['sending', 'scheduled'].includes(broadcast.status)
  useEffect(() => {
    if (!active) return undefined
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible' && !busy && !loading) load(pagination.currentPage, true, true)
    }, 5000)
    return () => window.clearInterval(timer)
  }, [active, busy, loading, pagination.currentPage, load])

  const action = async (name) => {
    if (busy) return
    setBusy(name)
    try {
      const { data } = await api.post(`/api/app/broadcasts/${id}/${name}`)
      const messages = {
        send: data.status === 'scheduled' ? 'Broadcast scheduled.' : 'Broadcast queued.',
        resume: `${data.queued} failed recipient(s) queued again.`,
        'retry-pending': `${data.queued} pending recipient(s) queued again.`,
      }
      toast.success(messages[name])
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

  const pending = broadcast?.pending ?? (broadcast?.status === 'sending' ? Math.max(0, broadcast.total - broadcast.sent - broadcast.failed) : 0)
  const failed = broadcast?.failed || 0
  const showRecovery = broadcast && broadcast.status !== 'scheduled' && (pending > 0 || failed > 0)
  const exportUrl = `/api/app/broadcasts/${id}/export`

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
          {canExport && broadcast && (
            <a className="button button-secondary" href={exportUrl}><Icon name="download" size={14} /> Export CSV</a>
          )}
          {canDelete && broadcast && (
            <button type="button" className="button button-danger" disabled={Boolean(busy) || broadcast.status === 'sending'} onClick={() => setConfirmDelete(true)}>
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
          {showRecovery && (
            <div className="bcd-recovery">
              <span>{pending} pending · {failed} failed</span>
              <div className="bcd-actions">
                {canSend && pending > 0 && <button type="button" className="button button-sm button-secondary" disabled={Boolean(busy)} onClick={() => action('retry-pending')}>Resume pending</button>}
                {canSend && failed > 0 && <button type="button" className="button button-sm button-secondary" disabled={Boolean(busy)} onClick={() => action('resume')}>Retry failed</button>}
              </div>
            </div>
          )}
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
                {['pending', 'sent', 'delivered', 'read', 'replied', 'failed', 'skipped'].map((item) => <option key={item} value={item}>{item}</option>)}
              </select>
              {canExport && <a className="button button-sm button-secondary" href={exportUrl}><Icon name="download" size={14} /> Export CSV</a>}
            </div>
          </header>
          <div className="bc-table-wrap bcd-table-wrap">
            <table className="bc-table bcd-table">
              <thead>
                <tr><th>#</th><th>Contact</th><th>Phone</th><th>Status</th><th>Sent</th><th>Error</th></tr>
              </thead>
              <tbody>
                {recipients.map((item, index) => {
                  const name = item.contact?.name || ''
                  const initials = name ? name.trim().charAt(0).toUpperCase() : '—'
                  return (
                    <tr key={item.id}>
                      <td className="bcd-serial">{(pagination.currentPage - 1) * PER_PAGE + index + 1}</td>
                      <td>
                        <div className="bcd-contact">
                          <span className={`bcd-avatar${name ? ' bcd-avatar-named' : ''}`} aria-hidden="true">{initials}</span>
                          <span>{name || '—'}</span>
                        </div>
                      </td>
                      <td className="bcd-phone">{item.contact?.phone || item.contact?.phone_normalized || '—'}</td>
                      <td><span className={`bcd-status bcd-status-${recipientTone(item.status)}`}>{item.status}</span></td>
                      <td>{item.sent_at ? relativeTime(item.sent_at) : '—'}</td>
                      <td className="bcd-error" title={item.error || ''}>{item.error || '—'}</td>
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
          <footer className="bcd-table-footer">
            <span>Showing {recipients.length} of {pagination.total} recipients</span>
            <div className="bcd-pagination">
              <button type="button" className="button button-sm button-secondary" disabled={pagination.currentPage <= 1 || Boolean(busy)} onClick={() => load(pagination.currentPage - 1)}>Previous</button>
              <span>Page {pagination.currentPage} of {pagination.lastPage}</span>
              <button type="button" className="button button-sm button-secondary" disabled={pagination.currentPage >= pagination.lastPage || Boolean(busy)} onClick={() => load(pagination.currentPage + 1)}>Next</button>
            </div>
          </footer>
        </section>
      )}

      <ConfirmDialog
        open={confirmDelete}
        title="Delete broadcast?"
        message="Delete this broadcast and its recipient history?"
        confirmLabel="Delete"
        busy={busy === 'delete'}
        onCancel={() => setConfirmDelete(false)}
        onConfirm={remove}
      />
    </div>
  )
}
