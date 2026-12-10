import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import './TemplateSendDetails.css'

function useRows(endpoint, params) {
  const key = endpoint ? endpoint + '?' + new URLSearchParams(params) : ''
  const [result, setResult] = useState(null)
  useEffect(() => {
    if (!key) return
    const controller = new AbortController()
    const timer = setTimeout(async () => {
      try {
        const { data } = await api.get(key, { signal: controller.signal, cache: false })
        if (!controller.signal.aborted) setResult({ key, data })
      } catch {
        if (!controller.signal.aborted) setResult({ key, error: 'Unable to load records.' })
      }
    }, 300)
    return () => { clearTimeout(timer); controller.abort() }
  }, [key])
  return result?.key === key ? result : {}
}

function ResultPage({ result, setCursor, children }) {
  if (result.error) return <p role="alert">{result.error}</p>
  if (!result.data) return <p role="status">Loading records...</p>
  const page = result.data
  return <>
    {page.data.length ? children(page.data) : <p>No matching records.</p>}
    {(page.prev_cursor || page.next_cursor) && <div className="rp-presets">
      <button type="button" className="button button-secondary" disabled={!page.prev_cursor} onClick={() => setCursor(page.prev_cursor)}>Previous</button>
      <button type="button" className="button button-secondary" disabled={!page.next_cursor} onClick={() => setCursor(page.next_cursor)}>Next</button>
    </div>}
  </>
}

export default function TemplateSendDetails({ endpoint, range, admin = false, inboxEndpoint }) {
  const [filters, setFilters] = useState({})
  const [cursor, setCursor] = useState('')
  const [view, setView] = useState('report')
  const [thread, setThread] = useState(null)
  const [historyCursor, setHistoryCursor] = useState('')
  const activeEndpoint = view === 'report' ? endpoint : inboxEndpoint
  const params = view === 'report' ? { ...range, ...filters } : { kind: view, search: filters.search || '' }
  if (cursor) params.cursor = cursor
  const result = useRows(activeEndpoint, params)
  const history = useRows(thread && inboxEndpoint ? inboxEndpoint + '/' + thread : null, historyCursor ? { cursor: historyCursor } : {})
  const update = (name, value) => { setCursor(''); setFilters(previous => ({ ...previous, [name]: value })) }
  const open = (id) => { setHistoryCursor(''); setThread(id) }
  const viewConversation = (id) => admin
    ? <button type="button" className="button button-secondary" onClick={() => open(id)}>View conversation</button>
    : <a href={'/inbox?c=' + id}>View conversation</a>

  return <section className={`template-send-details ${admin ? 'or-panel' : 'rp-filter-card'}`}>
    {admin && <nav className="or-tabs" aria-label="Template monitoring">
      {[['report', 'Send details'], ['normal', 'Normal conversations'], ['templates', 'Template conversations']].map(([key, name]) =>
        <button key={key} type="button" aria-current={key === view ? 'page' : undefined}
          onClick={() => { setCursor(''); setThread(null); setView(key) }}>{name}</button>)}
    </nav>}
    <div className="template-send-filters">
      <input type="search" aria-label="Recipient name or phone" placeholder="Recipient name or phone" value={filters.search || ''} onChange={e => update('search', e.target.value)} />
      {view === 'report' && <>
        {[['template', 'Template name'], ['sender', 'Sending user ID'], ['enquiry_type', 'Enquiry type']].map(([key, label]) =>
          <input key={key} type={key === 'sender' ? 'number' : 'text'} min={key === 'sender' ? 1 : undefined}
            aria-label={label} placeholder={label} value={filters[key] || ''} onChange={e => update(key, e.target.value)} />)}
        {[['source', ['enquiry', 'broadcast', 'automation', 'manual', 'api', 'unknown']],
          ['status', ['queued', 'pending', 'processing', 'sent', 'delivered', 'read', 'failed', 'cancelled']]].map(([key, options]) =>
          <select key={key} aria-label={key} value={filters[key] || ''} onChange={e => update(key, e.target.value)}>
            <option value="">All {key === 'status' ? 'statuses' : 'sources'}</option>
            {options.map(value => <option key={value}>{value}</option>)}
          </select>)}
      </>}
    </div>
    {thread && <section className="or-panel">
      <h3>Conversation history</h3>
      <button type="button" className="button button-secondary" onClick={() => setThread(null)}>Close history</button>
      <ResultPage result={history} setCursor={setHistoryCursor}>{rows => <ul>
        {rows.map(row => <li key={row.id}><small>{row.created_at} · {row.sender_type} · {row.status}</small>
          <p>{row.content_text || row.template_name || row.content_type}</p>
          {Number(row.has_media) === 1 && <a href={inboxEndpoint + '/' + thread + '/media/' + row.id} target="_blank" rel="noreferrer">
            {row.filename || 'Open attachment'}
          </a>}
        </li>)}
      </ul>}</ResultPage>
    </section>}
    <ResultPage result={result} setCursor={setCursor}>{rows => <div className="template-send-table" tabIndex={0} role="region" aria-label="Recipient records">
      <table>
        <thead><tr><th>Recipient</th>{view === 'report'
          ? <><th>Template</th><th>Source and references</th><th>Sending user</th><th>Status</th><th>Time</th><th>Later customer message</th></>
          : <><th>Status</th><th>Last activity</th></>}<th>Conversation</th></tr></thead>
        <tbody>{rows.map(row => <tr key={row.id}>
          <td>{row.recipient_name || row.contact?.name || 'Unnamed contact'}<br />{row.phone || row.contact?.phone}</td>
          {view === 'report' ? <>
            <td>{row.template_name}<br />{[row.language, row.category].filter(Boolean).join(' · ')}</td>
            <td>{row.source}{row.api_key_id ? ' · API key #' + row.api_key_id : ''}{row.broadcast_id ? ' · Broadcast #' + row.broadcast_id : ''}
              {row.automation_session_id ? ' · Automation session #' + row.automation_session_id : ''}{row.enquiry_type ? ' · ' + row.enquiry_type : ''}</td>
            <td>{row.sender_name || '—'}{row.sender_id ? ' (#' + row.sender_id + ')' : ''}</td>
            <td>{row.status}{row.error_code || row.error_title || row.error_details ? <><br />{[row.error_code, row.error_title, row.error_details].filter(Boolean).join(' · ')}</> : null}</td>
            <td>{row.provider_timestamp || row.created_at}</td><td>{Number(row.later_inbound) ? 'Yes' : '—'}</td>
          </> : <><td>{row.status}</td><td>{row.last_message_at || '—'}</td></>}
          <td>{viewConversation(row.conversation_id || row.id)}</td>
        </tr>)}</tbody>
      </table>
    </div>}</ResultPage>
  </section>
}
