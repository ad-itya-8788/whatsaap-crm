import { useCallback, useEffect, useRef, useState } from 'react'
import { Play, RotateCcw, Send, X } from 'lucide-react'
import api from '../../api/client.js'
import { usePoll } from '../../lib/usePoll.js'
import { subscribeToMessageQueue } from '../../lib/realtime.js'
import { nodeTypes } from './WorkflowCanvas.jsx'

const describe = value => String(value ?? '').replaceAll('_', ' ')
const format = value => value ? new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z').toLocaleString() : '—'
const failureMessage = error => Object.values(error.response?.data?.errors ?? {}).flat().join(' ') || error.response?.data?.message || 'The request failed.'

export function Simulation({ graph, close, renderTrace }) {
  const [sample, setSample] = useState({ name: '', phone: '' })
  const [incoming, setIncoming] = useState('')
  const [reply, setReply] = useState('')
  const [replies, setReplies] = useState([])
  const [result, setResult] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const chat = useRef(null)

  useEffect(() => { if (chat.current) chat.current.scrollTop = chat.current.scrollHeight }, [result])

  async function run(start, nextReplies) {
    const previous = start === incoming ? result?.steps ?? [] : []
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/api/app/automations/test', { graph, ...sample, incoming: start, replies: nextReplies })
      setIncoming(start)
      setReplies(nextReplies)
      setResult(data)
      setReply('')
      renderTrace(data.steps, previous)
    } catch (problem) {
      renderTrace([])
      setError(failureMessage(problem))
    } finally { setBusy(false) }
  }

  function send(event) {
    event.preventDefault()
    if (!reply.trim() || busy) return
    if (result?.waiting?.type === 'text') run(incoming, [...replies, reply])
    else run(reply, [])
  }

  return <aside className="workflow-simulator" aria-label="Workflow simulator">
    <header><strong>WhatsApp simulator</strong><button type="button" className="workflow-icon" onClick={close} aria-label="Close simulator"><X size={17} /></button></header>
    <details className="workflow-sample"><summary>Sample contact</summary><div>
      <label>Name<input className="input" value={sample.name} maxLength={255} onChange={event => setSample({ ...sample, name: event.target.value })} /></label>
      <label>Phone<input className="input" value={sample.phone} maxLength={30} onChange={event => setSample({ ...sample, phone: event.target.value })} /></label>
    </div></details>
    <div className="workflow-phone workflow-transcript" ref={chat} aria-live="polite">
      {!result && <p className="workflow-simulation-note">Send a test message. The simulator uses sample data and sends nothing to WhatsApp.</p>}
      {incoming && <div className="workflow-bubble is-reply">{incoming}</div>}
      {result?.matched === false && <p className="workflow-simulation-note">This message did not match the trigger.</p>}
      {result?.steps?.map(step => <div key={step.node} className="workflow-conversation-step">
        {step.text && <div className="workflow-bubble">{step.text}</div>}
        {step.type === 'delay' && <p className="workflow-simulation-note"><ClockText seconds={step.seconds} /></p>}
        {step.type === 'handover' && <p className="workflow-simulation-note">Handed over to an agent</p>}
        {step.status === 'waiting' && step.options?.map(option => <button key={option.key} type="button" className="workflow-bubble-option" disabled={busy}
          onClick={() => run(incoming, [...replies, option.key])}>{option.title}{option.description && <small>{option.description}</small>}</button>)}
        {step.reply && <div className="workflow-bubble is-reply">{step.reply}</div>}
      </div>)}
    </div>
    {(error || result?.error) && <p className="alert alert-error" role="alert">{error || describe(result.error)}</p>}
    <form className="workflow-chat-entry" onSubmit={send}>
      <input className="input" aria-label="Test message" placeholder={result?.waiting?.type === 'text' ? 'Enter your reply' : 'Type an incoming message'}
        value={reply} onChange={event => setReply(event.target.value)} disabled={result?.waiting?.type === 'choice'} maxLength={result?.waiting?.type === 'text' ? 1024 : 4096} />
      <button className="workflow-icon" aria-label="Send test message" disabled={busy || !reply.trim()}><Send size={16} /></button>
      <button type="button" className="workflow-icon" aria-label="Reset simulation" disabled={busy} onClick={() => {
        setResult(null); setIncoming(''); setReplies([]); setReply(''); setError(''); renderTrace([])
      }}><RotateCcw size={16} /></button>
    </form>
    {result && <details className="workflow-sample"><summary>Simulator results · {Number(result.duration_ms).toFixed(1)} ms</summary>
      <pre>{JSON.stringify(result.variables, null, 2)}</pre></details>}
  </aside>
}

