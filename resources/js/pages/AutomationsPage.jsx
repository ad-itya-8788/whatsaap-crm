import { useCallback, useEffect, useState } from 'react'
import { Link } from '@inertiajs/react'
import { Activity, Bot, ChevronLeft, ChevronRight, Clock, GitBranch, List, Plus, RefreshCw } from 'lucide-react'
import api from '../api/client.js'
import FlowBuilder from '../components/automation/FlowBuilder.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { subscribeToMessageQueue } from '../lib/realtime.js'
import { usePoll } from '../lib/usePoll.js'
import '../styles/automations.css'

const sections = [['overview', 'Overview', Activity], ['flows', 'Chatbot Flows', GitBranch], ['sessions', 'Active Sessions', Clock], ['logs', 'Execution Logs', List]]
const statistics = {
  flows: 'Chatbot flows', active_flows: 'Active flows', inactive_flows: 'Inactive flows', active_sessions: 'Active sessions',
  completed_sessions: 'Completed sessions', sent: 'Automated messages submitted', failures: 'Failed executions', handovers: 'Human handovers',
}
const perms = ['create', 'edit', 'delete', 'publish', 'activate', 'sessions', 'logs', 'manage']
const refresh = () => window.dispatchEvent(new Event('crm:automations'))
const label = value => value ? String(value).replaceAll('_', ' ') : '—'
const time = value => value ? new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z').toLocaleString() : '—'
const button = 'button button-secondary'
const message = error => Object.values(error.response?.data?.errors ?? {}).flat().join(' ') || error.response?.data?.message || 'The request could not be completed.'

function Status({ value }) {
  return <span className={'automation-status is-' + value}>{label(value)}</span>
}

function ManualStart({ flow, close, done }) {
  const [search, setSearch] = useState('')
  const [items, setItems] = useState([])
  const [conversation, setConversation] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    const controller = new AbortController()
    const timer = window.setTimeout(async () => {
      try {
        const { data } = await api.get('/api/app/automations/conversations', { params: { q: search }, signal: controller.signal, cache: false })
        setItems(data)
      } catch (failure) { if (!controller.signal.aborted) setError(message(failure)) }
    }, 300)
    return () => { window.clearTimeout(timer); controller.abort() }
  }, [search])
  return <div className="modal-backdrop" onClick={close}>
    <form className="confirm-dialog automation-start" role="dialog" aria-modal="true" aria-label="Start automation" onClick={event => event.stopPropagation()}
      onKeyDown={event => { if (event.key === 'Escape' && !busy) close() }} onSubmit={async event => {
        event.preventDefault()
        if (!conversation) return
        setBusy(true)
        setError('')
        try {
          await api.post('/api/app/automations/flows/' + flow.id + '/start', { conversation_id: Number(conversation) })
          done()
        } catch (failure) { setError(message(failure)) } finally { setBusy(false) }
      }}>
      <h2>Start {flow.name}</h2>
      <label>Find conversation<input className="input" type="search" value={search} autoFocus maxLength={100} disabled={busy}
        onChange={event => { setSearch(event.target.value); setConversation('') }} /></label>
      <label>Conversation<select className="input" value={conversation} onChange={event => setConversation(event.target.value)} required disabled={busy}>
        <option value="">Select a conversation</option>
        {items.map(item => <option key={item.id} value={item.id}>{item.name || 'Contact'} · {item.phone}</option>)}
      </select></label>
      {error && <p className="alert alert-error" role="alert">{error}</p>}
      <div className="automation-actions"><button className={button} onClick={close} type="button" disabled={busy}>Cancel</button>
        <button className="button button-primary" type="submit" disabled={busy || !conversation}>Start flow</button></div>
    </form>
  </div>
}

