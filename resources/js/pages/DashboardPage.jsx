import { hasModuleAccess, moduleForPath } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link as InertiaLink } from '@inertiajs/react'
import { createPortal } from 'react-dom'
import { useSearchParams } from '../lib/navigation.js'
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import api, { getCachedApiResponse } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import { errorMessage, friendlyProviderMessage } from '../lib/utils.js'
import { useAuth } from '../context/AuthContext.jsx'

function Link({ href, children, preserveContent = false, ...props }) {
  const { user } = useAuth()
  if (!hasModuleAccess(user, moduleForPath(user, href))) return preserveContent ? <span>{children}</span> : null
  return <InertiaLink href={href} {...props}>{children}</InertiaLink>
}

const RANGES = [
  { days: 1, label: 'Today' },
  { days: 7, label: '7 Days' },
  { days: 30, label: '30 Days' },
  { days: 90, label: '90 Days' },
]

const KPI_TONES = ['green', 'blue', 'purple', 'red']
const MESSAGE_COST_RATES = [
  { id: 'marketing', label: 'Marketing', rate: 0.9, icon: 'megaphone' },
  { id: 'utility', label: 'Utility', rate: 0.12, icon: 'bolt' },
  { id: 'authentication', label: 'Authentication', rate: 0.12, icon: 'shield' },
]
const MESSAGE_COST_GST_RATE = 18

function number(value) {
  if (value === null || value === undefined || value === '') return '—'
  const parsed = Number(value)
  return Number.isFinite(parsed) ? new Intl.NumberFormat().format(parsed) : '—'
}

function countLoader(tone, compact = false) {
  return (
    <span className={`dash-count-spinner tone-${tone}${compact ? ' is-compact' : ''}`} role="status" aria-label="Loading count" />
  )
}

function percent(value) {
  return value === null || value === undefined ? '—' : `${Math.round(value * 100)}%`
}

function duration(minutes) {
  if (minutes === null || minutes === undefined) return '—'
  if (minutes < 60) return `${Math.round(minutes)}m`
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours}h ${Math.round(minutes % 60)}m`
  return `${Math.floor(hours / 24)}d ${hours % 24}h`
}

function relative(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000))
  if (seconds < 60) return 'just now'
  const minutes = Math.floor(seconds / 60)
  if (minutes < 60) return `${minutes}m ago`
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours}h ago`
  const days = Math.floor(hours / 24)
  if (days < 7) return `${days}d ago`
  return date.toLocaleDateString()
}

function metaLabel(value, fallback = 'Not returned by Meta') {
  if (value === null || value === undefined || value === '') return fallback
  if (Array.isArray(value)) return value.length ? value.join(', ') : fallback
  if (typeof value === 'object') return JSON.stringify(value)
  return String(value).replace(/_/g, ' ')
}

function qualityRating(value) {
  const normalized = String(value || '').toUpperCase()
  const values = {
    GREEN: ['High quality', 'green'],
    YELLOW: ['Medium quality', 'amber'],
    RED: ['Low quality', 'red'],
    NA: ['Not rated', 'neutral'],
  }
  return values[normalized] || [metaLabel(value), 'neutral']
}

function metaStatusTone(value) {
  const status = String(value || '').toUpperCase()
  if (/CONNECTED|VERIFIED|APPROVED|ACTIVE|GREEN/.test(status)) return 'connected'
  if (/PENDING|IN_REVIEW|YELLOW/.test(status)) return 'pending'
  if (/DISCONNECTED|FAILED|REJECTED|RESTRICTED|FLAGGED|RED/.test(status)) return 'failed'
  return 'disconnected'
}

function CopyMetaId({ label, value }) {
  const [copyState, setCopyState] = useState('')
  if (!value) return <strong>{metaLabel(value)}</strong>

  const copy = async () => {
    try {
      if (!navigator.clipboard?.writeText) throw new Error('Clipboard access is unavailable.')
      await navigator.clipboard.writeText(String(value))
      setCopyState('Copied')
    } catch {
      setCopyState('Copy failed')
    }
  }

  return (
    <span className="dash-copy-value">
      <strong>{String(value)}</strong>
      <button type="button" className="dash-copy-button" title={`Copy ${label}`} aria-label={`Copy ${label}`} onClick={() => { void copy() }}>
        <Icon name={copyState === 'Copied' ? 'check' : 'copy'} size={13} />
      </button>
      {copyState && <small role="status">{copyState}</small>}
    </span>
  )
}

function formattedSyncDate(value) {
  const date = value ? new Date(value) : null
  return date && !Number.isNaN(date.getTime())
    ? new Intl.DateTimeFormat([], { dateStyle: 'medium', timeStyle: 'short' }).format(date)
    : 'Not synchronized'
}