function ClockText({ seconds }) {
  return <>Delay node configured for {seconds} seconds. The simulator advances without waiting.</>
}

export function traceExecution(detail) {
  if (!detail) return null
  const states = {}
  const graph = detail.graph
  const executed = []
  const branches = new Map()
  let current = null
  for (const event of detail.events) {
    if (!event.node) continue
    if (event.event === 'branch' && event.reason?.startsWith('branch:')) {
      branches.set(event.node, event.reason.slice(7))
      states[event.node] = 'completed'
    }
    if (['node', 'queued', 'sent', 'waiting', 'delayed', 'handover', 'failed', 'completed'].includes(event.event)) {
      const state = { node: 'completed', queued: 'active', sent: 'completed' }[event.event] ?? event.event
      states[event.node] = state
      if (current !== event.node) executed.push(event.node)
      current = event.node
    }
  }
  if (detail.current_node && ['waiting', 'handover', 'failed'].includes(detail.status)) states[detail.current_node] = detail.status
  if (detail.status === 'delayed') {
    const delaying = detail.events.findLast(event => event.event === 'delayed')?.node
    if (delaying) states[delaying] = 'delayed'
  }
  const visitedEdges = {}
  const graphNodes = new Map(graph.nodes.map(node => [node.id, node]))
  for (let index = 1; index < executed.length; index++) {
    const source = executed[index - 1]
    const target = executed[index]
    const candidates = Object.entries(graphNodes.get(source)?.edges ?? {}).filter(([, next]) => next === target)
    const port = branches.get(source) ?? (candidates.length === 1 ? candidates[0][0] : null)
    if (port && graphNodes.get(source)?.edges?.[port] === target) visitedEdges[source + ':' + port] = target
  }
  const last = executed.at(-1)
  const previous = executed.at(-2)
  let edge = null
  if (['active', 'sending'].includes(detail.status)) {
    if (detail.current_node) states[detail.current_node] = 'active'
    if (detail.current_node === last && previous) {
      edge = Object.keys(visitedEdges).find(id => id.startsWith(previous + ':') && visitedEdges[id] === last) ?? null
    }
  }
  return { states, visitedEdges, activeEdge: edge, activeTarget: edge ? last : null }
}

