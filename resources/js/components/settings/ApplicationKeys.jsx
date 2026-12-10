import { useEffect, useMemo, useRef, useState } from 'react'
import { Ban, CalendarDays, CheckCircle2, Code2, FileText, KeyRound, Megaphone, MessageSquare, Network, PauseCircle, Users } from 'lucide-react'
import ConfirmDialog from '../common/ConfirmDialog.jsx'
import Icon from '../common/Icon.jsx'
import { CopyButton } from './ApiEnquiryGuide.jsx'
import '../../styles/api-key-dashboard.css'

const groups = [
  ['Messaging', 'Access messages and conversations', MessageSquare, ['messages:send', 'messages:read', 'conversations:read']],
  ['Contacts', 'Access workspace contacts', Users, ['contacts:read', 'contacts:write']],
  ['Enquiry & Templates', 'Access enquiries and WhatsApp templates', FileText, ['enquiries:send', 'template-mappings:read', 'templates:read']],
  ['Broadcasts', 'Launch broadcast campaigns', Megaphone, ['broadcasts:send']],
  ['Webhooks & Integrations', 'Manage webhook subscriptions', Network, ['webhooks:manage']],
]
const cards = [['Total API Keys', KeyRound, 'total'], ['Active', CheckCircle2, 'active'], ['Disabled', PauseCircle, 'disabled'], ['Expired', CalendarDays, 'expired'], ['Revoked', Ban, 'revoked']]
const perPage = 5
const date = (value, time = false) => value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', ...(time && { timeStyle: 'short' }) }).format(new Date(value)) : 'Never'
const localDate = (value) => {
  if (!value) return ''
  const date = new Date(value)
  return new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
}

function ScopeCheckbox({ scopes, selected, toggle, label }) {
  const count = scopes.filter((scope) => selected.includes(scope)).length
  const checked = count === scopes.length
  return <input type="checkbox" aria-label={label} checked={checked} disabled={!scopes.length}
    ref={(node) => { if (node) node.indeterminate = count > 0 && !checked }}
    onChange={() => toggle(scopes, !checked)} />
}