function MetaAccountDetailsModal({ info, error, canViewDiagnostics, onClose }) {
  const closeButtonRef = useRef(null)
  const phone = info?.phone || {}
  const profile = info?.profile || {}
  const waba = info?.waba || {}
  const business = info?.business || {}
  const permissions = info?.permissions || {}
  const limit = info?.messaging_limit || {}
  const verificationStatus = business.verification_status || waba.business_verification_status
  const [qualityText, qualityTone] = qualityRating(phone.quality_rating)
  const connectionStatus = phone.status || 'Not returned by Meta'
  const sourceLabel = info?.cache_status === 'cached'
    ? 'Cached Meta response'
    : info?.cache_status === 'refreshing'
      ? 'Cached response · refreshing in background'
      : info?.cache_status === 'live'
        ? 'Live Meta response'
        : 'Unavailable'
  const diagnostics = Object.entries(info?.errors || {})
  const profileRows = [
    ['Business name', business.name || info?.business_name || waba.name],
    ['Description', profile.description || profile.about],
    ['Address', profile.address],
    ['Website', profile.websites],
    ['Business email', profile.email],
    ['Business category', profile.vertical],
  ].filter(([, value]) => value !== null && value !== undefined && value !== '')
  const statusRows = [
    ['Connection status', connectionStatus],
    ['Display name approval', phone.name_status],
    ['Phone verification', phone.code_verification_status],
    ['Business verification', verificationStatus],
    ['Business account review', waba.account_review_status],
    ['WhatsApp Business Account status', waba.status],
    ['Quality rating', phone.quality_rating],
    ['Account mode', phone.account_mode],
    ['API platform', phone.platform_type],
    ['Message throughput', phone.throughput],
    ['Official Business Account', typeof phone.is_official_business_account === 'boolean' ? (phone.is_official_business_account ? 'Yes' : 'No') : null],
  ].filter(([, value]) => value !== null && value !== undefined && value !== '')
  const idRows = [
    ['Phone Number ID', info?.phone_number_id],
    ['WhatsApp Business Account ID', info?.waba_id],
    ['Meta Business ID', info?.business_id],
    ['Meta App ID', info?.app_id],
    ['Token issuing Meta App ID', permissions.token_app_id],
  ]

  useEffect(() => {
    const previousOverflow = document.body.style.overflow
    const closeOnEscape = (event) => {
      if (event.key === 'Escape') onClose()
    }

    document.body.style.overflow = 'hidden'
    window.addEventListener('keydown', closeOnEscape)
    closeButtonRef.current?.focus()

    return () => {
      document.body.style.overflow = previousOverflow
      window.removeEventListener('keydown', closeOnEscape)
    }
  }, [onClose])

  return createPortal(
    <div className="modal-backdrop dash-meta-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <section className="dash-meta-modal" role="dialog" aria-modal="true" aria-labelledby="dash-meta-modal-title">
        <header className="dash-meta-modal-head">
          <div>
            <h2 id="dash-meta-modal-title">WhatsApp account details</h2>
            <p>Account information retrieved from Meta</p>
          </div>
          <button ref={closeButtonRef} type="button" className="icon-button" onClick={onClose} aria-label="Close account details">
            <Icon name="close" size={18} />
          </button>
        </header>
        <div className="dash-meta-modal-body">
          <div className="dash-meta-modal-profile">
            {profile.profile_picture_url
              ? <img className="dash-profile-picture" src={profile.profile_picture_url} alt="" onError={(event) => { event.currentTarget.hidden = true }} />
              : <span className="dash-account-icon dash-kpi-green"><Icon name="whatsapp" size={17} /></span>}
            <div>
              <strong>{metaLabel(phone.verified_name || waba.name || business.name)}</strong>
              <span>{metaLabel(phone.display_phone_number, 'Phone number not returned by Meta')}</span>
            </div>
            <span className={`dash-account-status is-${metaStatusTone(phone.status)}`}>{metaLabel(phone.status)}</span>
          </div>

          <section className="dash-meta-modal-section">
            <h3>Account IDs</h3>
            <div className="dash-account-details">
              {idRows.map(([label, value]) => (
                <div key={label}>
                  <span>{label}</span>
                  <CopyMetaId label={label} value={value} />
                </div>
              ))}
            </div>
          </section>

          <section className="dash-meta-modal-section">
            <h3>Statuses and capabilities</h3>
            <div className="dash-meta-detail-grid">
              {statusRows.map(([label, value]) => {
                const status = label === 'Quality rating' ? qualityText : metaLabel(value)
                const tone = label === 'Quality rating' ? qualityTone : metaStatusTone(value)
                return (
                  <div key={label}>
                    <span>{label}</span>
                    <strong className={`dash-meta-status is-${tone}`}>{status}</strong>
                  </div>
                )
              })}
            </div>
          </section>

          <section className="dash-meta-modal-section">
            <h3>Business profile</h3>
            {profileRows.length ? (
              <div className="dash-meta-detail-grid">
                {profileRows.map(([label, value]) => (
                  <div key={label}><span>{label}</span><strong>{metaLabel(value)}</strong></div>
                ))}
              </div>
            ) : <p className="dash-meta-empty">Meta has not returned business profile details.</p>}
          </section>

          <section className="dash-meta-modal-section">
            <h3>Messaging and synchronization</h3>
            <div className="dash-meta-detail-grid">
              <div><span>Messaging tier</span><strong>{metaLabel(limit.tier)}</strong></div>
              <div><span>Messaging capacity</span><strong>{limit.value === 'Unlimited' ? 'Unlimited' : limit.value === null || limit.value === undefined ? 'Not returned by Meta' : number(limit.value)}</strong></div>
              <div><span>Usage</span><strong>{limit.usage_percent === null || limit.usage_percent === undefined ? 'Not exposed by Meta' : `${Math.round(limit.usage_percent)}%`}</strong></div>
              <div><span>Rolling window</span><strong>{limit.rolling_window_hours || 24} hours</strong></div>
              <div><span>Last successful sync</span><strong>{formattedSyncDate(info?.last_successful_sync)}</strong></div>
              <div><span>Data source</span><strong>{sourceLabel}</strong></div>
            </div>
            {info?.registered_phone_numbers?.length > 0 && (
              <div className="dash-meta-registered-numbers">
                <h4>Registered phone numbers</h4>
                {info.registered_phone_numbers.map((item) => (
                  <div key={item.id || item.display_phone_number}>
                    <span>{metaLabel(item.display_phone_number)}</span>
                    <CopyMetaId label="Registered phone number ID" value={item.id} />
                  </div>
                ))}
              </div>
            )}
          </section>

          {canViewDiagnostics && (
            <section className="dash-meta-modal-section">
              <h3>Permissions and diagnostics</h3>
              {permissions.app_id_matches === false && (
                <p className="dash-meta-diagnostic-warning" role="alert">
                  The configured Meta App ID/Secret pair does not match the app that issued this WhatsApp token. Use the matching pair, or generate a token from the configured app.
                </p>
              )}
              {permissions.available ? (
                <>
                  <div className="dash-meta-detail-grid">
                    <div><span>WhatsApp management</span><strong>{permissions.metadata_access ? 'Granted' : 'Not granted'}</strong></div>
                    <div><span>WhatsApp messaging</span><strong>{permissions.messaging_access ? 'Granted' : 'Not granted'}</strong></div>
                    <div><span>Business portfolio discovery</span><strong>{permissions.portfolio_access ? 'Granted' : 'Not granted (only needed for discovery)'}</strong></div>
                    <div><span>Granted scopes</span><strong>{permissions.granted?.length ? permissions.granted.join(', ') : 'Not returned by Meta'}</strong></div>
                  </div>
                </>
              ) : <p className="dash-meta-empty">Meta token permissions could not be verified.</p>}
              {error && <p className="dash-meta-diagnostic-warning">{error}</p>}
              {diagnostics.length > 0 && (
                <ul className="dash-meta-diagnostics">
                  {diagnostics.map(([section, fieldError]) => (
                    <li key={section}>
                      <strong>{section.replace(/_/g, ' ')}:</strong> {fieldError.message}
                      {fieldError.code ? ` (code ${fieldError.code})` : ''}
                      {fieldError.trace_id ? ` · trace ${fieldError.trace_id}` : ''}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )}

          <section className="dash-meta-modal-section">
            <h3>Meta management</h3>
            <div className="dash-meta-links">
              <a href="https://business.facebook.com/wa/manage/" target="_blank" rel="noreferrer">WhatsApp Manager <Icon name="arrowRight" size={13} /></a>
              <a href="https://business.facebook.com/wa/manage/phone-numbers/" target="_blank" rel="noreferrer">Manage phone numbers <Icon name="arrowRight" size={13} /></a>
              <Link href="/templates">Message templates <Icon name="arrowRight" size={13} /></Link>
              <a href="https://developers.facebook.com/apps/" target="_blank" rel="noreferrer">Meta Developer Dashboard <Icon name="arrowRight" size={13} /></a>
              <a href="https://business.facebook.com/billing_hub/" target="_blank" rel="noreferrer">Billing and Payments <Icon name="arrowRight" size={13} /></a>
            </div>
          </section>
        </div>
      </section>
    </div>,
    document.body,
  )
}

function ratio(numerator, denominator) {
  return Number(denominator) > 0 ? Number(numerator) / Number(denominator) : null
}

function change(current, previous) {
  if (current === null || current === undefined || previous === null || previous === undefined) return null
  if (Number(previous) === 0) return Number(current) > 0 ? 1 : 0
  return (Number(current) - Number(previous)) / Number(previous)
}

function sum(values) {
  return (values || []).reduce((total, value) => total + (Number(value) || 0), 0)
}

function AnimatedNumber({ value }) {
  const target = Number(value)
  const [shown, setShown] = useState(0)

  useEffect(() => {
    if (!Number.isFinite(target)) return undefined
    let frame
    const started = performance.now()
    const initial = 0
    const animate = (now) => {
      const progress = Math.min((now - started) / 650, 1)
      setShown(Math.round(initial + (target - initial) * (1 - (1 - progress) ** 3)))
      if (progress < 1) frame = requestAnimationFrame(animate)
    }
    frame = requestAnimationFrame(animate)
    return () => cancelAnimationFrame(frame)
  }, [target])

  return number(shown)
}

function Sparkline({ values, tone }) {
  const points = useMemo(() => {
    const source = Array.isArray(values) ? values : []
    if (!source.length) return ''
    const max = Math.max(...source, 1)
    return source
      .map((value, index) => `${(index / Math.max(source.length - 1, 1)) * 100},${28 - (Math.max(0, value) / max) * 24}`)
      .join(' ')
  }, [values])

  if (!points) return <div className="dash-chart-unavailable">History unavailable</div>

  return (
    <svg className={`dash-spark dash-spark-${tone}`} viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true">
      <polygon points={`0,30 ${points} 100,30`} fill="currentColor" opacity=".14" />
      <polyline points={points} fill="none" stroke="currentColor" strokeWidth="2" vectorEffect="non-scaling-stroke" />
    </svg>
  )
}

function KpiCard({ title, value, icon, tone, detail, delta, comparison, values, loading = false, error = false }) {
  const direction = delta === null || delta === undefined ? 'flat' : delta > 0 ? 'up' : delta < 0 ? 'down' : 'flat'

  return (
    <article className={`dash-card dash-kpi dash-kpi-card-${tone}`}>
      <div className="dash-kpi-top">
        <span className={`dash-kpi-icon dash-kpi-${tone}`}><Icon name={icon} size={17} /></span>
        <span className="dash-kpi-title" title={detail}>{title}</span>
      </div>
      <strong className="dash-kpi-value">
        <span className="count-value">{loading ? countLoader(tone) : error ? '—' : <AnimatedNumber value={value || 0} />}</span>
      </strong>
      <div className="dash-kpi-foot">
        {loading ? (
          <span className="dash-delta dash-delta-flat">Loading comparison…</span>
        ) : error || delta === null || delta === undefined ? (
          <span className="dash-delta dash-delta-flat">Comparison unavailable</span>
        ) : (
          <span className={`dash-delta dash-delta-${direction}`}>
            {direction === 'flat'
              ? <span aria-hidden="true">—</span>
              : <Icon name={direction === 'down' ? 'trendingDown' : 'trendingUp'} size={13} />}
            {Math.abs(Math.round(delta * 100))}%
          </span>
        )}
        {comparison ? <span className="dash-compare">{comparison}</span> : null}
      </div>
      <div className="dash-kpi-visual"><Sparkline values={values} tone={tone} /></div>
    </article>
  )
}

function AttentionTile({ icon, tone, value, label, meta, to, onClick, loading = false, error = false }) {
  const body = (
    <>
      <span className={`dash-attention-icon dash-attention-${tone}`}><Icon name={icon} size={17} /></span>
      <span className="dash-attention-copy">
        <span><strong className="dash-attention-value"><span className="count-value">{loading ? countLoader(tone) : error ? '—' : number(value)}</span></strong> {label}</span>
        <small>{meta}</small>
      </span>
      <Icon name="arrowRight" size={15} className="dash-attention-chevron" />
    </>
  )

  if (onClick) {
    return <button type="button" className="dash-attention-tile" onClick={onClick} disabled={loading || error}>{body}</button>
  }

  return <Link preserveContent className="dash-attention-tile" href={to}>{body}</Link>
}

function FailedMessagesDialog({ open, messages, total, onClose }) {
  useEffect(() => {
    if (!open) return undefined
    const onKeyDown = (event) => { if (event.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [open, onClose])

  if (!open) return null

  return (
    <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <div className="dash-failed-dialog" role="dialog" aria-modal="true" aria-labelledby="dash-failed-title">
        <div className="dash-failed-head">
          <div>
            <h2 id="dash-failed-title">Failed messages</h2>
            <p>Latest delivery failures in the last 24 hours.</p>
          </div>
          <button type="button" className="icon-button" onClick={onClose} aria-label="Close" title="Close"><Icon name="close" size={17} /></button>
        </div>
        {messages?.length ? (
          <ul className="dash-failed-list">
            {messages.map((message) => {
              const reason = friendlyProviderMessage(message.errorCode, message.errorTitle)
                || message.failureReason
                || 'Delivery failed'
              const technical = [message.errorTitle, message.errorCode ? `Code ${message.errorCode}` : null].filter(Boolean).join(' · ')
              return (
                <li key={message.id}>
                  <Link preserveContent href={`/inbox?c=${message.conversationId}`} onClick={onClose} title={technical || undefined}>
                    <span className="dash-failed-contact">{message.contactName || message.contactPhone || 'Unknown contact'}</span>
                    <time dateTime={message.at}>{message.at ? new Date(message.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''}</time>
                    <span className="dash-failed-reason">{reason}</span>
                    {message.preview ? <span className="dash-failed-preview">{message.preview}</span> : null}
                  </Link>
                </li>
              )
            })}
          </ul>
        ) : (
          <div className="dash-empty">No failed messages in the last 24 hours.</div>
        )}
        {total > (messages?.length || 0) ? <p className="dash-failed-foot">Showing the latest {messages.length} of {number(total)} failures.</p> : null}
      </div>
    </div>
  )
}

function AttentionRow({ data, onlineCount, loading = false, error = false }) {
  const [failedOpen, setFailedOpen] = useState(false)
  const attention = data?.attention || {}
  const oldest = attention.oldestWaitingSince
    ? duration((Date.now() - new Date(attention.oldestWaitingSince).getTime()) / 60000)
    : null

  return (
    <>
      <div className="dash-attention-grid">
        <AttentionTile
          icon="chat"
          tone={loading || error ? 'amber' : attention.waitingOverTarget > 0 ? 'red' : attention.waiting > 0 ? 'amber' : 'green'}
          value={attention.waiting}
          label="waiting"
          meta={loading ? 'Updating…' : error ? 'Unavailable' : oldest ? `Oldest ${oldest} · ${number(attention.waitingOverTarget || 0)} over target` : 'No conversations waiting'}
          to="/inbox?filter=waiting"
          loading={loading}
          error={error}
        />
        <AttentionTile
          icon="users"
          tone={loading || error ? 'blue' : attention.unassigned > 0 ? 'amber' : 'green'}
          value={attention.unassigned}
          label="unassigned"
          meta={loading
            ? <><span className="count-value">{countLoader('blue', true)}</span> team members online</>
            : error ? 'Team status unavailable' : `${number(onlineCount)} team member${onlineCount === 1 ? '' : 's'} online`}
          to="/inbox?filter=unassigned"
          loading={loading}
          error={error}
        />
        <AttentionTile
          icon="clock"
          tone={loading || error ? 'purple' : attention.windowsClosing > 0 ? 'purple' : 'green'}
          value={attention.windowsClosing}
          label="windows closing"
          meta="24-hour reply window closes soon"
          to="/inbox?filter=expiring"
          loading={loading}
          error={error}
        />
        <AttentionTile
          icon="alert"
          tone={loading || error ? 'red' : attention.failed > 0 ? 'red' : 'green'}
          value={attention.failed}
          label="failed messages"
          meta="Delivery failures in the last 24 hours"
          onClick={() => setFailedOpen(true)}
          loading={loading}
          error={error}
        />
      </div>
      <FailedMessagesDialog
        open={failedOpen}
        messages={attention.failedMessages || []}
        total={attention.failed || 0}
        onClose={() => setFailedOpen(false)}
      />
    </>
  )
}

function formatHour(hour) {
  return new Date(2000, 0, 1, hour).toLocaleTimeString([], { hour: 'numeric' })
}

function dayLabel(value, days = 7) {
  const date = new Date(`${value}T12:00:00`)
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleDateString([], days <= 7 ? { weekday: 'short' } : { day: 'numeric', month: 'short' })
}

function MessageVolume({ series, hours, view, onViewChange, hourlyLoading, hourlyError, loading, error }) {
  const rows = Array.isArray(view === 'hours' ? hours : series) ? (view === 'hours' ? hours : series) : []
  const totalInbound = sum(series.map((row) => row.inbound))
  const totalOutbound = sum(series.map((row) => row.outbound))
  const average = rows.length ? Math.round((sum(rows.map((row) => (Number(row.inbound) || 0) + (Number(row.outbound) || 0)))) / rows.length) : 0
  const busiest = rows.reduce((best, row) => {
    const total = (Number(row.inbound) || 0) + (Number(row.outbound) || 0)
    return total > (best?.total ?? -1) ? { row, total } : best
  }, null)
  const hasData = rows.some((row) => (Number(row.inbound) || 0) + (Number(row.outbound) || 0) > 0)
  const unavailable = loading || error

  return (
    <section className="dash-card dash-volume">
      <div className="dash-card-head">
        <div>
          <h2>Message volume</h2>
          <p>Incoming and outgoing messages</p>
        </div>
        <div className="dash-chart-tabs" role="group" aria-label="Message volume view">
          <button type="button" className={view === 'days' ? 'is-active' : ''} aria-pressed={view === 'days'} onClick={() => onViewChange('days')}>By day</button>
          <button type="button" className={view === 'hours' ? 'is-active' : ''} aria-pressed={view === 'hours'} onClick={() => onViewChange('hours')}>Busiest hours</button>
        </div>
      </div>
      <div className="dash-volume-summary">
        <div><span>Incoming</span><strong className="is-blue"><span className="count-value">{loading ? countLoader('blue') : error ? '—' : number(totalInbound)}</span></strong></div>
        <div><span>Outgoing</span><strong><span className="count-value">{loading ? countLoader('green') : error ? '—' : number(totalOutbound)}</span></strong></div>
        <div><span>Average / {view === 'hours' ? 'hour' : 'day'}</span><strong><span className="count-value">{loading ? countLoader('purple') : error ? '—' : number(average)}</span></strong></div>
        <div>
          <span>{view === 'hours' ? 'Busiest hour' : 'Busiest day'}</span>
          <strong>{unavailable ? '—' : busiest?.total > 0
            ? view === 'hours' ? formatHour(busiest.row.hour) : dayLabel(busiest.row.date, rows.length)
            : '—'}</strong>
        </div>
      </div>
      <div className="dash-volume-legend">
        <span><i className="dash-legend-dot is-in" /> Incoming</span>
        <span><i className="dash-legend-dot is-out" /> Outgoing</span>
      </div>
      {loading ? (
        <div className="dash-chart-loading" role="status" aria-label="Loading message volume">
          <div className="loading-state loading-state--compact">
            <span className="dash-loading-spinner" aria-hidden="true" />
            <span className="loading-state__title">Loading message volume</span>
          </div>
        </div>
      ) : error ? (
        <div className="dash-chart-message is-error">Message volume unavailable.</div>
      ) : view === 'hours' && hourlyLoading ? (
        <div className="loading-state loading-state--compact" role="status">
          <span className="dash-loading-spinner" aria-hidden="true" />
          <span className="loading-state__title">Loading hourly activity</span>
        </div>
      ) : view === 'hours' && hourlyError ? (
        <div className="dash-chart-message is-error" role="alert">{hourlyError}</div>
      ) : !rows.length ? (
        <div className="dash-chart-message">Message history unavailable for this period.</div>
      ) : !hasData ? (
        <div className="dash-chart-message">No messages in this period.</div>
      ) : (
        <div className="dash-chart" role="img" aria-label={`Message volume ${view === 'hours' ? 'by hour' : 'by day'}`}>
          <ResponsiveContainer width="100%" height="100%">
            <AreaChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
              <defs>
                <linearGradient id="dashInboundFill" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stopColor="var(--accent-green)" stopOpacity={0.3} />
                  <stop offset="95%" stopColor="var(--accent-green)" stopOpacity={0.02} />
                </linearGradient>
                <linearGradient id="dashOutboundFill" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stopColor="var(--accent-blue)" stopOpacity={0.28} />
                  <stop offset="95%" stopColor="var(--accent-blue)" stopOpacity={0.02} />
                </linearGradient>
              </defs>
              <CartesianGrid vertical={false} stroke="var(--line)" strokeDasharray="3 5" />
              <XAxis
                dataKey={view === 'hours' ? 'hour' : 'date'}
                tickFormatter={(value) => view === 'hours' ? formatHour(value) : dayLabel(value, rows.length)}
                interval={rows.length > 30 ? Math.floor(rows.length / 7) : rows.length > 12 ? 2 : 0}
                tick={{ fill: 'var(--muted)', fontSize: 10 }}
                axisLine={false}
                tickLine={false}
              />
              <YAxis width={38} tick={{ fill: 'var(--muted)', fontSize: 10 }} axisLine={false} tickLine={false} />
              <Tooltip
                labelFormatter={(value) => view === 'hours' ? formatHour(value) : dayLabel(value, rows.length)}
                formatter={(value, name) => [number(value), name === 'inbound' ? 'Incoming' : 'Outgoing']}
                contentStyle={{ border: 0, borderRadius: 8, background: 'var(--popover)', color: 'var(--foreground)' }}
              />
              <Area type="monotone" dataKey="inbound" name="inbound" stroke="var(--accent-green)" strokeWidth={2.5} fill="url(#dashInboundFill)" activeDot={{ r: 4 }} />
              <Area type="monotone" dataKey="outbound" name="outbound" stroke="var(--accent-blue)" strokeWidth={2.5} fill="url(#dashOutboundFill)" activeDot={{ r: 4 }} />
            </AreaChart>
          </ResponsiveContainer>
        </div>
      )}
    </section>
  )
}

function ConversationStatus({ statuses, loading, error }) {
  const rows = [
    { key: 'open', label: 'Open', color: 'var(--accent-green)' },
    { key: 'pending', label: 'Pending', color: 'var(--accent-amber)' },
    { key: 'closed', label: 'Closed', color: 'var(--muted-foreground)' },
  ].map((item) => ({ ...item, value: Number(statuses?.[item.key]) || 0 }))
  const total = sum(rows.map((item) => item.value))

  return (
    <section className="dash-card dash-status-card">
      <div className="dash-card-head">
        <div><h2>Conversation status</h2><p>Current status across conversations</p></div>
      </div>
      {loading ? (
        <div className="loading-state loading-state--compact" role="status" aria-label="Loading conversation statuses"><span className="dash-loading-spinner" /></div>
      ) : error ? (
        <div className="dash-chart-message is-error">Conversation status unavailable.</div>
      ) : total === 0 ? (
        <div className="dash-status-content">
          <div className="dash-status-donut is-empty" role="img" aria-label="0 total conversations">
            <span className="dash-status-total"><strong>0</strong><small>Total</small></span>
          </div>
          <ul className="dash-status-legend">
            {rows.map((row) => (
              <li key={row.key}>
                <span className="dash-status-name"><i style={{ background: row.color }} />{row.label}</span>
                <strong>0</strong>
                <small>0%</small>
              </li>
            ))}
          </ul>
        </div>
      ) : (
        <div className="dash-status-content">
          <div className="dash-status-donut" role="img" aria-label={`${number(total)} total conversations`}>
            <ResponsiveContainer width="100%" height="100%">
              <PieChart>
                <Pie data={rows.filter((row) => row.value > 0)} dataKey="value" nameKey="label" innerRadius="68%" outerRadius="92%" paddingAngle={2} stroke="none">
                  {rows.filter((row) => row.value > 0).map((row) => <Cell key={row.key} fill={row.color} />)}
                </Pie>
                <Tooltip formatter={(value, name) => [number(value), name]} />
              </PieChart>
            </ResponsiveContainer>
            <span className="dash-status-total"><strong>{number(total)}</strong><small>Total</small></span>
          </div>
          <ul className="dash-status-legend">
            {rows.map((row) => (
              <li key={row.key}>
                <span className="dash-status-name"><i style={{ background: row.color }} />{row.label}</span>
                <strong>{number(row.value)}</strong>
                <small>{percent(ratio(row.value, total))}</small>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}

function messageTone(item) {
  if (item.type === 'customer') return 'incoming'
  const status = String(item.status || '').toLowerCase()
  if (status === 'failed') return 'failed'
  if (status === 'pending') return 'pending'
  if (status === 'read') return 'read'
  if (status === 'delivered') return 'delivered'
  if (status === 'sent') return 'sent'
  return 'neutral'
}

function messageIcon(item) {
  const tone = messageTone(item)
  if (tone === 'incoming') return 'inbox'
  if (tone === 'failed') return 'alert'
  if (tone === 'pending') return 'clock'
  if (tone === 'read' || tone === 'delivered') return 'checks'
  return 'send'
}

function CostCalculator() {
  const [quantity, setQuantity] = useState('1000')
  const [category, setCategory] = useState('marketing')
  const selectedRate = MESSAGE_COST_RATES.find((item) => item.id === category) || MESSAGE_COST_RATES[0]
  const messageCount = Math.floor(Math.max(0, Number(quantity) || 0))
  const subtotal = messageCount * selectedRate.rate
  const gstAmount = subtotal * MESSAGE_COST_GST_RATE / 100
  const total = subtotal + gstAmount
  const formatCurrency = (value) => new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(value)

  return (
    <section className="dash-card dash-calculator">
      <div className="dash-card-head">
        <div className="dash-side-title">
          <span className="dash-side-icon dash-kpi-green"><Icon name="chart" size={17} /></span>
          <div><h2>Message cost calculator</h2><p>Estimated cost · INR</p></div>
        </div>
      </div>
      <span className="field-label">Message category</span>
      <div className="dash-calc-categories" role="group" aria-label="Message category">
        {MESSAGE_COST_RATES.map((item) => (
          <button
            key={item.id}
            type="button"
            className={`dash-calc-category is-${item.id}${category === item.id ? ' is-active' : ''}`}
            aria-pressed={category === item.id}
            onClick={() => setCategory(item.id)}
          >
            <Icon name={item.icon} size={16} />
            <span>{item.label}</span>
            <strong>{formatCurrency(item.rate)}<small> / msg</small></strong>
          </button>
        ))}
      </div>
      <div className="dash-calc-rate">
        <span>Selected rate</span>
        <strong>{formatCurrency(selectedRate.rate)} / message</strong>
      </div>
      <label className="field">
        <span className="field-label">Number of messages</span>
        <input
          className="input"
          type="number"
          min="0"
          step="1"
          value={quantity}
          onChange={(event) => setQuantity(event.target.value)}
          inputMode="numeric"
        />
      </label>
      <div className="dash-calc-presets" aria-label="Message quantity shortcuts">
        {[100, 500, 1000, 5000, 10000].map((amount) => (
          <button key={amount} type="button" className={Number(quantity) === amount ? 'is-active' : ''} onClick={() => setQuantity(String(amount))}>
            {new Intl.NumberFormat('en-IN').format(amount)}
          </button>
        ))}
      </div>
      <div className="dash-calc-totals">
        <div><span>Subtotal</span><strong>{formatCurrency(subtotal)}</strong></div>
        <div><span>GST ({MESSAGE_COST_GST_RATE}%)</span><strong>{formatCurrency(gstAmount)}</strong></div>
        <div className="dash-calc-total"><span>Estimated total</span><strong>{formatCurrency(total)}</strong></div>
      </div>
      <small className="dash-calc-disclaimer">Predefined rounded estimates, not exact official Meta billing rates.</small>
    </section>
  )
}

function MessagingLimits({ info, loading }) {
  const limit = info?.messaging_limit || {}
  const usagePercent = typeof limit.usage_percent === 'number' && Number.isFinite(limit.usage_percent)
    ? Math.max(0, Math.min(100, limit.usage_percent))
    : null
  const limitValue = limit.value === 'Unlimited'
    ? 'Unlimited'
    : typeof limit.value === 'number'
      ? number(limit.value)
      : 'Not returned'

  return (
    <section className="dash-card dash-limits">
      <div className="dash-card-head">
        <div className="dash-side-title">
          <span className="dash-side-icon dash-kpi-blue"><Icon name="layers" size={17} /></span>
          <div><h2>WhatsApp messaging limit</h2><p>Account capacity</p></div>
        </div>
      </div>
      {loading && !info ? (
        <div className="loading-state loading-state--compact" role="status" aria-label="Loading messaging limit">
          <span className="dash-loading-spinner" />
          <span className="loading-state__title">Loading Meta account details</span>
        </div>
      ) : (
        <>
          <div className="dash-limit-overview">
            <div
              className={`dash-limit-ring${usagePercent === null ? '' : ' has-progress'}`}
              style={usagePercent === null ? undefined : { '--dash-usage': `${usagePercent}%` }}
              role="img"
              aria-label={usagePercent === null ? `Messaging limit ${limitValue}; usage not provided` : `${usagePercent}% of messaging limit used`}
            >
              <span>{limitValue}<small>messages</small></span>
            </div>
            <div className="dash-limit-copy">
              <strong>{limit.tier || 'Messaging tier not returned by Meta'}</strong>
              <span>Shared across the business portfolio · rolling 24-hour window</span>
            </div>
          </div>
          <dl className="dash-limit-details">
            <div><dt>Used</dt><dd>{limit.used === null || limit.used === undefined ? 'Not exposed by Meta' : number(limit.used)}</dd></div>
            <div><dt>Remaining</dt><dd>{limit.remaining === null || limit.remaining === undefined ? 'Not exposed by Meta' : number(limit.remaining)}</dd></div>
            <div><dt>Usage</dt><dd>{usagePercent === null ? 'Not exposed by Meta' : `${Math.round(usagePercent)}%`}</dd></div>
          </dl>
          <small className="dash-calc-disclaimer">Meta does not return current usage. No sent-message count is used as a substitute.</small>
        </>
      )}
    </section>
  )
}

function RecentActivity({ items, loading, error, onRetry }) {
  return (
    <section className="dash-card dash-activity-card">
      <div className="dash-card-head">
        <div>
          <h2>Recent activity</h2>
          <p>Latest 5 messages across all conversations</p>
        </div>
        <Link className="dash-link" href="/inbox">View all</Link>
      </div>
      {loading ? (
        <div className="loading-state loading-state--compact" role="status" aria-label="Loading recent activity">
          <span className="dash-loading-spinner" aria-hidden="true" />
          <span className="loading-state__title">Loading recent activity</span>
        </div>
      ) : error ? (
        <div className="dash-chart-message is-error" role="alert">
          {error} <button type="button" className="button button-sm button-secondary" onClick={onRetry}>Retry</button>
        </div>
      ) : items?.length ? (
        <ul className="dash-activity">
          {items.slice(0, 5).map((item) => {
            const tone = messageTone(item)
            const friendly = friendlyProviderMessage(item.errorCode, item.errorTitle)
              || item.failureReason
              || (tone === 'failed' ? 'Delivery failed' : null)
            const preview = friendly || item.preview || String(item.status || '').replace(/_/g, ' ') || 'Message'
            const technical = [item.errorTitle, item.errorCode ? `Code ${item.errorCode}` : null].filter(Boolean).join(' · ')
            return (
              <li key={item.id}>
                <Link preserveContent href={`/inbox?c=${item.conversationId}`} title={technical || preview}>
                  <span className={`dash-activity-icon dash-activity-${tone}`}><Icon name={messageIcon(item)} size={14} /></span>
                  <span className="dash-activity-avatar">{String(item.title || '?').charAt(0).toUpperCase()}</span>
                  <span className="dash-activity-text">
                    <strong>{item.title}</strong>
                    <span>{preview}</span>
                  </span>
                  <span className={`dash-activity-status dash-status-${tone}`}>{tone === 'incoming' ? 'Incoming' : String(item.status || tone).replace(/_/g, ' ')}</span>
                  <time dateTime={item.timestamp}>{relative(item.timestamp)}</time>
                </Link>
              </li>
            )
          })}
        </ul>
      ) : (
        <div className="dash-empty">No messages in this period.</div>
      )}
    </section>
  )
}

function WhatsAppAccounts({ info, loading, error, refreshing, onRefresh }) {
  const { user } = useAuth()
  const [detailsOpen, setDetailsOpen] = useState(false)
  const closeDetails = useCallback(() => setDetailsOpen(false), [])
  const phone = info?.phone || {}
  const profile = info?.profile || {}
  const waba = info?.waba || {}
  const business = info?.business || {}
  const phoneStatus = String(phone.status || '').toUpperCase()
  const statusTone = metaStatusTone(phoneStatus)
  const statusLabel = phoneStatus ? metaLabel(phoneStatus) : 'Status not returned by Meta'
  const [qualityText, qualityTone] = qualityRating(phone.quality_rating)
  const displayName = phone.verified_name || info?.business_name || waba.name || business.name
  const verificationStatus = business.verification_status || waba.business_verification_status
  const permissions = info?.permissions
  const hasDiagnostics = Boolean(error)
    || Object.keys(info?.errors || {}).length > 0
    || permissions?.available === false
    || permissions?.app_id_matches === false
  const canManageWhatsapp = hasModuleAccess(user, moduleForPath(user, '/settings'))
  const canViewDiagnostics = canManageWhatsapp

  return (
    <>
      <section className="dash-card dash-accounts">
        <div className="dash-account-header">
          <div className="dash-account-heading">
            <span className="dash-account-heading-icon"><Icon name="whatsapp" size={25} /></span>
            <div className="dash-account-heading-copy">
              <h2>Account Overview</h2>
              <p>Meta WhatsApp connection</p>
            </div>
          </div>
          <div className="dash-account-head-actions">
            <button type="button" className="dash-refresh-button" onClick={() => setDetailsOpen(true)} aria-label="View WhatsApp account details" title="View account details">
              <Icon name="eye" size={15} />
            </button>
            <button type="button" className="dash-refresh-button" onClick={onRefresh} disabled={loading || refreshing} aria-label="Refresh WhatsApp account information" title="Refresh from Meta">
              <Icon name="refresh" size={15} className={refreshing ? 'is-spinning' : ''} />
            </button>
            {hasDiagnostics && (
              <button type="button" className="dash-meta-warning-icon" onClick={() => setDetailsOpen(true)} aria-label="Meta account diagnostics available" title="Meta account data needs attention; view details">
                <Icon name="alert" size={15} />
              </button>
            )}
            {canManageWhatsapp ? (
              <Link className="dash-refresh-button dash-account-settings-button" href="/settings?tab=whatsapp" aria-label="WhatsApp account settings" title="WhatsApp account settings">
                <Icon name="settings" size={15} />
              </Link>
            ) : (
              <button type="button" className="dash-refresh-button dash-account-settings-button" disabled aria-label="WhatsApp account settings unavailable" title="WhatsApp account settings access required">
                <Icon name="settings" size={15} />
              </button>
            )}
            <span className="dash-account-action-divider" aria-hidden="true" />
            <a className="dash-manage-link" href="https://business.facebook.com/wa/manage/" target="_blank" rel="noreferrer" title="Open WhatsApp Manager">
              Manage <Icon name="arrowRight" size={13} />
            </a>
          </div>
        </div>
        {loading && !info ? (
          <div className="loading-state loading-state--compact" role="status" aria-label="Loading WhatsApp account information">
            <span className="dash-loading-spinner" />
            <span className="loading-state__title">Loading from Meta</span>
          </div>
        ) : !info ? (
          <div className="dash-meta-unavailable">
            <Icon name="alert" size={15} />
            <span>Account information is unavailable. Open details for diagnostics.</span>
          </div>
        ) : (
          <>
            <div className="dash-account-profile">
              {profile.profile_picture_url
                ? <img className="dash-profile-picture" src={profile.profile_picture_url} alt="" onError={(event) => { event.currentTarget.hidden = true }} />
                : <span className="dash-account-profile-fallback"><Icon name="whatsapp" size={24} /></span>}
              <div className="dash-account-profile-copy">
                <strong>{metaLabel(displayName)}</strong>
                <span><Icon name="whatsapp" size={15} />{metaLabel(phone.display_phone_number, 'Phone number not returned by Meta')}</span>
              </div>
              <span className={`dash-account-connected is-${statusTone}`}><i aria-hidden="true" />{statusLabel}</span>
            </div>
            <div className="dash-account-quality-grid">
              <div className={`dash-account-quality-card is-${qualityTone}`}>
                <span className="dash-account-quality-icon"><Icon name="shield" size={22} /></span>
                <span className="dash-account-quality-copy">
                  <small>Quality Rating</small>
                  <strong>{qualityText}</strong>
                </span>
              </div>
              <div className={`dash-account-quality-card is-${metaStatusTone(verificationStatus)}`}>
                <span className="dash-account-quality-icon"><Icon name="checkCircle" size={22} /></span>
                <span className="dash-account-quality-copy">
                  <small>Business Verification</small>
                  <strong>{metaLabel(verificationStatus)}</strong>
                </span>
              </div>
            </div>
            <div className="dash-account-bottom">
              <div className="dash-account-sync">
                <Icon name="clock" size={16} />
                <span><small>Last Synced</small><strong>{formattedSyncDate(info.last_successful_sync)}</strong></span>
              </div>
              <button type="button" className="dash-view-details" onClick={() => setDetailsOpen(true)}>
                <Icon name="eye" size={15} /> View Full Details
              </button>
            </div>
          </>
        )}
      </section>
      {detailsOpen && (
        <MetaAccountDetailsModal
          info={info}
          error={error}
          canViewDiagnostics={canViewDiagnostics}
          onClose={closeDetails}
        />
      )}
    </>
  )
}
function ReplyQueue({ items, team, replyTargetMinutes, loading, error }) {
  const names = new Map((team || []).map((member) => [String(member.id), member.name]))

  return (
    <section className="dash-card dash-queue">
      <div className="dash-card-head">
        <div>
          <h2>Reply queue</h2>
          <p>Longest wait first</p>
        </div>
        <Link className="dash-link" href="/inbox?filter=waiting">Open inbox</Link>
      </div>
      {loading ? (
        <div className="loading-state loading-state--compact" role="status" aria-label="Loading reply queue">
          <span className="dash-loading-spinner" aria-hidden="true" />
          <span className="loading-state__title">Loading reply queue</span>
        </div>
      ) : error ? (
        <div className="dash-chart-message is-error">Reply queue unavailable.</div>
      ) : items?.length ? (
        <ul className="dash-queue-list">
          {items.slice(0, 5).map((item) => (
            <li key={item.conversationId}>
              <Link preserveContent href={`/inbox?c=${item.conversationId}`}>
                <span className="avatar">{String(item.contactName || item.contactPhone || '?').charAt(0).toUpperCase()}</span>
                <span className="dash-queue-text">
                  <strong>{item.contactName || item.contactPhone || 'Unknown contact'}</strong>
                  <span>{item.preview || 'New conversation'}</span>
                </span>
                <span className="dash-queue-meta">
                  {item.unread ? <b className="dash-unread">{item.unread}</b> : null}
                  <strong className={`dash-queue-wait${item.waitingMinutes >= replyTargetMinutes ? ' is-overdue' : ''}`}>{duration(item.waitingMinutes)}</strong>
                  <span>{item.assignedAgentId ? names.get(String(item.assignedAgentId)) || 'Assigned' : 'Unassigned'}</span>
                </span>
              </Link>
            </li>
          ))}
        </ul>
      ) : (
        <div className="dash-empty">No conversations waiting for a reply.</div>
      )}
    </section>
  )
}

function TeamCard({ team, loading, error }) {
  return (
    <section className="dash-card">
      <div className="dash-card-head">
        <div>
          <h2>Team</h2>
          <p>Replies in this period</p>
        </div>
        <Link className="dash-link" href="/team">Members</Link>
      </div>
      {loading ? (
        <div className="loading-state loading-state--compact" role="status" aria-label="Loading team performance">
          <span className="dash-loading-spinner" aria-hidden="true" />
          <span className="loading-state__title">Loading team performance</span>
        </div>
      ) : error ? (
        <div className="dash-chart-message is-error">Team performance unavailable.</div>
      ) : team?.length ? (
        <div className="dash-team-table-wrap">
          <table className="dash-team-table">
            <thead><tr><th>Member</th><th>Open</th><th>Replies</th></tr></thead>
            <tbody>
              {team.slice(0, 6).map((member) => (
                <tr key={member.id}>
                  <td><span className="dash-team-member"><span className="avatar">{member.name.charAt(0).toUpperCase()}</span><strong>{member.name}</strong></span></td>
                  <td>{number(member.active)}</td>
                  <td>{number(member.replies)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="dash-empty">No active team members yet.</div>
      )}
    </section>
  )
}

function CampaignsCard({ campaigns, loading, error, onRetry }) {
  if (!campaigns && !loading && !error) return null
  if (loading || error || !campaigns) {
    return (
      <section className="dash-card">
        <div className="dash-card-head">
          <div><h2>Campaigns and automations</h2><p>In this period</p></div>
          <Link className="dash-link" href="/broadcasts">Broadcasts</Link>
        </div>
        {error ? (
          <div className="dash-chart-message is-error" role="alert">
            {error} <button type="button" className="button button-sm button-secondary" onClick={onRetry}>Retry</button>
          </div>
        ) : (
          <div className="loading-state loading-state--compact" role="status" aria-label="Loading campaign statistics">
            <span className="dash-loading-spinner" aria-hidden="true" />
            <span className="loading-state__title">Loading campaign statistics</span>
          </div>
        )}
      </section>
    )
  }
  const stats = [
    ['Sent', campaigns.sent],
    ['Delivered', campaigns.delivered],
    ['Read', campaigns.read],
    ['Failed', campaigns.failed],
    ['Opted out', campaigns.optedOut],
    ['Templates', campaigns.templates],
  ]

  return (
    <section className="dash-card">
      <div className="dash-card-head">
        <div>
          <h2>Campaigns and automations</h2>
          <p>In this period</p>
        </div>
        <Link className="dash-link" href="/broadcasts">Broadcasts</Link>
      </div>
      <div className="dash-campaign-stats">
        {stats.map(([label, value]) => (
          <div key={label}><span>{label}</span><strong>{number(value)}</strong></div>
        ))}
      </div>
      <ul className="dash-health-list">
        <li><span>Automations</span><span className="is-unavailable">Not configured</span></li>
        <li><span>Flows</span><span className="is-unavailable">Not configured</span></li>
      </ul>
    </section>
  )
}

const QUICK_ACTIONS = [
  { href: '/contacts', icon: 'user', tone: 'green', label: 'New contact', detail: 'Add someone to your workspace' },
  { href: '/broadcasts/new', icon: 'radio', tone: 'blue', label: 'New broadcast', detail: 'Reach customers with a campaign' },
  { href: '/templates', icon: 'template', tone: 'purple', label: 'Message templates', detail: 'Manage approved WhatsApp content' },
  { href: '/inbox', icon: 'inbox', tone: 'amber', label: 'Open inbox', detail: 'Reply to waiting conversations' },
]

function QuickActions() {
  return (
    <section className="dash-card dash-quick">
      <div className="dash-card-head">
        <div>
          <h2>Quick actions</h2>
          <p>Common workspace shortcuts</p>
        </div>
      </div>
      <div className="dash-quick-grid">
        {QUICK_ACTIONS.map((action) => (
          <Link className="dash-quick-link" href={action.href} key={action.href}>
            <span className={`dash-quick-icon dash-kpi-${action.tone}`}><Icon name={action.icon} size={17} /></span>
            <span className="dash-quick-copy">
              <strong>{action.label}</strong>
              <span>{action.detail}</span>
            </span>
            <Icon name="arrowRight" size={15} className="dash-quick-arrow" />
          </Link>
        ))}
      </div>
    </section>
  )
}

export default function DashboardPage() {
  const { user } = useAuth()
  const [params, setParams] = useSearchParams()
  const rawRange = Number(params.get('range'))
  const range = RANGES.some((option) => option.days === rawRange) ? rawRange : 7
  const cachedMetaAccount = getCachedApiResponse('/api/app/whatsapp/account-information')
  const [metaAccountInfo, setMetaAccountInfo] = useState(() => cachedMetaAccount?.data ?? null)
  const metaAccountRef = useRef(cachedMetaAccount?.data ?? null)
  const [metaAccountLoading, setMetaAccountLoading] = useState(() => !cachedMetaAccount)
  const [metaAccountRefreshing, setMetaAccountRefreshing] = useState(false)
  const [metaAccountError, setMetaAccountError] = useState('')
  const cachedOverview = getCachedApiResponse('/api/app/dashboard/overview', { params: { days: range } })
  const cachedCampaigns = getCachedApiResponse('/api/app/dashboard/campaigns', { params: { days: range } })
  const cachedActivity = getCachedApiResponse('/api/app/dashboard/activity', { params: { limit: 5 } })
  const [overview, setOverview] = useState(() => cachedOverview?.data ?? null)
  const [overviewRange, setOverviewRange] = useState(() => cachedOverview ? range : null)
  const [campaigns, setCampaigns] = useState(() => cachedCampaigns?.data ?? null)
  const [campaignsRange, setCampaignsRange] = useState(() => cachedCampaigns ? range : null)
  const [activity, setActivity] = useState(() => Array.isArray(cachedActivity?.data) ? cachedActivity.data.slice(0, 5) : [])
  const [activityLoading, setActivityLoading] = useState(() => !cachedActivity)
  const [overviewError, setOverviewError] = useState('')
  const [campaignError, setCampaignError] = useState('')
  const [activityError, setActivityError] = useState('')
  const [volumeView, setVolumeView] = useState('days')
  const [hourlyVolume, setHourlyVolume] = useState([])
  const [hourlyLoading, setHourlyLoading] = useState(false)
  const [hourlyError, setHourlyError] = useState('')

  const loadMetaAccount = useCallback(async (refresh = false, signal) => {
    if (metaAccountRef.current) {
      setMetaAccountLoading(false)
      setMetaAccountRefreshing(refresh)
    } else {
      setMetaAccountLoading(true)
    }
    setMetaAccountError('')

    try {
      const { data } = await api.get('/api/app/whatsapp/account-information', {
        signal,
        timeout: 30_000,
        params: refresh ? { refresh: 1 } : undefined,
        cache: !refresh,
      })
      if (!signal?.aborted) {
        metaAccountRef.current = data
        setMetaAccountInfo(data)
      }
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setMetaAccountError(errorMessage(requestError, 'Unable to retrieve WhatsApp account information from Meta.'))
      }
    } finally {
      if (!signal?.aborted) {
        setMetaAccountLoading(false)
        setMetaAccountRefreshing(false)
      }
    }
  }, [])

  useEffect(() => {
    if (!user?.id) return undefined
    const controller = new AbortController()
    void loadMetaAccount(false, controller.signal)
    return () => controller.abort()
  }, [loadMetaAccount, user?.id])

  const loadOverview = useCallback(async (signal) => {
    setOverviewError('')
    try {
      const { data } = await api.get('/api/app/dashboard/overview', {
        signal, timeout: 30_000, params: { days: range },
      })
      if (!signal?.aborted) {
        setOverview(data)
        setOverviewRange(range)
      }
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setOverviewError(errorMessage(requestError, 'Unable to load dashboard statistics.'))
      }
    }
  }, [range])

  const loadCampaigns = useCallback(async (signal) => {
    setCampaignError('')
    try {
      const { data } = await api.get('/api/app/dashboard/campaigns', {
        signal, timeout: 30_000, params: { days: range },
      })
      if (!signal?.aborted) {
        setCampaigns(data)
        setCampaignsRange(range)
      }
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setCampaignError(errorMessage(requestError, 'Unable to load campaign statistics.'))
      }
    }
  }, [range])

  const loadActivity = useCallback(async (signal, showLoading = false) => {
    if (showLoading) {
      setActivityLoading(true)
      setActivityError('')
    }
    try {
      const { data } = await api.get('/api/app/dashboard/activity', {
        signal, timeout: 30_000, params: { limit: 5 },
      })
      if (!signal?.aborted) {
        setActivity(Array.isArray(data) ? data.slice(0, 5) : [])
        setActivityError('')
      }
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setActivityError(errorMessage(requestError, 'Unable to load recent activity.'))
      }
    } finally {
      if (!signal?.aborted) setActivityLoading(false)
    }
  }, [])

  useEffect(() => {
    if (volumeView !== 'hours') return undefined

    const controller = new AbortController()
    const cached = getCachedApiResponse('/api/app/dashboard/hourly-volume', { params: { days: range } })
    if (cached && Array.isArray(cached.data)) setHourlyVolume(cached.data)
    setHourlyLoading(!cached)
    setHourlyError('')
    api.get('/api/app/dashboard/hourly-volume', { params: { days: range }, timeout: 30_000, signal: controller.signal })
      .then(({ data }) => {
        if (!controller.signal.aborted) setHourlyVolume(Array.isArray(data) ? data : [])
      })
      .catch((requestError) => {
        if (!controller.signal.aborted) setHourlyError(errorMessage(requestError, 'Unable to load hourly message volume.'))
      })
      .finally(() => {
        if (!controller.signal.aborted) setHourlyLoading(false)
      })

    return () => controller.abort()
  }, [range, volumeView])

  useEffect(() => {
    const controller = new AbortController()
    let refreshing = false
    const refresh = async () => {
      if (refreshing) return
      refreshing = true
      await Promise.all([
        loadOverview(controller.signal),
        loadCampaigns(controller.signal),
      ])
      refreshing = false
    }
    void refresh()
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') void refresh()
    }, 60_000)
    return () => {
      controller.abort()
      window.clearInterval(timer)
    }
  }, [loadCampaigns, loadOverview])

  useEffect(() => {
    const controller = new AbortController()
    const refresh = () => { void loadActivity(controller.signal) }
    refresh()
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') refresh()
    }, 60_000)
    return () => {
      controller.abort()
      window.clearInterval(timer)
    }
  }, [loadActivity])

  const setRange = (next) => {
    if (next === range) return
    const updated = new URLSearchParams(params)
    updated.set('range', String(next))
    setParams(updated, { replace: true })
  }

  const kpis = overview?.kpis || {}
  const volume = Array.isArray(overview?.volume?.series) ? overview.volume.series : []
  const onlineCount = (overview?.replies?.team || []).filter((member) => member.presence === 'online').length
  const hasBroadcasts = Number(kpis.broadcastDelivered) > 0
  const readRate = ratio(kpis.broadcastRead, kpis.broadcastDelivered)
  const previousReadRate = ratio(kpis.broadcastReadPrevious, kpis.broadcastDeliveredPrevious)
  const hour = new Date().getHours()
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
  const firstName = user?.name?.split(' ')[0] || 'there'
  const waiting = overview?.attention?.waiting || 0
  const oldest = overview?.attention?.oldestWaitingSince
    ? duration((Date.now() - new Date(overview.attention.oldestWaitingSince).getTime()) / 60000)
    : null
  const overviewLoading = !overviewError && overviewRange !== range
  const campaignsLoading = !campaignError && campaignsRange !== range
  const rangeLoading = overviewLoading || campaignsLoading || (volumeView === 'hours' && hourlyLoading)

  return (
    <div className="dash-page">
      <header className="dash-header dash-hero">
        <div className="dash-intro">
          <h1>{greeting}, {firstName} <span aria-hidden="true">👋</span></h1>
          <p>Here&apos;s what&apos;s happening with your WhatsApp CRM today.</p>
        </div>
        <img className="dash-hero-image" src="/img/dashbordwhatsaaplogo.png" alt="" />
        <div className="dash-toolbar">
          <div className="dash-range" role="group" aria-label="Dashboard date range" aria-busy={rangeLoading}>
            {RANGES.map((option) => (
              <button
                key={option.days}
                type="button"
                className={range === option.days ? 'is-active' : ''}
                aria-pressed={range === option.days}
                onClick={() => setRange(option.days)}
              >
                {option.label}
              </button>
            ))}
          </div>
          <details className="dash-new-menu">
            <summary className="dash-new-button"><Icon name="plus" size={15} /> New <Icon name="chevronDown" size={13} className="dash-new-chevron" /></summary>
            <div className="dash-new-popover">
              <Link href="/contacts"><Icon name="user" size={15} /> New contact</Link>
              <Link href="/broadcasts/new"><Icon name="radio" size={15} /> New broadcast</Link>
            </div>
          </details>
        </div>
      </header>

      {overviewError && (
        <div className="alert alert-error" role="alert">
          <Icon name="alertCircle" size={17} />
          <span>Dashboard statistics could not be loaded.</span>
          <button type="button" className="button button-sm button-secondary" onClick={() => { void loadOverview() }}>Try again</button>
        </div>
      )}
      <div className="dash-layout">
        <main className="dash-main">
          <AttentionRow data={overview} onlineCount={onlineCount} loading={overviewLoading} error={Boolean(overviewError)} />
          <div className="dash-kpis" aria-busy={overviewLoading}>
            <KpiCard
              title="Total conversations"
              value={kpis.newConversations}
              icon="chat"
              tone={KPI_TONES[0]}
              detail="Conversations created in this period"
              delta={change(kpis.newConversations, kpis.newConversationsPrevious)}
              comparison={`vs previous ${range}d`}
              values={volume.map((row) => row.newConversations)}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
            <KpiCard
              title="Messages sent"
              value={sum(volume.map((row) => row.outbound))}
              icon="send"
              tone={KPI_TONES[1]}
              detail="Agent and bot messages sent in this period"
              delta={change(sum(volume.map((row) => row.outbound)), kpis.messagesSentPrevious)}
              comparison={`vs previous ${range}d`}
              values={volume.map((row) => row.outbound)}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
            <KpiCard
              title="Messages received"
              value={sum(volume.map((row) => row.inbound))}
              icon="inbox"
              tone={KPI_TONES[2]}
              detail="Customer messages received in this period"
              delta={change(sum(volume.map((row) => row.inbound)), kpis.messagesReceivedPrevious)}
              comparison={`vs previous ${range}d`}
              values={volume.map((row) => row.inbound)}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
            <KpiCard
              title="Failed messages"
              value={sum(volume.map((row) => row.failed))}
              icon="alert"
              tone={KPI_TONES[3]}
              detail="Messages that failed to send in this period"
              delta={change(sum(volume.map((row) => row.failed)), kpis.failedMessagesPrevious)}
              comparison={`vs previous ${range}d`}
              values={volume.map((row) => row.failed)}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
          </div>

          <div className="dash-split dash-volume-row">
            <MessageVolume
              series={volume}
              hours={hourlyVolume}
              view={volumeView}
              onViewChange={setVolumeView}
              hourlyLoading={hourlyLoading}
              hourlyError={hourlyError}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
            <ConversationStatus statuses={overview?.conversationStatuses} loading={overviewLoading} error={Boolean(overviewError)} />
          </div>

          <div className="dash-split dash-single">
            <RecentActivity
              items={activity}
              loading={activityLoading}
              error={activityError}
              onRetry={() => { void loadActivity(undefined, true) }}
            />
          </div>

          <div className="dash-split">
            <ReplyQueue
              items={overview?.queue}
              team={overview?.replies?.team}
              replyTargetMinutes={overview?.replyTargetMinutes}
              loading={overviewLoading}
              error={Boolean(overviewError)}
            />
            <TeamCard team={overview?.replies?.team} loading={overviewLoading} error={Boolean(overviewError)} />
          </div>

          <CampaignsCard
            campaigns={campaigns}
            loading={campaignsLoading}
            error={campaignError}
            onRetry={() => { void loadCampaigns() }}
          />

          {overview && hasBroadcasts && readRate !== null && (
            <div className="dash-card dash-broadcast-summary">
              <div>
                <span>Broadcast read rate</span>
                <strong>{percent(readRate)}</strong>
                <small>{number(kpis.broadcastRead)} of {number(kpis.broadcastDelivered)} delivered messages read</small>
              </div>
              <div>
                <span>Previous period</span>
                <strong>{percent(previousReadRate)}</strong>
                <small>{previousReadRate === null ? 'Comparison unavailable' : `vs previous ${range}d`}</small>
              </div>
              <div>
                <span>Resolved conversations</span>
                <strong>{number(kpis.resolved)}</strong>
                <small>Closed in this period</small>
              </div>
            </div>
          )}
          <QuickActions />
        </main>
        <aside className="dash-side">
          <CostCalculator />
          <MessagingLimits info={metaAccountInfo} loading={metaAccountLoading} />
          <WhatsAppAccounts
            info={metaAccountInfo}
            loading={metaAccountLoading}
            error={metaAccountError}
            refreshing={metaAccountRefreshing}
            onRefresh={() => { void loadMetaAccount(true) }}
          />
        </aside>
      </div>
    </div>
  )
}
