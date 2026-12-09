import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { errorMessage, extractList, formatDate } from '../../lib/utils.js'
import ConfirmDialog from '../common/ConfirmDialog.jsx'
import Icon from '../common/Icon.jsx'
import { useToast } from '../common/ToastProvider.jsx'

function retryDeadline(header, now = Date.now()) {
  const value = String(header ?? '').trim()
  if (/^\d+$/.test(value)) return now + Math.max(1, Number(value)) * 1000
  const date = Date.parse(value)
  return Number.isFinite(date) ? Math.max(now + 1000, date) : now + 60_000
}

function deliveryError(data) {
  if (!data?.message) return ''
  return data.smtp_code ? `${data.message} SMTP code ${data.smtp_code}.` : data.message
}

export default function TeamInvitations({ roles, showForm, onClose }) {
  const toast = useToast()
  const [list, setList] = useState([])
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [emailBusy, setEmailBusy] = useState(false)
  const [revoking, setRevoking] = useState(null)
  const [url, setUrl] = useState('')
  const [invitationId, setInvitationId] = useState(null)
  const [inviteToken, setInviteToken] = useState('')
  const [inviteEmail, setInviteEmail] = useState('')
  const [resendLink, setResendLink] = useState('')
  const [emailSent, setEmailSent] = useState(false)
  const [emailError, setEmailError] = useState('')
  const [retryAt, setRetryAt] = useState(0)
  const [retrySeconds, setRetrySeconds] = useState(0)

  const load = useCallback(async (signal) => {
    setLoading(true)
    setError('')
    try {
      const { data } = await api.get('/api/app/invitations', { params: { page }, signal })
      if (signal?.aborted) return
      setLastPage(data.last_page)
      if (page > data.last_page) setPage(data.last_page)
      setList(extractList(data))
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setError(errorMessage(requestError, 'Unable to load pending invitations.'))
      }
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [page])

  useEffect(() => {
    const controller = new AbortController()
    void load(controller.signal)
    return () => controller.abort()
  }, [load])

  useEffect(() => {
    if (!retryAt) return
    const tick = () => {
      const seconds = Math.max(0, Math.ceil((retryAt - Date.now()) / 1000))
      setRetrySeconds(seconds)
      if (!seconds) setRetryAt(0)
    }
    const timer = window.setInterval(tick, 1000)
    return () => window.clearInterval(timer)
  }, [retryAt])

  async function create(event) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/api/app/invitations', {
        role: form.get('role'),
        label: form.get('label') || null,
        invitee_name: form.get('invitee_name') || null,
        email: form.get('email') || null,
        expiresInDays: Number(form.get('expiresInDays')),
      })
      const invitationUrl = new URL(data.path, window.location.origin)
      setUrl(invitationUrl.href)
      setInvitationId(data.invitation.id)
      setInviteToken(invitationUrl.pathname.split('/').pop())
      setInviteEmail(data.invitation.email || '')
      setEmailSent(data.email_delivery?.status === 'accepted')
      setEmailError(['failed', 'processing'].includes(data.email_delivery?.status) ? deliveryError(data.email_delivery) : '')
      if (page === 1) void load()
      else setPage(1)
    } catch (requestError) {
      setError(errorMessage(requestError, 'Unable to create the invitation.'))
    } finally {
      setBusy(false)
    }
  }

  function close() {
    setUrl('')
    setInvitationId(null)
    setInviteToken('')
    setInviteEmail('')
    setEmailSent(false)
    setEmailError('')
    onClose()
  }

  async function sendEmail(existing) {
    if (emailBusy || Date.now() < retryAt) return
    const id = existing?.id ?? invitationId
    setEmailBusy(true)
    setEmailError('')
    if (existing) setResendLink('')
    const updateLink = (path) => {
      if (!path) return
      const link = new URL(path, window.location.origin)
      if (existing) setResendLink(link.href)
      else {
        setUrl(link.href)
        setInviteToken(link.pathname.split('/').pop())
      }
    }
    try {
      const { data } = await api.post(`/api/app/invitations/${id}/send-email`, existing ? {} : { token: inviteToken })
      updateLink(data.path)
      if (!existing) setEmailSent(data.status === 'accepted')
      if (data.status === 'accepted') toast.success(data.message)
    } catch (requestError) {
      updateLink(requestError.response?.data?.path)
      if (requestError.response?.status === 429) {
        const now = Date.now()
        const deadline = retryDeadline(requestError.response.headers?.['retry-after'], now)
        setRetryAt(deadline)
        setRetrySeconds(Math.ceil((deadline - now) / 1000))
      }
      setEmailError(deliveryError(requestError.response?.data) || errorMessage(requestError, 'Unable to send the invitation email.'))
    } finally {
      setEmailBusy(false)
    }
  }

  async function revoke() {
    setBusy(true)
    setError('')
    try {
      await api.delete(`/api/app/invitations/${revoking.id}`)
      setRevoking(null)
      await load()
      toast.success('Invitation revoked.')
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to revoke the invitation.'))
    } finally {
      setBusy(false)
    }
  }

  async function copy(link = url) {
    try {
      await navigator.clipboard.writeText(link)
      toast.success('Invitation link copied.')
    } catch {
      toast.error('Select and copy the invitation link.')
    }
  }

  return (
    <section className="team-card team-invitations">
      <header className="tm-invite-head">
        <span className="tm-invite-icon"><Icon name="mail" size={18} /></span>
        <div>
          <h2>Pending invitations</h2>
          <p>One-time links waiting for teammates to join this workspace.</p>
        </div>
      </header>
      {error && !showForm && <div className="alert alert-error" role="alert">{error}</div>}
      {!showForm && emailError && <div className="alert alert-error" role="alert">{emailError}</div>}
      {!showForm && resendLink && (
        <div className="team-actions">
          <input className="input" aria-label="New invitation link" readOnly value={resendLink} onFocus={(event) => event.currentTarget.select()} />
          <button type="button" className="button button-sm button-secondary" onClick={() => copy(resendLink)}>Copy new link</button>
        </div>
      )}
      {showForm && (
        <div className="modal-backdrop" onMouseDown={(event) => { if (!busy && !emailBusy && event.target === event.currentTarget) close() }}>
          <div className="confirm-dialog member-invite-dialog" role="dialog" aria-modal="true" aria-labelledby="member-invite-title">
            <h2 id="member-invite-title">{url ? 'Invitation created' : 'Invite a team member'}</h2>
            {url ? (
              <div className="team-form">
                <p>Copy this one-time link to share it manually. Resending from the list creates a new link.</p>
                {inviteEmail && <p>Invitation for {inviteEmail}</p>}
                {emailSent && <p role="status">Mail provider accepted the email for delivery.</p>}
                {emailError && <div className="alert alert-error" role="alert">{emailError}</div>}
                {inviteEmail && !emailSent && retrySeconds > 0 && (
                  <div className="team-invite-cooldown">
                    <Icon name="clock" size={16} />
                    <span role="status">Email sending is temporarily limited. You can still share the link.</span>
                    <strong aria-hidden="true">{retrySeconds}s</strong>
                  </div>
                )}
                <input className="input" aria-label="Invitation link" readOnly value={url} onFocus={(event) => event.currentTarget.select()} />
                <div className="team-actions">
                  <button type="button" className="button button-primary" onClick={() => copy()}>Copy link</button>
                  <a className="button button-secondary" href={`https://wa.me/?text=${encodeURIComponent(`Join our Aayojan AI Ping workspace: ${url}`)}`} target="_blank" rel="noreferrer">Send via WhatsApp</a>
                  {inviteEmail && <button type="button" className="button button-secondary" disabled={emailBusy || emailSent || retrySeconds > 0} onClick={() => sendEmail()}>
                    {emailBusy ? 'Sending email…' : emailSent ? 'Email accepted' : 'Retry email'}
                  </button>}
                  <button type="button" className="button button-secondary" disabled={emailBusy} onClick={close}>Done</button>
                </div>
              </div>
            ) : (
              <form className="team-form" onSubmit={create}>
                <p>Create a one-time invitation link. Add a name and email to send it by email.</p>
                {error && <div className="alert alert-error" role="alert">{error}</div>}
                <div className="form-grid">
                  <label className="field">Role<select className="select" name="role" defaultValue="agent">{roles.map((role) => <option key={role.id} value={role.slug}>{role.name}</option>)}</select></label>
                  <label className="field">Expires after<select className="select" name="expiresInDays" defaultValue="7"><option value="1">1 day</option><option value="7">7 days</option><option value="30">30 days</option></select></label>
                </div>
                <label className="field">Invitee name (optional)<input className="input" name="invitee_name" maxLength={120} autoComplete="name" /></label>
                <label className="field">Invitee email (optional)<input className="input" type="email" name="email" maxLength={255} autoComplete="email" /></label>
                <label className="field">Label (optional)<input className="input" name="label" maxLength={80} /></label>
                <div className="team-actions">
                  <button type="submit" className="button button-primary" disabled={busy}>{busy ? 'Creating…' : 'Create invitation'}</button>
                  <button type="button" className="button button-secondary" disabled={busy} onClick={close}>Cancel</button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}
      {!loading && !list.length && !error ? (
        <div className="tm-invite-empty">
          <span className="tm-invite-empty-icon"><Icon name="mail" size={24} /></span>
          <strong>No pending invitations</strong>
          <p>Invite a teammate to create a one-time join link. It will appear here until it expires or is revoked.</p>
        </div>
      ) : (
        <div className="table-wrap">
          <table className="data-table tm-invite-table">
            <thead><tr><th>Label</th><th>Role</th><th>Expires</th><th>Actions</th></tr></thead>
            <tbody>
              {list.map((invite) => <tr key={invite.id}>
                <td>{invite.label || '—'}</td>
                <td><span className={`role-badge role-${invite.role}`}>{invite.role}</span></td>
                <td>{formatDate(invite.expires_at)}</td>
                <td>
                  {invite.email && <button type="button" className="button button-sm button-secondary"
                    disabled={emailBusy || retrySeconds > 0} onClick={() => sendEmail(invite)}>Resend email</button>}
                  <button type="button" className="button button-sm button-secondary" onClick={() => setRevoking(invite)}><Icon name="trash" size={14} /> Revoke</button></td>
              </tr>)}
              {loading && <tr><td colSpan="4">
                <div className="loading-state loading-state--blue loading-state--compact" role="status" aria-label="Loading team invitations">
                  <span className="loading-state__ring"><Icon name="users" /></span>
                  <span className="loading-state__title">Loading Invitations</span>
                </div>
              </td></tr>}
            </tbody>
          </table>
        </div>
      )}
      {lastPage > 1 && (
        <div className="pagination">
          <span className="muted">Page {page} of {lastPage}</span>
          <div className="pagination-actions">
            <button type="button" className="button button-sm button-secondary" disabled={loading || page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
            <button type="button" className="button button-sm button-secondary" disabled={loading || page >= lastPage} onClick={() => setPage(page + 1)}>Next</button>
          </div>
        </div>
      )}
      <ConfirmDialog open={Boolean(revoking)} title="Revoke invitation?" message="Anyone with this link will lose access to it." confirmLabel="Revoke invitation" busy={busy} onConfirm={revoke} onCancel={() => setRevoking(null)} />
    </section>
  )
}
