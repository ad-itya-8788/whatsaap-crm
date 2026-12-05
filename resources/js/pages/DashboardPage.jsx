import { hasModuleAccess, hasPermission, moduleForPath } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link as InertiaLink } from '@inertiajs/react'
import { createPortal } from 'react-dom'
import { useSearchParams } from '../lib/navigation.js'
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import api, { getCachedApiResponse } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import { errorMessage, friendlyProviderMessage } from '../lib/utils.js'
import { useAuth } from '../context/AuthContext.jsx'

/*
 * Layout (WhatsApp Web):
 *   [ ChatList ]  [ AccountHeader        ]
 *   [  rows    ]  [ wallpaper: bubbles   ]
 *   user name, range chips, summary rows,  account limit, message volume,
 *   shortcuts                              conversation status, cost calculator
 */

/* ------------------------------------------------------------------ */
/* Constants                                                           */
/* ------------------------------------------------------------------ */

const RANGES = [
  { days: 1, label: 'Today' },
  { days: 7, label: '7 Days' },
  { days: 30, label: '30 Days' },
  { days: 90, label: '90 Days' },
]

const MESSAGE_COST_RATES = [
  { id: 'marketing', label: 'Marketing', rate: 0.9, icon: 'megaphone' },
  { id: 'utility', label: 'Utility', rate: 0.12, icon: 'bolt' },
  { id: 'authentication', label: 'Authentication', rate: 0.12, icon: 'shield' },
]
const MESSAGE_COST_GST_RATE = 18
const COST_PRESETS = [100, 500, 1000, 5000, 10000]

const CONVERSATION_STATUSES = [
  { key: 'open', label: 'Open', color: 'var(--accent-green)' },
  { key: 'pending', label: 'Pending', color: 'var(--accent-amber)' },
  { key: 'closed', label: 'Closed', color: 'var(--muted-foreground)' },
]

const QUICK_ACTIONS = [
  { href: '/contacts', icon: 'user', tone: 'green', label: 'New contact', detail: 'Add someone to your workspace' },
  { href: '/broadcasts/new', icon: 'radio', tone: 'blue', label: 'New broadcast', detail: 'Reach customers with a campaign' },
  { href: '/templates', icon: 'template', tone: 'purple', label: 'Message templates', detail: 'Manage approved WhatsApp content' },
  { href: '/inbox', icon: 'inbox', tone: 'amber', label: 'Open inbox', detail: 'Reply to waiting conversations' },
]

const inrFormatter = new Intl.NumberFormat('en-IN', {
  style: 'currency',
  currency: 'INR',
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
})

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

function number(value) {
  if (value === null || value === undefined || value === '') return '—'
  const parsed = Number(value)
  return Number.isFinite(parsed) ? new Intl.NumberFormat().format(parsed) : '—'
}

function percent(value) {
  return value === null || value === undefined ? '—' : `${Math.round(value * 100)}%`
}

function ratio(numerator, denominator) {
  return Number(denominator) > 0 ? Number(numerator) / Number(denominator) : null
}

function sum(values) {
  return (values || []).reduce((total, value) => total + (Number(value) || 0), 0)
}