function KeyDrawer({ editor, availableScopes, labels, busy, error, onClose, onSave, keyState }) {
  const { key, details } = editor
  const dialog = useRef(null)
  const submitting = useRef(false)
  const [name, setName] = useState(key?.name ?? '')
  const [expires, setExpires] = useState(localDate(key?.expires_at))
  const [selected, setSelected] = useState(key?.scopes ?? [])
  const [closing, setClosing] = useState(false)
  const dirty = name !== (key?.name ?? '') || expires !== localDate(key?.expires_at)
    || selected.length !== (key?.scopes?.length ?? 0) || selected.some((scope) => !key?.scopes?.includes(scope))
  useEffect(() => {
    const node = dialog.current
    node.showModal()
    return () => { if (node.open) node.close() }
  }, [])
  const close = (saved = false) => {
    if (closing || (!saved && (busy || submitting.current))) return
    if (!saved && !details && dirty && !window.confirm('Discard unsaved API key changes?')) return
    setClosing(true)
  }
  const toggle = (scopes, checked) => setSelected((current) => checked ? [...new Set([...current, ...scopes])] : current.filter((scope) => !scopes.includes(scope)))
  const submit = async (event) => {
    event.preventDefault()
    if (submitting.current || busy || closing || details || !name.trim()) return
    submitting.current = true
    try {
      const saved = await onSave(key, {
        name: name.trim(), scopes: selected,
        ...((!key || expires !== localDate(key.expires_at)) && { expires_at: expires ? new Date(expires).toISOString() : null }),
      })
      if (saved) close(true)
    } finally {
      submitting.current = false
    }
  }
  const known = new Set(groups.flatMap((group) => group[3]))
  const extra = availableScopes.filter((scope) => !known.has(scope))
  const sections = extra.length ? [...groups, ['Other permissions', 'Additional workspace permissions', KeyRound, extra]] : groups
  return <dialog ref={dialog} className={'ak-drawer' + (closing ? ' is-closing' : '')} aria-labelledby="ak-drawer-heading"
    onCancel={(event) => { event.preventDefault(); close() }}
    onKeyDown={(event) => { if (event.key === 'Escape') { event.preventDefault(); close() } }}
    onClick={(event) => { if (event.target === event.currentTarget) close() }}
    onAnimationEnd={(event) => {
      if (closing && event.animationName === 'ak-slide-out' && event.target === event.currentTarget) {
        event.currentTarget.close()
        onClose()
      }
    }}>
    <form className="ak-drawer-form" onSubmit={submit}>
      <header className="ak-drawer-header">
        <div><h2 id="ak-drawer-heading">{details ? 'API Key Details' : key ? 'Edit API Key' : 'Create API Key'}</h2>
          <p>{details ? key.name : key ? 'Update this application’s access.' : 'Generate an API key with specific permissions.'}</p></div>
        <button type="button" className="button button-ghost ak-icon-button" aria-label="Close drawer" disabled={busy} onClick={() => close()} autoFocus={details}><Icon name="close" size={19} /></button>
      </header>
      <div className="ak-drawer-body">
        {error && <div className="alert alert-error" role="alert">{error}</div>}
        {details ? <dl className="ak-details">
          <dt>Key reference</dt><dd>{key.key_prefix || '—'}…</dd><dt>Status</dt><dd>{keyState(key)}</dd>
          <dt>Last used</dt><dd>{date(key.last_used_at, true)}</dd><dt>Expires on</dt><dd>{date(key.expires_at, true)}</dd>
          <dt>Permissions</dt><dd>{selected.length ? selected.map((scope) => labels[scope] || scope).join(', ') : 'None'}</dd>
        </dl> : <>
          <label className="field"><span className="field-label">Application name <span aria-hidden="true">*</span></span>
            <input className="input" autoFocus required maxLength={100} value={name} disabled={busy} onChange={(event) => setName(event.target.value)} /></label>
          <label className="field"><span className="field-label">Expiration date <span className="muted">(optional)</span></span>
            <input className="input" type="datetime-local" value={expires} disabled={busy} onChange={(event) => setExpires(event.target.value)} /></label>
          <fieldset className="ak-permissions" disabled={busy}>
            <legend>API Permissions</legend>
            <div className="ak-permission-summary"><span>{selected.length} selected</span><label><ScopeCheckbox scopes={availableScopes} selected={selected} toggle={toggle} label="Select all permissions" /> Select all</label></div>
            {sections.map(([title, description, Symbol, scopes]) => {
              const visible = scopes.filter((scope) => availableScopes.includes(scope))
              return visible.length > 0 && <fieldset className="ak-permission-group" aria-label={title} key={title}>
                <Symbol size={20} aria-hidden="true" />
                <div><strong>{title}</strong><p>{description}</p>
                  {visible.map((scope) => <label key={scope}><input type="checkbox" checked={selected.includes(scope)}
                    onChange={(event) => toggle([scope], event.target.checked)} />{labels[scope] || scope}</label>)}</div>
                <ScopeCheckbox scopes={visible} selected={selected} toggle={toggle} label={'Select all ' + title + ' permissions'} />
              </fieldset>
            })}
          </fieldset>
        </>}
      </div>
      <footer className="ak-drawer-footer">
        <button type="button" className="button button-secondary" disabled={busy} onClick={() => close()}>{details ? 'Close' : 'Cancel'}</button>
        {!details && <button type="submit" className="button button-primary" disabled={busy || !name.trim() || closing}><KeyRound size={16} /> {busy ? 'Saving…' : key ? 'Save changes' : 'Generate API Key'}</button>}
      </footer>
    </form>
  </dialog>
}