export default function AutomationsPage({ admin = false }) {
  const { user } = useAuth()
  const permissions = Object.fromEntries(perms.map(action => [action, !admin && hasPermission(user, 'automations', action)]))
  const tabs = sections.filter(([key]) => !['logs', 'sessions'].includes(key) || admin || permissions[key])
  const [section, setSection] = useState('overview')
  const [organization, setOrganization] = useState('')
  const [page, setPage] = useState(1)
  const [session, setSession] = useState(null)
  const [sessionStatus, setSessionStatus] = useState('open')
  const [data, setData] = useState(null)
  const [flow, setFlow] = useState(null)
  const [options, setOptions] = useState({})
  const [pending, setPending] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [name, setName] = useState('')
  const [confirmation, setConfirmation] = useState(null)
  const [manual, setManual] = useState(null)
  const [notice, setNotice] = useState('')
  const editing = Boolean(flow)

  const endpoint = admin ? '/super-admin/automations/data' : '/api/app/automations'
  const channel = admin ? 'platform-automations' : user?.account_owner_id ? 'automations.' + user.account_owner_id : null
  const load = useCallback(async signal => {
    try {
      const response = await api.get(endpoint, { params: { section, organization, page, session, session_status: section === 'sessions' ? sessionStatus : '' }, signal, cache: false })
      if (!signal?.aborted) { setData(response.data); setError('') }
    } catch (failure) {
      if (!signal?.aborted) setError(message(failure))
    } finally { if (!signal?.aborted) setLoading(false) }
  }, [endpoint, section, organization, page, session, sessionStatus])
  usePoll(load, 25000, { enabled: !editing, event: 'crm:automations' })

  useEffect(() => {
    if (!channel || editing) return
    let timer
    const stop = subscribeToMessageQueue(channel, () => {
      if (timer) return
      timer = window.setTimeout(() => { timer = null; refresh() }, 2000)
    }, '.automation.changed')
    return () => { window.clearTimeout(timer); stop() }
  }, [channel, editing])

  async function openFlow(id) {
    setPending(true)
    setError('')
    try {
      const [selected, choices] = await Promise.all([
        api.get(endpoint + '/flows/' + id, { cache: false }), api.get(endpoint + '/options'),
      ])
      setOptions(choices.data)
      setFlow(selected.data)
    } catch (failure) { setError(message(failure)) } finally { setPending(false) }
  }

  async function create(event) {
    event.preventDefault()
    await change(async () => {
      const result = await api.post(endpoint + '/flows', { name })
      setName('')
      await openFlow(result.data.id)
    })
  }

  async function change(operation, outcome) {
    setPending(true)
    setError('')
    try {
      await operation()
      if (outcome) setNotice(outcome)
      setConfirmation(null)
      refresh()
    } catch (failure) { setError(message(failure)); setConfirmation(null) } finally { setPending(false) }
  }

  function navigate(key, sessionId = null) {
    setLoading(true)
    setSection(key)
    setPage(1)
    setSession(sessionId)
    setError('')
    setNotice('')
    if (key === section && page === 1 && session === sessionId) refresh()
  }

  if (flow && !admin) return <div className="automation-screen">
    <FlowBuilder key={flow.id} flow={flow} options={options} permissions={permissions} onClose={() => { setFlow(null); refresh() }} onChanged={refresh} />
  </div>

  const organizations = Object.fromEntries((data?.organizations ?? []).map(item => [item.owner_user_id, item.name]))
  const rows = loading ? [] : data?.page?.data ?? []
  const columns = {
    flows: ['Flow', 'Status', 'WhatsApp account', 'Priority', 'Updated', ...(admin ? [] : ['Actions'])],
    sessions: ['Flow', 'Conversation', 'WhatsApp account', 'Status', 'Last execution', 'Actions'],
    logs: ['Flow', 'Session', 'Node', 'Event', 'Message status', 'Error', 'Time'],
  }
  const title = sections.find(([key]) => key === section)?.[1]
  return <section className="automation-screen">
    <header className="automation-page-header">
      <h1><Bot size={24} /> Automations</h1>
      {admin && <label>Organization <select className="input" value={organization} onChange={event => { setOrganization(event.target.value); setPage(1); setSession(null); setLoading(true) }}>
        <option value="">All organizations</option>
        {data?.organizations?.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
      </select></label>}
      <button type="button" className={button} onClick={refresh}><RefreshCw size={15} /> Refresh</button>
    </header>
    <nav className="automation-tabs" aria-label="Automation sections">{tabs.map(([key, name, Icon]) =>
      <button type="button" key={key} aria-current={section === key ? 'page' : undefined} onClick={() => navigate(key)}>
        <Icon size={16} /> {name}
      </button>)}</nav>
    {error && <p className="alert alert-error" role="alert">{error}</p>}
    {notice && <p className="automation-notice" role="status">{notice}</p>}
    {section === 'overview' && <section className="automation-stats" aria-busy={loading}>
      {Object.entries(statistics).map(([key, name]) => <div className="automation-card" key={key}>
        <Activity size={17} /><span>{name}</span><strong>{data?.counts ? Number(data.counts[key]).toLocaleString() : <span className="automation-skeleton" />}</strong>
      </div>)}
    </section>}
    {section !== 'overview' && <section className="automation-card automation-registry">
      <header><h2>{session ? 'Session #' + session + ' execution history' : title}</h2>
        {session && <button type="button" className={button} onClick={() => navigate('logs')}>All execution logs</button>}
        {section === 'sessions' && <label>Session status <select className="input" value={sessionStatus}
          onChange={event => { setSessionStatus(event.target.value); setPage(1); setLoading(true) }}>
          <option value="open">Open and held sessions</option><option value="">All sessions</option>
          {['active', 'waiting', 'sending', 'delayed', 'handover', 'completed', 'terminated', 'failed', 'expired'].map(status =>
            <option value={status} key={status}>{label(status)}</option>)}
        </select></label>}
        {section === 'flows' && permissions.create && <form className="automation-actions" onSubmit={create}>
          <input type="text" aria-label="New flow name" placeholder="Flow name" className="input" value={name} maxLength={120}
            onChange={event => setName(event.target.value)} required disabled={pending} />
          <button type="submit" className="button button-primary" disabled={pending || !name.trim()}><Plus size={15} /> Create flow</button>
        </form>}
      </header>
      <div className="automation-table-wrap" aria-busy={loading}>
        <table><thead><tr>{columns[section]?.map(column => <th key={column}>{column}</th>)}</tr></thead>
          <tbody>
            {loading && Array.from({ length: 4 }, (_, index) => <tr key={index}><td colSpan={columns[section].length}><span className="automation-skeleton" /></td></tr>)}
            {!loading && !rows.length && <tr><td colSpan={columns[section].length} className="automation-empty">
              {section === 'flows' ? 'No chatbot flows yet.' : section === 'sessions' ? 'No automation sessions match this view.' : 'No execution events match this view.'}
            </td></tr>}
            {rows.map(row => <tr key={row.id}>
              {section === 'flows' && <>
                <td><strong>{row.name}</strong>{admin && <small>{organizations[row.owner_id]}</small>}</td>
                <td><Status value={row.active ? 'active' : row.published_version_id ? 'inactive' : 'draft'} /></td>
                <td>{row.phone_number_id || 'Any'}</td><td>{row.priority}</td><td>{time(row.updated_at)}</td>
                {!admin && <td><div className="automation-row-actions">
                  <button type="button" className={button} disabled={pending} onClick={() => openFlow(row.id)}>{permissions.edit ? 'Open builder' : 'View'}</button>
                  {permissions.create && <button type="button" className={button} disabled={pending}
                    onClick={() => change(() => api.post(endpoint + '/flows/' + row.id + '/duplicate'), 'Draft duplicated.')}>Duplicate</button>}
                  {permissions.manage && row.active && <button type="button" className={button} disabled={pending} onClick={() => setManual(row)}>Start</button>}
                  {permissions.delete && !row.active && <button className={button} onClick={() => setConfirmation({
                    title: 'Delete ' + row.name + '?', text: 'Execution history stays available.',
                    execute: () => api.delete(endpoint + '/flows/' + row.id), done: 'Flow archived.',
                  })} disabled={pending}>Delete</button>}
                </div></td>}
              </>}
              {section === 'sessions' && <>
                <td><strong>{row.flow}</strong><small>Version {row.version}{admin && ' · ' + (organizations[row.owner_id] ?? '')}</small></td>
                <td>{admin ? '#' + row.conversation_id : <Link href={'/inbox?c=' + row.conversation_id}>#{row.conversation_id}</Link>}</td>
                <td>{row.phone_number_id}</td><td><Status value={row.status} /></td><td>{time(row.updated_at)}</td>
                <td><div className="automation-row-actions">
                  {(admin || permissions.logs) && <button className={button} onClick={() => navigate('logs', row.id)}>History</button>}
                  {permissions.manage && row.status === 'handover' && row.node && <button className={button}
                    onClick={() => change(() => api.post(endpoint + '/sessions/' + row.id, { action: 'resume' }), 'Session resumed.')} disabled={pending}>Resume</button>}
                  {permissions.manage && Number(row.slot) === 1 && <button className={button} disabled={pending} onClick={() => setConfirmation({
                    title: 'Terminate session?', text: 'Pending bot responses will be cancelled.',
                    execute: () => api.post(endpoint + '/sessions/' + row.id, { action: 'terminate' }), done: 'Session terminated.',
                  })}>Terminate</button>}
                </div></td>
              </>}
              {section === 'logs' && <>
                <td>{row.flow || '—'}{admin && <small>{organizations[row.owner_id]} {row.phone_number_id && '· ' + row.phone_number_id}</small>}</td>
                <td>{row.session_id ? '#' + row.session_id : '—'}</td><td>{row.node || '—'}</td><td><Status value={row.event} /></td>
                <td>{label(row.message_status)}</td><td>{label(row.reason)}{row.error_code && ' (' + row.error_code + ')'}</td><td>{time(row.created_at)}</td>
              </>}
            </tr>)}
          </tbody>
        </table>
      </div>
      {!loading && data?.page && <footer className="automation-pagination page-controls">
        <button className={button} type="button" disabled={page <= 1} onClick={() => { setLoading(true); setPage(current => current - 1) }}><ChevronLeft size={15} /> Previous</button>
        <span>Page {page}</span>
        <button className={button} type="button" disabled={!data.page.next_page_url} onClick={() => { setLoading(true); setPage(current => current + 1) }}>Next <ChevronRight size={15} /></button>
      </footer>}
    </section>}
    {confirmation && <ConfirmDialog open title={confirmation.title} message={confirmation.text} busy={pending}
      confirmLabel="Confirm" onConfirm={() => change(confirmation.execute, confirmation.done)} onCancel={() => !pending && setConfirmation(null)} />}
    {manual && <ManualStart flow={manual} close={() => setManual(null)} done={() => { setManual(null); navigate(permissions.sessions ? 'sessions' : 'flows'); setNotice('Session started.') }} />}
  </section>
}