export function ExecutionHistory({ flow, owner, inspect, detail }) {
  const [page, setPage] = useState(1)
  const [runs, setRuns] = useState(null)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState(null)
  const inspectRef = useRef(inspect)
  inspectRef.current = inspect
  const base = '/api/app/automations/flows/' + flow.id + '/executions'
  const load = useCallback(async signal => {
    try {
      const [list, execution] = await Promise.all([
        api.get(base, { params: { page }, signal, cache: false }),
        selected ? api.get(base + '/' + selected, { signal, cache: false }) : null,
      ])
      if (!signal?.aborted) {
        setRuns(list.data)
        setError('')
        inspectRef.current(execution?.data ?? null)
      }
    } catch (failure) { if (!signal?.aborted) setError(failureMessage(failure)) }
  }, [base, page, selected])
  usePoll(load, 15000, { event: 'crm:workflow-executions' })
  useEffect(() => {
    if (!owner) return
    let timer
    const stop = subscribeToMessageQueue('automations.' + owner, () => {
      if (timer) return
      timer = window.setTimeout(() => {
        timer = null
        window.dispatchEvent(new Event('crm:workflow-executions'))
      }, 400)
    }, '.automation.changed')
    return () => { stop(); window.clearTimeout(timer) }
  }, [owner])

  return <section className="workflow-executions automation-card">
    <header><h2>Executions</h2>{selected && <button type="button" className="button button-secondary" onClick={() => { setSelected(null); inspect(null) }}>Close execution</button>}</header>
    {error && <p className="alert alert-error" role="alert">{error}</p>}
    {!runs && !error && <p className="automation-skeleton" aria-label="Loading executions" />}
    {runs && !runs.data.length && <p>No executions for this flow.</p>}
    {!!runs?.data?.length && <div className="automation-table-wrap"><table><thead><tr><th>Execution</th><th>Customer</th><th>Version</th><th>Trigger</th><th>Current node</th><th>Status</th><th>Started</th><th>Completed</th><th>Duration</th><th>Error</th></tr></thead>
      <tbody>{runs.data.map(run => <tr key={run.id}><td><button type="button" className="button button-secondary" aria-pressed={selected === run.id}
        onClick={() => { setSelected(run.id); if (selected === run.id) window.dispatchEvent(new Event('crm:workflow-executions')) }}>#{run.id}</button></td>
        <td>{run.customer || '—'}<small>{run.phone}</small></td><td>{run.version}</td><td>{describe(run.trigger)}</td><td>{run.node_name || nodeTypes[run.node_type] || '?'}</td><td>{describe(run.status)}</td>
        <td>{format(run.created_at)}</td><td>{format(run.completed_at)}</td><td>{(run.duration_ms / 1000).toFixed(1)} s</td><td>{run.error_reason ? describe(run.error_reason) : '?'}</td></tr>)}</tbody></table></div>}
    {runs && (page > 1 || runs.next_page_url) && <footer className="automation-pagination page-controls">
      <button type="button" className="button button-secondary" disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</button>
      <span aria-live="polite">Page {page}</span>
      <button type="button" className="button button-secondary" disabled={!runs.next_page_url} onClick={() => setPage(page + 1)}>Next</button>
    </footer>}
    {detail && <p className="workflow-run-info">Execution #{detail.id} · {describe(detail.status)} · {(detail.duration_ms / 1000).toFixed(1)} s
      {detail.current_node && ' · ' + (detail.graph.nodes.find(node => node.id === detail.current_node)?.name || nodeTypes[detail.graph.nodes.find(node => node.id === detail.current_node)?.type] || '')}
      {detail.completed_at && ' · Finished ' + format(detail.completed_at)}</p>}
  </section>
}

export function WorkflowConsole({ steps, detail }) {
  const events = detail?.events ?? []
  return <details className="workflow-console" open={Boolean(steps.length || detail)}>
    <summary>Execution console{steps.length ? ' · ' + steps.length + ' simulated steps' : detail ? ' · ' + events.length + ' events' : ''}</summary>
    {steps.length ? <ol>{steps.map(step => <li key={step.node}><strong>{nodeTypes[step.type]}</strong> · {describe(step.status)}
      {step.branch && step.branch !== 'next' && ' · ' + describe(step.branch)}{step.text && <p>{step.text}</p>}</li>)}</ol>
      : detail ? <><ol>{events.map(event => <li key={event.id}><strong>{describe(event.event)}</strong>
        {' · ' + (detail.graph.nodes.find(node => node.id === event.node)?.name || nodeTypes[detail.graph.nodes.find(node => node.id === event.node)?.type] || 'Session')}
        {event.reason && ' · ' + describe(event.reason)}{event.error_code && ' · WhatsApp ' + event.error_code}
        {event.message_status && ' · ' + describe(event.message_status)} <time>{format(event.created_at)}</time></li>)}</ol>
        <details><summary>Captured session variables</summary><pre>{JSON.stringify(detail.variables ?? {}, null, 2)}</pre></details></>
      : <p>Run a simulation or inspect a live execution to see its path.</p>}
  </details>
}