export default function ApplicationKeys({ keys, availableScopes, token, loading, busy, error, onCreate, onRevoke, onUpdate, onDismissToken, onRetry, toast, labels, keyState }) {
  const [query, setQuery] = useState('')
  const [status, setStatus] = useState('')
  const [scope, setScope] = useState('')
  const [page, setPage] = useState(1)
  const [editor, setEditor] = useState(null)
  const [confirmation, setConfirmation] = useState(null)
  const [popup, setPopup] = useState(null)
  const [drawerError, setDrawerError] = useState(false)
  const opener = useRef(null)
  const popover = useRef(null)
  const secretInput = useRef(null)
  const counts = useMemo(() => {
    const totals = { total: keys.length, active: 0, disabled: 0, expired: 0, revoked: 0 }
    keys.forEach((key) => totals[keyState(key).toLowerCase()]++)
    return totals
  }, [keys, keyState])
  const filtered = useMemo(() => keys.filter((key) =>
    key.name.toLowerCase().includes(query.trim().toLowerCase()) && (!status || keyState(key) === status)
    && (!scope || key.scopes?.includes(scope))), [keys, keyState, query, status, scope])
  const pages = Math.max(1, Math.ceil(filtered.length / perPage))
  const currentPage = Math.min(page, pages)
  const start = (currentPage - 1) * perPage
  const rows = filtered.slice(start, start + perPage)
  const filter = (setter) => (event) => { setter(event.target.value); setPage(1) }
  const openEditor = (value, trigger) => { opener.current = trigger; setDrawerError(false); setEditor(value) }
  const closeEditor = () => {
    setEditor(null)
    if (token) secretInput.current?.focus()
    else if (opener.current?.isConnected) opener.current.focus()
  }
  const showPopup = (event, key, type) => {
    const trigger = event.currentTarget
    if (popup?.trigger === trigger && popover.current?.matches(':popover-open')) { popover.current.hidePopover(); return }
    const rect = trigger.getBoundingClientRect()
    setPopup({ key, type, trigger, left: Math.max(8, Math.min(rect.right - 220, window.innerWidth - 228)), top: rect.bottom + 5, above: window.innerHeight - rect.bottom < 240, upper: rect.top - 5 })
    popover.current.showPopover()
  }
  const act = (action) => {
    const { key, trigger } = popup
    popover.current.hidePopover()
    if (action === 'details' || action === 'edit') openEditor({ key, details: action === 'details' }, trigger)
    else if (action === 'enable') void onUpdate(key, { is_active: true })
    else setConfirmation({ key, action })
  }
  useEffect(() => {
    if (!popup) return
    const close = () => { if (popover.current?.matches(':popover-open')) popover.current.hidePopover() }
    window.addEventListener('resize', close)
    document.addEventListener('scroll', close, true)
    return () => { window.removeEventListener('resize', close); document.removeEventListener('scroll', close, true) }
  }, [popup])
  const changePage = (next) => setPage(Math.max(1, Math.min(pages, next)))
  return <div className="ak-dashboard">
    {error && !editor && <div className="alert alert-error" role="alert">{error} <button type="button" className="button button-sm button-secondary" onClick={onRetry}>Refresh keys</button></div>}
    {token && <div className="api-config-card api-token-card">
      <h3>New API key</h3><p>Copy this key now. It will only be shown once.</p>
      <input ref={secretInput} aria-label="New API key" className="input" readOnly value={token} onFocus={(event) => event.target.select()} />
      <div className="settings-actions api-row-actions"><CopyButton value={token} label="Key" toast={toast} />
        <button type="button" className="button button-sm button-ghost" onClick={onDismissToken}>Done</button></div>
    </div>}
    <dl className="ak-stats" aria-busy={loading}>{cards.map(([label, Symbol, id]) => <div className={'ak-stat ak-' + id} key={id}>
      <Symbol size={25} aria-hidden="true" /><div><dd>{loading ? <span className="ak-skeleton" /> : counts[id]}</dd><dt>{label}</dt></div>
    </div>)}</dl>
    <section className="ak-table-card" aria-labelledby="ak-table-heading">
      <header><div><h3 id="ak-table-heading">Application Keys</h3><p>Manage API access for your applications.</p></div>
        <button type="button" className="button button-primary" disabled={loading || busy || Boolean(token)} onClick={(event) => openEditor({}, event.currentTarget)}><Icon name="plus" size={17} /> Create API Key</button></header>
      <div className="ak-filters">
        <label className="ak-search"><Icon name="search" size={16} /><input type="search" className="input" aria-label="Search by application name" placeholder="Search by application name…" value={query} onChange={filter(setQuery)} /></label>
        <select className="select" aria-label="Filter by status" value={status} onChange={filter(setStatus)}><option value="">All statuses</option>{cards.slice(1).map(([label]) => <option key={label}>{label}</option>)}</select>
        <select className="select" aria-label="Filter by permission" value={scope} onChange={filter(setScope)}><option value="">All permissions</option>{availableScopes.map((scope) => <option key={scope} value={scope}>{labels[scope] || scope}</option>)}</select>
      </div>
      <div className="ak-table-scroll" aria-busy={loading}>
        <table className="ak-table">
          <thead><tr>{['Application', 'Permissions', 'Last used', 'Expires on', 'Status', 'Actions'].map((label) => <th scope="col" key={label}>{label}</th>)}</tr></thead>
          <tbody>{!loading && rows.map((key) => {
            const state = keyState(key)
            return <tr key={key.id}>
              <td data-label="Application"><div className="ak-application"><span><Code2 size={19} /></span><div><strong>{key.name}</strong>{key.key_prefix && <code>{key.key_prefix}…</code>}</div></div></td>
              <td data-label="Permissions"><button type="button" className="ak-scope-badge" popoverTarget="ak-row-popover" onClick={(event) => { event.preventDefault(); showPopup(event, key, 'permissions') }}>{key.scopes?.length ?? 0} permissions</button></td>
              <td data-label="Last used">{date(key.last_used_at, true)}</td><td data-label="Expires on">{date(key.expires_at)}</td>
              <td data-label="Status"><span className={'ak-status ak-' + state.toLowerCase()}>{state}</span></td>
              <td data-label="Actions"><button type="button" className="button button-secondary ak-icon-button" aria-label={'Actions for ' + key.name} popoverTarget="ak-row-popover" disabled={busy} onClick={(event) => { event.preventDefault(); showPopup(event, key, 'actions') }}><Icon name="more" size={16} /></button></td>
            </tr>
          })}</tbody>
        </table>
        {loading && <div className="ak-table-loading" role="status" aria-label="Loading API keys">{[1, 2, 3].map((id) => <span key={id} className="ak-skeleton" />)}</div>}
        {!loading && !rows.length && <p className="ak-empty">{error && !keys.length ? 'API keys could not be loaded.' : keys.length ? 'No API keys match these filters.' : 'No API keys yet.'}</p>}
      </div>
      <footer><span>{filtered.length ? 'Showing ' + (start + 1) + '–' + (start + rows.length) + ' of ' + filtered.length + ' keys' : '0 keys'}</span>
        <nav aria-label="API key pages">
          <button type="button" className="button button-secondary ak-icon-button" aria-label="Previous page" disabled={currentPage === 1} onClick={() => changePage(currentPage - 1)}>‹</button>
          {Array.from({ length: Math.min(pages, 3) }, (_, index) => Math.max(1, Math.min(currentPage - 1, pages - 2)) + index).map((number) =>
            <button type="button" className={'button ak-icon-button ' + (currentPage === number ? 'button-primary' : 'button-secondary')} key={number}
              aria-current={currentPage === number ? 'page' : undefined} onClick={() => changePage(number)}>{number}</button>)}
          <button type="button" className="button button-secondary ak-icon-button" aria-label="Next page" disabled={currentPage === pages} onClick={() => changePage(currentPage + 1)}>›</button>
        </nav></footer>
    </section>
    <div className="ak-popover" id="ak-row-popover" popover="auto" ref={popover}
      style={popup ? { left: popup.left, top: popup.above ? popup.upper : popup.top, transform: popup.above ? 'translateY(-100%)' : undefined } : undefined}>
      {popup?.type === 'permissions' && <><strong>Assigned permissions</strong>
        {popup.key.scopes?.length ? <ul>{popup.key.scopes.map((scope) => <li key={scope}>{labels[scope] || scope}</li>)}</ul> : <p>No permissions assigned.</p>}</>}
      {popup?.type === 'actions' && <>
        <button type="button" autoFocus onClick={() => act('details')}><Icon name="info" size={15} /> View Details</button>
        {!popup.key.revoked_at && <>
          <button type="button" onClick={() => act('edit')}><Icon name="edit" size={15} /> Edit Permissions</button>
          <button type="button" onClick={() => act(popup.key.is_active === false ? 'enable' : 'disable')}><Icon name="shield" size={15} />{popup.key.is_active === false ? 'Enable Key' : 'Disable Key'}</button>
          <button type="button" className="ak-danger" onClick={() => act('revoke')}><Icon name="trash" size={15} /> Revoke Key</button>
        </>}
      </>}
    </div>
    {editor && <KeyDrawer editor={editor} availableScopes={availableScopes} labels={labels} busy={busy} keyState={keyState}
      error={drawerError ? error : ''} onClose={closeEditor}
      onSave={async (key, payload) => { setDrawerError(true); const saved = await (key ? onUpdate(key, payload) : onCreate(payload)); if (saved && !key) { setQuery(''); setStatus(''); setScope(''); setPage(1) } return saved }} />}
    <ConfirmDialog open={Boolean(confirmation)} busy={busy} title={confirmation?.action === 'revoke' ? 'Revoke API key?' : 'Disable API key?'}
      message={confirmation?.action === 'revoke' ? 'This permanently revokes access for ' + confirmation.key.name + '.' : confirmation?.key.name + ' will lose access until enabled again.'}
      confirmLabel={confirmation?.action === 'revoke' ? 'Revoke key' : 'Disable key'}
      onCancel={() => setConfirmation(null)} onConfirm={async () => {
        const { key, action } = confirmation
        await (action === 'revoke' ? onRevoke(key) : onUpdate(key, { is_active: false }))
        setConfirmation(null)
      }} />
  </div>
}