function duration(minutes) {
  if (minutes === null || minutes === undefined) return '—'
  if (minutes < 60) return `${Math.round(minutes)}m`
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours}h ${Math.round(minutes % 60)}m`
  return `${Math.floor(hours / 24)}d ${hours % 24}h`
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

function formattedSyncDate(value) {
  const date = value ? new Date(value) : null
  return date && !Number.isNaN(date.getTime())
    ? new Intl.DateTimeFormat([], { dateStyle: 'medium', timeStyle: 'short' }).format(date)
    : 'Not synchronized'
}

function greetingFor(date = new Date()) {
  const hour = date.getHours()
  if (hour < 12) return 'Good morning'
  return hour < 17 ? 'Good afternoon' : 'Good evening'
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

function messagingCapacity(value) {
  if (value === 'Unlimited') return value
  return typeof value === 'number' ? number(value) : 'Unavailable'
}

/* ------------------------------------------------------------------ */
/* Shared building blocks                                              */
/* ------------------------------------------------------------------ */

/** Link that renders nothing (or plain text) when the user lacks module access. */
function Link({ href, children, preserveContent = false, className, ...props }) {
  const { user } = useAuth()
  if (!hasModuleAccess(user, moduleForPath(user, href))) return preserveContent ? <span className={className}>{children}</span> : null
  return <InertiaLink href={href} className={className} {...props}>{children}</InertiaLink>
}

function CountLoader({ tone = 'green' }) {
  return <span className={`dash-count-spinner tone-${tone}`} role="status" aria-label="Loading count" />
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
      <button type="button" className="dash-icon-button" title={`Copy ${label}`} aria-label={`Copy ${label}`} onClick={() => { void copy() }}>
        <Icon name={copyState === 'Copied' ? 'check' : 'copy'} size={13} />
      </button>
      {copyState && <small role="status">{copyState}</small>}
    </span>
  )
}

/* ------------------------------------------------------------------ */
/* Left pane — chat list                                               */
/* ------------------------------------------------------------------ */

function ChatRow({ icon, tone, value, label, meta, to, onClick, loading = false, error = false }) {
  const content = (
    <>
      <span className={`dash-avatar is-${tone}`}><Icon name={icon} size={20} /></span>
      <span className="dash-row-copy">
        <strong>{label}</strong>
        <small>{meta}</small>
      </span>
      <span className={`dash-badge is-${tone}`}>
        {loading ? <CountLoader tone={tone} /> : error ? '—' : number(value)}
      </span>
    </>
  )

  if (onClick) {
    return <button type="button" className="dash-row" onClick={onClick} disabled={loading || error}>{content}</button>
  }
  if (!to) return <div className="dash-row">{content}</div>
  return <Link preserveContent className="dash-row" href={to}>{content}</Link>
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
                  <Link preserveContent className="dash-failed-row" href={`/inbox?c=${message.conversationId}`} onClick={onClose} title={technical || undefined}>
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

function ChatList({ user, attention = {}, sent, loading, error, range, rangeBusy, onRangeChange }) {
  const [failedOpen, setFailedOpen] = useState(false)
  const shortcuts = QUICK_ACTIONS.filter((action) => hasModuleAccess(user, moduleForPath(user, action.href)))
  const closeFailed = useCallback(() => setFailedOpen(false), [])

  const displayName = user?.name?.trim() || 'there'
  const pending = loading || error
  const waiting = Number(attention.waiting)
  const oldest = attention.oldestWaitingSince
    ? duration((Date.now() - new Date(attention.oldestWaitingSince).getTime()) / 60000)
    : null

  const subtitle = pending || !Number.isFinite(waiting)
    ? 'Here’s what’s happening with your WhatsApp CRM.'
    : waiting > 0
      ? `${number(waiting)} ${waiting === 1 ? 'conversation is' : 'conversations are'} waiting for a reply.`
      : 'Your inbox is clear.'

  const waitingTone = pending ? 'amber' : attention.waitingOverTarget > 0 ? 'red' : attention.waiting > 0 ? 'amber' : 'green'
  const waitingMeta = loading
    ? 'Updating…'
    : error
      ? 'Unavailable'
      : oldest
        ? `Oldest ${oldest} · ${number(attention.waitingOverTarget || 0)} over target`
        : 'No conversations waiting'

  return (
    <aside className="dash-list" aria-label="Dashboard summary">
      <div className="dash-list-head">
        <span className="dash-me" aria-hidden="true">{(displayName[0] || 'A').toUpperCase()}</span>
        <div className="dash-greeting">
          <span className="dash-hello">{greetingFor()} <span aria-hidden="true">👋</span></span>
          <h1>{displayName}</h1>
          <p>{subtitle}</p>
        </div>
      </div>

      <div className="dash-chips" role="group" aria-label="Dashboard date range" aria-busy={rangeBusy}>
        {RANGES.map((option) => (
          <button
            key={option.days}
            type="button"
            className={`dash-chip${range === option.days ? ' is-active' : ''}`}
            aria-pressed={range === option.days}
            onClick={() => onRangeChange(option.days)}
          >
            {option.label}
          </button>
        ))}
      </div>

      <div className="dash-rows" aria-busy={loading}>
        <ChatRow
          icon="chat" tone={waitingTone} value={attention.waiting} label="Waiting" meta={waitingMeta}
          to="/inbox?filter=waiting" loading={loading} error={error}
        />
        <ChatRow
          icon="users" tone={pending ? 'blue' : attention.unassigned > 0 ? 'amber' : 'green'}
          value={attention.unassigned} label="Unassigned" meta="Conversations without an assignee"
          to="/inbox?filter=unassigned" loading={loading} error={error}
        />
        <ChatRow
          icon="alert" tone={pending || attention.failed > 0 ? 'red' : 'green'}
          value={attention.failed} label="Failed messages" meta="Delivery failures in the last 24 hours"
          onClick={() => setFailedOpen(true)} loading={loading} error={error}
        />
        <ChatRow
          icon="send" tone="blue" value={sent} label="Messages sent" meta="Selected date range"
          loading={loading} error={error}
        />
      </div>

      {shortcuts.length > 0 && (
        <>
          <h2 className="dash-list-label">Shortcuts</h2>
          <div className="dash-rows">
            {shortcuts.map((action) => (
              <Link className="dash-row" href={action.href} key={action.href}>
                <span className={`dash-avatar is-${action.tone}`}><Icon name={action.icon} size={20} /></span>
                <span className="dash-row-copy">
                  <strong>{action.label}</strong>
                  <small>{action.detail}</small>
                </span>
                <Icon name="arrowRight" size={15} className="dash-row-arrow" />
              </Link>
            ))}
          </div>
        </>
      )}

      <FailedMessagesDialog open={failedOpen} messages={attention.failedMessages || []} total={attention.failed || 0} onClose={closeFailed} />
    </aside>
  )
}

/* ------------------------------------------------------------------ */
/* Right pane — account header + details modal                         */
/* ------------------------------------------------------------------ */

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
  const sourceLabel = {
    cached: 'Cached Meta response',
    refreshing: 'Cached response · refreshing in background',
    live: 'Live Meta response',
  }[info?.cache_status] || 'Unavailable'
  const diagnostics = Object.entries(info?.errors || {})
  const hasValue = ([, value]) => value !== null && value !== undefined && value !== ''

  const profileRows = [
    ['Business name', business.name || info?.business_name || waba.name],
    ['Description', profile.description || profile.about],
    ['Address', profile.address],
    ['Website', profile.websites],
    ['Business email', profile.email],
    ['Business category', profile.vertical],
  ].filter(hasValue)

  const statusRows = [
    ['Connection status', phone.status || 'Not returned by Meta'],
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
  ].filter(hasValue)

  const idRows = [
    ['Phone Number ID', info?.phone_number_id],
    ['WhatsApp Business Account ID', info?.waba_id],
    ['Meta Business ID', info?.business_id],
    ['Meta App ID', info?.app_id],
    ['Token issuing Meta App ID', permissions.token_app_id],
  ]

  useEffect(() => {
    const previousOverflow = document.body.style.overflow
    const closeOnEscape = (event) => { if (event.key === 'Escape') onClose() }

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
              : <span className="dash-avatar is-green"><Icon name="whatsapp" size={20} /></span>}
            <div className="dash-profile-copy">
              <strong>{metaLabel(phone.verified_name || waba.name || business.name)}</strong>
              <span>{metaLabel(phone.display_phone_number, 'Phone number not returned by Meta')}</span>
            </div>
            <span className={`dash-status-pill is-${metaStatusTone(phone.status)}`}>{metaLabel(phone.status)}</span>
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
                const isQuality = label === 'Quality rating'
                return (
                  <div key={label}>
                    <span>{label}</span>
                    <strong className={`dash-meta-status is-${isQuality ? qualityTone : metaStatusTone(value)}`}>
                      {isQuality ? qualityText : metaLabel(value)}
                    </strong>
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
                <div className="dash-meta-detail-grid">
                  <div><span>WhatsApp management</span><strong>{permissions.metadata_access ? 'Granted' : 'Not granted'}</strong></div>
                  <div><span>WhatsApp messaging</span><strong>{permissions.messaging_access ? 'Granted' : 'Not granted'}</strong></div>
                  <div><span>Business portfolio discovery</span><strong>{permissions.portfolio_access ? 'Granted' : 'Not granted (only needed for discovery)'}</strong></div>
                  <div><span>Granted scopes</span><strong>{permissions.granted?.length ? permissions.granted.join(', ') : 'Not returned by Meta'}</strong></div>
                </div>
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

/** Chat header: your WhatsApp Business number. */
function AccountHeader({ info, loading, error, refreshing, onRefresh }) {
  const { user } = useAuth()
  const [detailsOpen, setDetailsOpen] = useState(false)
  const closeDetails = useCallback(() => setDetailsOpen(false), [])

  const phone = info?.phone || {}
  const profile = info?.profile || {}
  const canViewDiagnostics = hasModuleAccess(user, moduleForPath(user, '/settings'))
  const initialLoad = loading && !info

  return (
    <>
      <header className="dash-chat-head" aria-busy={loading || refreshing}>
        {profile.profile_picture_url
          ? <img className="dash-profile-picture" src={profile.profile_picture_url} alt="" onError={(event) => { event.currentTarget.hidden = true }} />
          : <span className="dash-avatar is-green"><Icon name="whatsapp" size={20} /></span>}
        <div className="dash-profile-copy">
          <strong>{metaLabel(phone.verified_name || info?.waba?.name || info?.business?.name, 'WhatsApp Business')}</strong>
          <span>{metaLabel(phone.display_phone_number, initialLoad ? 'Loading…' : 'Phone number unavailable')}</span>
        </div>
        {phone.status && <span className={`dash-status-pill is-${metaStatusTone(phone.status)}`}>{metaLabel(phone.status)}</span>}
        <div className="dash-head-actions">
          <button type="button" className="dash-icon-button" onClick={() => setDetailsOpen(true)} aria-label="View WhatsApp account details" title="View account details">
            <Icon name="eye" size={17} />
          </button>
          <button type="button" className="dash-icon-button" onClick={onRefresh} disabled={loading || refreshing} aria-label="Refresh WhatsApp account information" title="Refresh from Meta">
            <Icon name="refresh" size={17} className={refreshing ? 'is-spinning' : ''} />
          </button>
        </div>
      </header>
      {detailsOpen && (
        <MetaAccountDetailsModal info={info} error={error} canViewDiagnostics={canViewDiagnostics} onClose={closeDetails} />
      )}
    </>
  )
}

/** Bubble with quality, tier and messaging-limit usage. */
function AccountLimitBubble({ info, loading, error }) {
  const phone = info?.phone || {}
  const limit = info?.messaging_limit || {}
  const [qualityText, qualityTone] = qualityRating(phone.quality_rating)
  const initialLoad = loading && !info

  const usage = Number(limit.usage_percent)
  const hasUsage = limit.usage_percent !== null && limit.usage_percent !== undefined && Number.isFinite(usage)
  const usageWidth = Math.min(100, Math.max(0, usage))
  const usageTone = usage >= 90 ? 'red' : usage >= 70 ? 'amber' : 'green'

  return (
    <section className="dash-card" aria-label="WhatsApp messaging limit">
      <div className="dash-card-head">
        <div><h2>Account health</h2><p>Quality and messaging limit from Meta</p></div>
      </div>
      <dl className="dash-facts">
        <div><dt>Quality rating</dt><dd className={`is-${qualityTone}`}>{initialLoad ? <CountLoader /> : qualityText}</dd></div>
        <div><dt>Messaging tier</dt><dd>{initialLoad ? <CountLoader /> : metaLabel(limit.tier, 'Unavailable')}</dd></div>
      </dl>
      <div className="dash-limit">
        <div className="dash-limit-row">
          <span>WhatsApp messaging limit</span>
          <strong>{initialLoad ? <CountLoader /> : messagingCapacity(limit.value)}</strong>
        </div>
        {hasUsage && (
          <>
            <div className="dash-meter" role="progressbar" aria-label="Messaging limit usage" aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(usageWidth)}>
              <span className={`is-${usageTone}`} style={{ width: `${usageWidth}%` }} />
            </div>
            <small>{Math.round(usage)}% of the {limit.rolling_window_hours || 24}-hour limit used</small>
          </>
        )}
      </div>
      {error && !info && <p className="dash-inline-error" role="alert">{error}</p>}
    </section>
  )
}

/* ------------------------------------------------------------------ */
/* Right pane — bubbles                                                */
/* ------------------------------------------------------------------ */

function MessageVolume({ series, hours, view, onViewChange, hourlyLoading, hourlyError, loading, error }) {
  const isHours = view === 'hours'
  const rows = Array.isArray(isHours ? hours : series) ? (isHours ? hours : series) : []
  const totalOf = (row) => (Number(row.inbound) || 0) + (Number(row.outbound) || 0)

  const totalInbound = sum(series.map((row) => row.inbound))
  const totalOutbound = sum(series.map((row) => row.outbound))
  const average = rows.length ? Math.round(sum(rows.map(totalOf)) / rows.length) : 0
  const busiest = rows.reduce((best, row) => (totalOf(row) > (best?.total ?? -1) ? { row, total: totalOf(row) } : best), null)
  const hasData = rows.some((row) => totalOf(row) > 0)
  const busiestLabel = busiest?.total > 0
    ? isHours ? formatHour(busiest.row.hour) : dayLabel(busiest.row.date, rows.length)
    : '—'

  const statValue = (value, tone) => (loading ? <CountLoader tone={tone} /> : error ? '—' : number(value))
  const formatLabel = (value) => (isHours ? formatHour(value) : dayLabel(value, rows.length))

  let body
  if (loading || (isHours && hourlyLoading)) {
    body = <div className="dash-chart-loading" role="status" aria-label="Loading message volume"><span className="dash-loading-spinner" aria-hidden="true" /></div>
  } else if (error) {
    body = <div className="dash-chart-message is-error">Message volume unavailable.</div>
  } else if (isHours && hourlyError) {
    body = <div className="dash-chart-message is-error" role="alert">{hourlyError}</div>
  } else if (!rows.length) {
    body = <div className="dash-chart-message">Message history unavailable for this period.</div>
  } else if (!hasData) {
    body = <div className="dash-chart-message">No messages in this period.</div>
  } else {
    body = (
      <div className="dash-chart" role="img" aria-label={`Message volume ${isHours ? 'by hour' : 'by day'}`}>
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
              dataKey={isHours ? 'hour' : 'date'}
              tickFormatter={formatLabel}
              interval={rows.length > 30 ? Math.floor(rows.length / 7) : rows.length > 12 ? 2 : 0}
              tick={{ fill: 'var(--muted)', fontSize: 10 }}
              axisLine={false}
              tickLine={false}
            />
            <YAxis width={38} tick={{ fill: 'var(--muted)', fontSize: 10 }} axisLine={false} tickLine={false} />
            <Tooltip
              labelFormatter={formatLabel}
              formatter={(value, name) => [number(value), name === 'inbound' ? 'Incoming' : 'Outgoing']}
              contentStyle={{ border: 0, borderRadius: 8, background: 'var(--popover)', color: 'var(--foreground)' }}
            />
            <Area type="monotone" dataKey="inbound" name="inbound" stroke="var(--accent-green)" strokeWidth={2.5} fill="url(#dashInboundFill)" activeDot={{ r: 4 }} />
            <Area type="monotone" dataKey="outbound" name="outbound" stroke="var(--accent-blue)" strokeWidth={2.5} fill="url(#dashOutboundFill)" activeDot={{ r: 4 }} />
          </AreaChart>
        </ResponsiveContainer>
      </div>
    )
  }

  return (
    <section className="dash-card dash-volume">
      <div className="dash-card-head">
        <div>
          <h2>Message volume</h2>
          <p>Incoming and outgoing messages</p>
        </div>
        <div className="dash-chips" role="group" aria-label="Message volume view">
          <button type="button" className={`dash-chip${!isHours ? ' is-active' : ''}`} aria-pressed={!isHours} onClick={() => onViewChange('days')}>By day</button>
          <button type="button" className={`dash-chip${isHours ? ' is-active' : ''}`} aria-pressed={isHours} onClick={() => onViewChange('hours')}>Busiest hours</button>
        </div>
      </div>
      <div className="dash-volume-stats">
        <div><span>Incoming</span><strong className="is-blue">{statValue(totalInbound, 'blue')}</strong></div>
        <div><span>Outgoing</span><strong className="is-green">{statValue(totalOutbound, 'green')}</strong></div>
        <div><span>Average / {isHours ? 'hour' : 'day'}</span><strong>{statValue(average, 'purple')}</strong></div>
        <div><span>{isHours ? 'Busiest hour' : 'Busiest day'}</span><strong>{loading || error ? '—' : busiestLabel}</strong></div>
      </div>
      <div className="dash-legend">
        <span><i className="dash-legend-dot is-in" /> Incoming</span>
        <span><i className="dash-legend-dot is-out" /> Outgoing</span>
      </div>
      {body}
    </section>
  )
}

function ConversationStatus({ statuses, loading, error }) {
  const rows = CONVERSATION_STATUSES.map((item) => ({ ...item, value: Number(statuses?.[item.key]) || 0 }))
  const visibleRows = rows.filter((row) => row.value > 0)
  const total = sum(rows.map((item) => item.value))

  const legend = (
    <ul className="dash-status-legend">
      {rows.map((row) => (
        <li key={row.key}>
          <span className="dash-status-name"><i style={{ background: row.color }} />{row.label}</span>
          <strong>{number(row.value)}</strong>
          <small>{total === 0 ? '0%' : percent(ratio(row.value, total))}</small>
        </li>
      ))}
    </ul>
  )

  let body
  if (loading) {
    body = <div className="dash-chart-loading" role="status" aria-label="Loading conversation statuses"><span className="dash-loading-spinner" /></div>
  } else if (error) {
    body = <div className="dash-chart-message is-error">Conversation status unavailable.</div>
  } else if (total === 0) {
    body = (
      <div className="dash-status-content">
        <div className="dash-status-donut is-empty" role="img" aria-label="0 total conversations">
          <span className="dash-status-total"><strong>0</strong><small>Total</small></span>
        </div>
        {legend}
      </div>
    )
  } else {
    body = (
      <div className="dash-status-content">
        <div className="dash-status-donut" role="img" aria-label={`${number(total)} total conversations`}>
          <ResponsiveContainer width="100%" height="100%">
            <PieChart>
              <Pie data={visibleRows} dataKey="value" nameKey="label" innerRadius="68%" outerRadius="92%" paddingAngle={2} stroke="none">
                {visibleRows.map((row) => <Cell key={row.key} fill={row.color} />)}
              </Pie>
              <Tooltip formatter={(value, name) => [number(value), name]} />
            </PieChart>
          </ResponsiveContainer>
          <span className="dash-status-total"><strong>{number(total)}</strong><small>Total</small></span>
        </div>
        {legend}
      </div>
    )
  }

  return (
    <section className="dash-card dash-status-card">
      <div className="dash-card-head">
        <div><h2>Conversation status</h2><p>Current status across conversations</p></div>
      </div>
      {body}
    </section>
  )
}

function CostCalculator() {
  const [quantity, setQuantity] = useState('1000')
  const [category, setCategory] = useState('marketing')
  const selectedRate = MESSAGE_COST_RATES.find((item) => item.id === category) || MESSAGE_COST_RATES[0]
  const messageCount = Math.floor(Math.max(0, Number(quantity) || 0))
  const subtotal = messageCount * selectedRate.rate
  const gstAmount = (subtotal * MESSAGE_COST_GST_RATE) / 100
  const total = subtotal + gstAmount

  return (
    <section className="dash-card is-out dash-calculator">
      <div className="dash-card-head">
        <div className="dash-title-row">
          <span className="dash-avatar is-green"><Icon name="chart" size={17} /></span>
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
            <strong>{inrFormatter.format(item.rate)}<small> / msg</small></strong>
          </button>
        ))}
      </div>
      <div className="dash-calc-rate">
        <span>Selected rate</span>
        <strong>{inrFormatter.format(selectedRate.rate)} / message</strong>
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
        {COST_PRESETS.map((amount) => (
          <button key={amount} type="button" className={Number(quantity) === amount ? 'is-active' : ''} onClick={() => setQuantity(String(amount))}>
            {new Intl.NumberFormat('en-IN').format(amount)}
          </button>
        ))}
      </div>
      <div className="dash-calc-totals">
        <div><span>Subtotal</span><strong>{inrFormatter.format(subtotal)}</strong></div>
        <div><span>GST ({MESSAGE_COST_GST_RATE}%)</span><strong>{inrFormatter.format(gstAmount)}</strong></div>
        <div className="dash-calc-total"><span>Estimated total</span><strong>{inrFormatter.format(total)}</strong></div>
      </div>
      <small className="dash-calc-disclaimer">Predefined rounded estimates, not exact official Meta billing rates.</small>
    </section>
  )
}

/* ------------------------------------------------------------------ */
/* Page                                                                */
/* ------------------------------------------------------------------ */

export default function DashboardPage() {
  const { user } = useAuth()
  const [params, setParams] = useSearchParams()
  const rawRange = Number(params.get('range'))
  const range = RANGES.some((option) => option.days === rawRange) ? rawRange : 7

  // WhatsApp (Meta) account information
  const cachedMetaAccount = getCachedApiResponse('/api/app/whatsapp/account-information')
  const [metaAccountInfo, setMetaAccountInfo] = useState(() => cachedMetaAccount?.data ?? null)
  const metaAccountRef = useRef(cachedMetaAccount?.data ?? null)
  const [metaAccountLoading, setMetaAccountLoading] = useState(() => !cachedMetaAccount)
  const [metaAccountRefreshing, setMetaAccountRefreshing] = useState(false)
  const [metaAccountError, setMetaAccountError] = useState('')

  // Dashboard overview + hourly volume
  const cachedOverview = getCachedApiResponse('/api/app/dashboard/overview', { params: { days: range } })
  const [overview, setOverview] = useState(() => cachedOverview?.data ?? null)
  const [overviewRange, setOverviewRange] = useState(() => (cachedOverview ? range : null))
  const [overviewError, setOverviewError] = useState('')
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

  // Load now, then refresh every minute while the tab is visible.
  useEffect(() => {
    const controller = new AbortController()
    let refreshing = false
    const refresh = async () => {
      if (refreshing) return
      refreshing = true
      await loadOverview(controller.signal)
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
  }, [loadOverview])

  const setRange = (next) => {
    if (next === range) return
    const updated = new URLSearchParams(params)
    updated.set('range', String(next))
    setParams(updated, { replace: true })
  }

  const volume = Array.isArray(overview?.volume?.series) ? overview.volume.series : []
  const overviewLoading = !overviewError && overviewRange !== range
  const rangeLoading = overviewLoading || (volumeView === 'hours' && hourlyLoading)
  const hasOverviewError = Boolean(overviewError)
  const datePill = range === 1 ? 'Today' : `Last ${range} days`

  return (
    <div className="dash-page">
      {overviewError && (
        <div className="alert alert-error" role="alert">
          <Icon name="alertCircle" size={17} />
          <span>Dashboard statistics could not be loaded.</span>
          <button type="button" className="button button-sm button-secondary" onClick={() => { void loadOverview() }}>Try again</button>
        </div>
      )}

      <div className="dash-wa">
        <ChatList
          user={user}
          attention={overview?.attention}
          sent={sum(volume.map((row) => row.outbound))}
          loading={overviewLoading}
          error={hasOverviewError}
          range={range}
          rangeBusy={rangeLoading}
          onRangeChange={setRange}
        />

        <section className="dash-chat" aria-label="Workspace insights">
          <AccountHeader
            info={metaAccountInfo}
            loading={metaAccountLoading}
            error={metaAccountError}
            refreshing={metaAccountRefreshing}
            onRefresh={() => { void loadMetaAccount(true) }}
          />
          <div className="dash-wallpaper">
            <span className="dash-date-pill">{datePill}</span>
            {metaAccountInfo?.connection_status === 'disconnected' && (
              <section className="dash-card">
                <h2>Connect WhatsApp to start messaging</h2>
                {user?.is_owner && hasPermission(user, 'settings', 'edit') &&
                  <InertiaLink className="button button-primary" href="/onboarding/whatsapp">Connect WhatsApp</InertiaLink>}
              </section>
            )}
            <AccountLimitBubble info={metaAccountInfo} loading={metaAccountLoading} error={metaAccountError} />
            <MessageVolume
              series={volume}
              hours={hourlyVolume}
              view={volumeView}
              onViewChange={setVolumeView}
              hourlyLoading={hourlyLoading}
              hourlyError={hourlyError}
              loading={overviewLoading}
              error={hasOverviewError}
            />
            <div className="dash-grid-2">
              <ConversationStatus statuses={overview?.conversationStatuses} loading={overviewLoading} error={hasOverviewError} />
              <CostCalculator />
            </div>
          </div>
        </section>
      </div>
    </div>
  )
}