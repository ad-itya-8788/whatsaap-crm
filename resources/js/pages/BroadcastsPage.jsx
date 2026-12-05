import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, router } from '@inertiajs/react'
import api, { getCachedApiResponse } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { errorMessage, extractList, extractPaginator } from '../lib/utils.js'

const ACTIVE = ['sending', 'scheduled']

function statusBadge(status) {
  if (status === 'completed' || status === 'sent') return 'completed'
  if (status === 'failed') return 'failed'
  if (status === 'sending') return 'running'
  if (status === 'scheduled') return 'scheduled'
  return 'draft'
}

function statusLabel(status) {
  if (status === 'sending') return 'Running'
  return status.charAt(0).toUpperCase() + status.slice(1)
}

function RateCell({ value, total, read = false }) {
  const percent = total ? Math.min(100, Math.round((value / total) * 100)) : 0
  return (
    <div className="bc-rate">
      <span className="bc-progress" aria-hidden="true"><span className={`bc-progress-bar${read ? ' bc-progress-read' : ''}`} style={{ width: `${percent}%` }} /></span>
      <small>{percent}%</small>
    </div>
  )
}

export default function BroadcastsPage() {
  const { user } = useAuth()
  const canCreate = hasPermission(user, 'broadcasts', 'create')
  const canDelete = hasPermission(user, 'broadcasts', 'delete')
  const toast = useToast()
  const cachedBroadcasts = getCachedApiResponse('/api/app/broadcasts', { params: { per_page: 50, page: 1 } })
  const [items, setItems] = useState(() => extractList(cachedBroadcasts?.data))
  const [pagination, setPagination] = useState(() => cachedBroadcasts
    ? extractPaginator(cachedBroadcasts.data)
    : { currentPage: 1, lastPage: 1, total: 0 })
  const [loading, setLoading] = useState(() => !cachedBroadcasts)
  const [error, setError] = useState('')
  const [summary, setSummary] = useState(() => cachedBroadcasts?.data?.summary || null)
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const request = useRef(null)

  const load = useCallback(async (page = 1, background = false) => {
    if (background && request.current) return
    request.current?.abort()
    const controller = new AbortController()
    request.current = controller
    const params = {
      per_page: 50,
      page,
      ...(search ? { search } : {}),
      ...(status ? { status } : {}),
    }
    const cached = getCachedApiResponse('/api/app/broadcasts', { params })
    if (!background) {
      if (cached) {
        setItems(extractList(cached.data))
        setPagination(extractPaginator(cached.data))
        if (cached.data?.summary) setSummary(cached.data.summary)
      }
      setLoading(true)
    }
    if (!background) setError('')
    try {
      const { data } = await api.get('/api/app/broadcasts', { params, signal: controller.signal })
      if (controller.signal.aborted) return
      setError('')
      setItems(extractList(data))
      setPagination(extractPaginator(data))
      if (data?.summary) setSummary(data.summary)
    } catch (requestError) {
      if (!background && requestError.code !== 'ERR_CANCELED') {
        setError(errorMessage(requestError, 'Unable to load broadcasts.'))
      }
    } finally {
      if (request.current === controller) {
        request.current = null
        setLoading(false)
      }
    }
  }, [search, status])

  useEffect(() => {
    load()
    return () => {
      request.current?.abort()
      request.current = null
    }
  }, [load])

  useEffect(() => {
    const nextSearch = searchInput.trim()
    if (nextSearch === search) return undefined
    const timer = window.setTimeout(() => {
      setPagination((current) => ({ ...current, currentPage: 1 }))
      setSearch(nextSearch)
    }, 250)
    return () => window.clearTimeout(timer)
  }, [searchInput, search])

  const polling = items.some((item) => ACTIVE.includes(item.status))

  useEffect(() => {
    if (!polling) return undefined
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') load(pagination.currentPage, true)
    }, 5000)
    return () => window.clearInterval(timer)
  }, [polling, pagination.currentPage, load])

  const remove = async (item) => {
    if (!window.confirm(`Delete broadcast "${item.name}"? Recipient history will be removed.`)) return
    try {
      await api.delete(`/api/app/broadcasts/${item.id}`)
      toast.success('Broadcast deleted.')
      load(pagination.currentPage)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to delete broadcast.'))
    }
  }

  const summaryCards = [
    { key: 'total', label: 'Total broadcasts', icon: 'megaphone' },
    { key: 'scheduled', label: 'Scheduled', icon: 'clock' },
    { key: 'running', label: 'Running', icon: 'send' },
    { key: 'completed', label: 'Completed', icon: 'checks' },
    { key: 'failed', label: 'Failed', icon: 'alert' },
  ]
  const number = (value) => new Intl.NumberFormat().format(Number(value) || 0)
  const hasFilters = Boolean(searchInput.trim() || status)

  return (
    <div className="dash-page">
      <header className="dash-header">
        <div>
          <h1>Broadcasts</h1>
          <p>Send approved templates to a targeted audience.</p>
        </div>
        {canCreate && <Link className="button button-primary" href="/broadcasts/new"><Icon name="plus" size={15} /> New broadcast</Link>}
      </header>

      {error ? (
        <div className="alert alert-error">
          <span>{error}</span>
          <button type="button" className="button button-sm button-secondary" onClick={() => load(pagination.currentPage)}>Retry</button>
        </div>
      ) : null}

      <div className="bc-summary-grid" aria-label="Broadcast summary">
        {summaryCards.map((card) => (
          <div className="bc-summary-card" key={card.key}>
            <span className="bc-summary-icon"><Icon name={card.icon} size={16} /></span>
            <span className="bc-summary-copy">
              <span>{card.label}</span>
              <strong>
                {summary ? number(summary[card.key]) : loading ? <span className="spinner-sm" role="status" aria-label="Loading count" /> : '—'}
              </strong>
            </span>
          </div>
        ))}
      </div>

      <section className="dash-card">
        <div className="bc-list-toolbar">
          <span className="bc-list-count" aria-live="polite">
            {number(pagination.total)} {Number(pagination.total) === 1 ? 'broadcast' : 'broadcasts'}
            {loading && <span className="spinner-sm" role="status" aria-label="Updating broadcasts" />}
          </span>
          <div className="bc-list-controls">
            <label className="search-wrap bc-search">
              <Icon name="search" size={15} />
              <input
                className="input"
                type="search"
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                placeholder="Search broadcasts..."
                aria-label="Search broadcasts"
              />
            </label>
            <select
              className="select bc-status-filter"
              value={status}
              onChange={(event) => {
                setPagination((current) => ({ ...current, currentPage: 1 }))
                setStatus(event.target.value)
              }}
              aria-label="Filter broadcasts by status"
            >
              <option value="">All statuses</option>
              <option value="draft">Draft</option>
              <option value="scheduled">Scheduled</option>
              <option value="sending">Running</option>
              <option value="sent">Sent</option>
              <option value="completed">Completed</option>
              <option value="failed">Failed</option>
            </select>
            {hasFilters && (
              <button
                type="button"
                className="button button-sm button-ghost"
                onClick={() => {
                  setSearchInput('')
                  setSearch('')
                  setStatus('')
                  setPagination((current) => ({ ...current, currentPage: 1 }))
                }}
              >
                Clear filters
              </button>
            )}
          </div>
        </div>
        {loading || items.length ? (
          <div className="bc-table-wrap">
            <table className="bc-table">
              <thead>
                <tr>
                  <th>Name</th><th className="bc-col-medium">Template</th><th className="bc-col-small">Recipients</th>
                  <th className="bc-col-large">Delivery</th><th className="bc-col-large">Read</th>
                  <th>Status</th><th className="bc-col-small">Date</th><th />
                </tr>
              </thead>
              <tbody>
                {loading && !items.length ? (
                  <tr>
                    <td colSpan="8">
                      <div className="loading-state loading-state--compact" role="status" aria-label="Loading broadcasts">
                        <span className="loading-state__ring" aria-hidden="true" />
                        <span className="loading-state__title">Loading Broadcasts</span>
                      </div>
                    </td>
                  </tr>
                ) : items.map((item) => (
                  <tr key={item.id} className="bc-campaign-row" onClick={(event) => {
                    if (!event.target.closest('a, button')) router.visit(`/broadcasts/${item.id}`)
                  }}>
                    <td><Link href={`/broadcasts/${item.id}`}><strong>{item.name}</strong></Link></td>
                    <td className="bc-col-medium">{item.template?.name || item.template_name || '—'}</td>
                    <td className="bc-col-small">{item.total}</td>
                    <td className="bc-col-large"><RateCell value={item.delivered} total={item.total} /></td>
                    <td className="bc-col-large"><RateCell value={item.read} total={item.total} read /></td>
                    <td><span className={`badge badge-${statusBadge(item.status)}`}>{statusLabel(item.status)}</span></td>
                    <td className="bc-col-small">{item.created_at ? new Date(item.created_at).toLocaleDateString() : '—'}</td>
                    <td>{canDelete && <button type="button" className="icon-button is-danger" disabled={item.status === 'sending'} onClick={() => remove(item)} aria-label={`Delete ${item.name}`} title={`Delete ${item.name}`}><Icon name="trash" size={15} /></button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : !error ? (
          <div className="dash-empty">
            <Icon name="radio" size={22} />
            <span>{hasFilters ? 'No broadcasts match these filters.' : 'No broadcasts yet.'}</span>
            {hasFilters
              ? <button type="button" className="button button-secondary" onClick={() => { setSearchInput(''); setSearch(''); setStatus(''); setPagination((current) => ({ ...current, currentPage: 1 })) }}>Clear filters</button>
              : canCreate && <Link className="button button-primary" href="/broadcasts/new">Create your first broadcast</Link>}
          </div>
        ) : null}
        {pagination.lastPage > 1 ? (
          <div className="pagination">
            <span>Page {pagination.currentPage} of {pagination.lastPage}</span>
            <div className="pagination-actions">
              <button type="button" className="button button-secondary" disabled={pagination.currentPage <= 1} onClick={() => load(pagination.currentPage - 1)}>Previous</button>
              <button type="button" className="button button-secondary" disabled={pagination.currentPage >= pagination.lastPage} onClick={() => load(pagination.currentPage + 1)}>Next</button>
            </div>
          </div>
        ) : null}
      </section>
    </div>
  )
}
