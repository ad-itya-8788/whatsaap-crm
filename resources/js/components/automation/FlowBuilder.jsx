import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { router } from '@inertiajs/react'
import { ReactFlowProvider, useReactFlow } from '@xyflow/react'
import { ArrowLeft, Check, Play, Redo2, Save, Undo2 } from 'lucide-react'
import api from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { useColorMode } from '../../lib/appearance.js'
import { WorkflowCanvas, ports, triggers } from './WorkflowCanvas.jsx'
import { NodeEditor, Select, Text, identifier } from './WorkflowInspector.jsx'
import { ExecutionHistory, Simulation, WorkflowConsole, traceExecution } from './WorkflowRun.jsx'
import '../../styles/workflow-editor.css'

const none = { nodes: [], edges: [] }
const button = 'button button-secondary'
const clamp = (value, limit) => Math.max(-limit, Math.min(limit, Math.round(value)))
const code = (id, port) => id + ':' + port
const errorMessage = failure => Object.values(failure.response?.data?.errors ?? {}).flat().join(' ') || failure.response?.data?.message || 'Could not save the workflow.'

function WorkflowSettings({ graph, edit, change }) {
  return <section className="workflow-settings">
    <Select label="Trigger" value={graph.trigger.type} disabled={!edit} onChange={type => change({ trigger: { type, value: '' } })}>
      {Object.entries(triggers).map(([key, title]) => <option key={key} value={key}>{title}</option>)}
    </Select>
    {['exact', 'contains', 'button', 'list', 'template_reply'].includes(graph.trigger.type) &&
      <Text label={['exact', 'contains'].includes(graph.trigger.type) ? 'Keyword' : 'Reply ID (optional)'} value={graph.trigger.value} disabled={!edit}
        onChange={value => change({ trigger: { ...graph.trigger, value } })} maxLength={200} />}
  </section>
}

function Editor({ flow: initial, permissions, options, onClose, onChanged }) {
  const [saved, setSaved] = useState(initial)
  const [history, setHistory] = useState({ past: [], present: initial, future: [] })
  const [tab, setTab] = useState('editor')
  const [inspector, setInspector] = useState(null)
  const [selection, setSelection] = useState(none)
  const [library, setLibrary] = useState(null)
  const [snap, setSnap] = useState(false)
  const [fullscreen, setFullscreen] = useState(false)
  const [testOpen, setTestOpen] = useState(false)
  const [testSteps, setTestSteps] = useState([])
  const [frame, setFrame] = useState(null)
  const [execution, setExecution] = useState(null)
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const canvas = useReactFlow()
  const { user } = useAuth()
  const appearance = useColorMode()
  const clipboard = useRef([])
  const animation = useRef([])
  const flow = history.present
  const graph = flow.draft
  const editable = permissions.edit && !busy && tab === 'editor'
  const dirty = JSON.stringify(flow) !== JSON.stringify(saved)
  const liveTrace = useMemo(() => traceExecution(execution), [execution])

  const commit = useCallback(recipe => setHistory(current => {
    const next = recipe(current.present)
    if (JSON.stringify(next) === JSON.stringify(current.present)) return current
    return { past: [...current.past.slice(-79), current.present], present: next, future: [] }
  }), [])
  const change = useCallback(recipe => commit(current => ({ ...current, draft: recipe(current.draft) })), [commit])
  const viewport = useCallback(view => setHistory(current => {
    const previous = current.present.draft.viewport
    const next = { x: clamp(view.x, 50000), y: clamp(view.y, 50000), zoom: Math.round(view.zoom * 10000) / 10000 }
    if (JSON.stringify(previous) === JSON.stringify(next)) return current
    return { ...current, present: { ...current.present, draft: { ...current.present.draft, viewport: next } } }
  }), [])

  const update = useCallback((id, values) => change(current => ({ ...current, nodes: current.nodes.map(node =>
    node.id === id ? { ...node, ...values } : node) })), [change])

  const remove = useCallback((nodes, edges) => {
    change(current => {
      const deleting = new Set(nodes.filter(id => current.nodes.find(node => node.id === id)?.type !== 'start'))
      return { ...current, nodes: current.nodes.filter(node => !deleting.has(node.id)).map(node => ({
        ...node, edges: Object.fromEntries(Object.entries(node.edges ?? {}).filter(([port, target]) => !deleting.has(target) && !edges.includes(code(node.id, port)))),
      })) }
    })
    setSelection(none)
    if (nodes.length) setInspector(null)
  }, [change])

  const paste = useCallback(source => {
    if (!source.length) return
    change(current => {
      const copies = source.filter(node => node.type !== 'start').slice(0, Math.max(0, 50 - current.nodes.length))
      const ids = new Map(copies.map(node => [node.id, identifier()]))
      return { ...current, nodes: [...current.nodes, ...copies.map(node => ({
        ...node, id: ids.get(node.id), x: clamp(node.x + 48, 8000), y: clamp(node.y + 48, 8000),
        edges: Object.fromEntries(Object.entries(node.edges ?? {}).filter(([, target]) => ids.has(target)).map(([key, target]) => [key, ids.get(target)])),
      }))] }
    })
  }, [change])

  function undo(redo = false) {
    setHistory(current => {
      const source = redo ? current.future[0] : current.past.at(-1)
      if (!source) return current
      const restoreRevision = item => ({ ...item, draft: { ...item.draft, viewport: current.present.draft.viewport }, revision: saved.revision, active: saved.active, published_version_id: saved.published_version_id })
      return redo
        ? { past: [...current.past, current.present], present: restoreRevision(source), future: current.future.slice(1) }
        : { past: current.past.slice(0, -1), present: restoreRevision(source), future: [current.present, ...current.future] }
    })
  }

  async function persist(action) {
    if (busy) return
    setBusy(true)
    setError('')
    setNotice('')
    try {
      let next = flow
      if (dirty) {
        if (!permissions.edit) return
        const { data } = await api.patch('/api/app/automations/flows/' + flow.id, { name: flow.name, draft: graph, revision: flow.revision })
        next = data
        setSaved(data)
        setHistory(current => ({ ...current, present: data }))
      }
      if (action) {
        const input = action === 'publish' ? { revision: next.revision } : { active: !next.active }
        const { data } = await api.post('/api/app/automations/flows/' + flow.id + '/' + action, input)
        setSaved(data)
        setHistory(current => ({ ...current, present: data }))
      }
      setNotice(action === 'publish' ? 'Version published.' : action ? 'Activation updated.' : 'Draft saved.')
      onChanged()
    } catch (failure) { setError(errorMessage(failure)) } finally { setBusy(false) }
  }

  useEffect(() => {
    if (!dirty) return
    const prevent = event => { event.preventDefault(); event.returnValue = '' }
    window.addEventListener('beforeunload', prevent)
    const unsubscribe = router.on('before', () => window.confirm('Discard unsaved changes?'))
    return () => { window.removeEventListener('beforeunload', prevent); unsubscribe() }
  }, [dirty])

  const stopAnimation = useCallback(() => {
    animation.current.forEach(window.clearTimeout)
    animation.current = []
  }, [])
  useEffect(() => stopAnimation, [stopAnimation])
  function playTrace(steps, previous = []) {
    stopAnimation()
    setTestSteps(steps)
    if (!steps.length) { setFrame(null); return }
    let start = 0
    while (start < previous.length && start < steps.length && JSON.stringify(previous[start]) === JSON.stringify(steps[start])) start++
    const setStep = index => {
      const step = steps[index]
      const states = Object.fromEntries(steps.slice(0, index + 1).map(item => [item.node, item.status]))
      const visitedEdges = Object.fromEntries(steps.slice(0, index).filter(item => item.branch && item.target).map(item => [code(item.node, item.branch), item.target]))
      if (index < steps.length - 1) {
        const activeEdge = step.target && step.branch ? code(step.node, step.branch) : null
        setFrame({ states: { ...states, [step.node]: 'active' }, activeEdge, activeTarget: step.target, visitedEdges })
      } else setFrame({ states, visitedEdges })
    }
    if (start >= steps.length || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { setStep(steps.length - 1); return }
    setStep(start)
    for (let index = start + 1; index < steps.length; index++) {
      animation.current.push(window.setTimeout(() => setStep(index), (index - start) * 350))
    }
  }

  useEffect(() => {
    function keyboard(event) {
      const target = event.target
      if (event.key === 'Escape') {
        if (library) setLibrary(null)
        else if (inspector) setInspector(null)
        else if (testOpen) { setTestOpen(false); stopAnimation(); setFrame(null) }
        else if (fullscreen) setFullscreen(false)
        else setSelection(none)
        return
      }
      const mod = event.ctrlKey || event.metaKey
      const key = event.key.toLowerCase()
      if (mod && key === 's' && permissions.edit) { event.preventDefault(); if (dirty) persist(); return }
      if (target.closest?.('input, textarea, select, [contenteditable="true"]') || tab !== 'editor') return
      if (event.key === 'Delete' && editable) { event.preventDefault(); remove(selection.nodes, selection.edges) }
      else if (mod && key === 'z' && editable) { event.preventDefault(); undo(event.shiftKey) }
      else if (mod && key === 'a') { event.preventDefault(); setSelection({ nodes: graph.nodes.map(node => node.id), edges: [] }) }
      else if (mod && key === 'c') { event.preventDefault(); clipboard.current = graph.nodes.filter(node => selection.nodes.includes(node.id)) }
      else if (mod && key === 'v' && editable) { event.preventDefault(); paste(clipboard.current) }
      else if (!mod && key === 'f') { event.preventDefault(); canvas.fitView({ padding: .22, duration: 180 }) }
      else if (!mod && ['+', '=', '-'].includes(key)) { event.preventDefault(); key === '-' ? canvas.zoomOut() : canvas.zoomIn() }
    }
    window.addEventListener('keydown', keyboard)
    return () => window.removeEventListener('keydown', keyboard)
  })

  const actions = useMemo(() => ({
    add: setLibrary, edit: id => { setInspector(id); setLibrary(null) }, remove,
    duplicate: id => paste(graph.nodes.filter(node => node.id === id)), clear: () => setSelection(none),
    pick: (changes, type) => setSelection(current => {
      const items = new Set(current[type])
      changes.forEach(item => item.selected ? items.add(item.id) : items.delete(item.id))
      return { ...current, [type]: [...items] }
    }),
    move: dragged => change(current => {
      const positions = new Map(dragged.map(node => [node.id, node.position]))
      return { ...current, nodes: current.nodes.map(node => positions.has(node.id) ? {
        ...node, x: clamp(positions.get(node.id).x, 8000), y: clamp(positions.get(node.id).y, 8000),
      } : node) }
    }),
    connect: (connection, old) => change(current => ({ ...current, nodes: current.nodes.map(node => {
      if (node.id !== connection.source && node.id !== old?.source) return node
      const edges = { ...node.edges }
      if (node.id === old?.source) delete edges[old.sourceHandle]
      if (node.id === connection.source) edges[connection.sourceHandle] = connection.target
      return { ...node, edges }
    }) })),
    trigger: type => {
      change(current => ({ ...current, trigger: { type, value: '' } }))
      setInspector(graph.nodes.find(node => node.type === 'start')?.id)
      setLibrary(null)
    },
    choose: (type, context, position) => {
      const id = identifier()
      change(current => {
        if (current.nodes.length >= 50) return current
        const origin = current.nodes.find(node => node.id === context?.source)
        const target = origin?.edges?.[context.port]
        const config = ['buttons', 'list'].includes(type) ? { options: [{ key: identifier().slice(0, 14), title: '' }] } : {}
        const x = context?.position?.x ?? (origin ? origin.x + 270 : position.x)
        const y = context?.position?.y ?? (origin ? origin.y + 48 : position.y)
        const candidate = { id, type, x: clamp(x, 8000), y: clamp(y, 8000), config, edges: {} }
        const nextPort = ports(candidate)[0]?.[0]
        if (target && !nextPort) return current
        if (target) candidate.edges[nextPort] = target
        return { ...current, nodes: [...current.nodes.map(node => node.id === origin?.id ?
          { ...node, edges: { ...node.edges, [context.port]: id } } : node), candidate] }
      })
      setLibrary(null)
      setSelection({ nodes: [id], edges: [] })
      setInspector(id)
    },
    viewport,
  }), [change, graph.nodes, paste, remove, viewport])

  const model = tab === 'executions' && execution ? execution.graph : graph
  const activeInspector = graph.nodes.find(node => node.id === inspector)
  const nodeCount = model.nodes.length
  const connectionCount = model.nodes.reduce((count, node) => count + Object.keys(node.edges ?? {}).length, 0)
  const canTest = permissions.edit || permissions.create
  const input = values => change(current => ({ ...current, ...values }))
  function selectTab(key) {
    setTab(key)
    setSelection(none); setLibrary(null); setInspector(null)
    if (key !== 'executions') setExecution(null)
    if (key !== 'editor') { stopAnimation(); setTestOpen(false); setFrame(null) }
  }

  return <section className={'workflow-editor' + (fullscreen ? ' is-fullscreen' : '')}>
    <header className="workflow-header">
      <div className="workflow-heading">
        <button type="button" className="workflow-icon" onClick={() => { if (!dirty || window.confirm('Discard unsaved changes?')) onClose() }} aria-label="Back to flows"><ArrowLeft size={17} /></button>
        <div><input className="workflow-title" aria-label="Flow name" maxLength={120} value={flow.name}
          disabled={!permissions.edit || busy} onChange={event => commit(current => ({ ...current, name: event.target.value }))} />
          <span className="workflow-status">{dirty ? 'Unsaved draft' : flow.active ? 'Active' : flow.published_version_id ? 'Published · Inactive' : 'Draft'}</span></div>
      </div>
      <div className="workflow-header-actions">
        {permissions.edit && <><button type="button" className="workflow-icon" aria-label="Undo" disabled={!history.past.length || busy} onClick={() => undo()}><Undo2 size={17} /></button>
          <button type="button" className="workflow-icon" aria-label="Redo" disabled={!history.future.length || busy} onClick={() => undo(true)}><Redo2 size={17} /></button>
          <button type="button" className={button} disabled={!dirty || busy} onClick={() => persist()}><Save size={15} /> Save draft</button></>}
        {canTest && <button type="button" className={button} onClick={() => { selectTab('editor'); setTestOpen(!testOpen) }}><Play size={15} /> Test flow</button>}
        {permissions.publish && <button type="button" className="button button-primary" disabled={busy || dirty && !permissions.edit} onClick={() => persist('publish')}><Check size={15} /> Publish</button>}
      </div>
    </header>
    <nav className="workflow-tabs" aria-label="Workflow editor sections">
      {['editor', ...(permissions.logs && permissions.sessions ? ['executions'] : []), 'settings'].map(key => <button type="button" key={key}
        aria-current={tab === key ? 'page' : undefined} onClick={() => selectTab(key)}>{key[0].toUpperCase() + key.slice(1)}</button>)}
    </nav>
    {notice && <p role="status" className="workflow-notice">{notice}</p>}
    {error && <p role="alert" className="alert alert-error">{error}</p>}
    {tab === 'settings' && <section className="workflow-settings workflow-settings-page">
      <WorkflowSettings graph={graph} edit={permissions.edit && !busy} change={input} />
      <Select label="WhatsApp account" value={graph.connection_id} disabled={!permissions.edit || busy} onChange={value => input({ connection_id: value ? Number(value) : null })}>
        <option value="">Any connected account</option>{options.accounts?.map(account => <option key={account.id} value={account.id}>{account.phone_number_id}</option>)}
      </Select>
      <Text label="Priority (lowest runs first)" type="number" min={1} max={1000} value={graph.priority} disabled={!permissions.edit || busy} onChange={priority => input({ priority: Number(priority) })} />
      <Text label="Session timeout (minutes)" type="number" min={1} max={10080} value={graph.timeout_minutes} disabled={!permissions.edit || busy} onChange={value => input({ timeout_minutes: Number(value) })} />
      <Text label="Unexpected reply fallback" area value={graph.fallback} disabled={!permissions.edit || busy} onChange={fallback => input({ fallback })} />
      {permissions.activate && flow.published_version_id && <button type="button" className={button} disabled={busy || dirty} onClick={() => persist('activation')}>{flow.active ? 'Deactivate flow' : 'Activate flow'}</button>}
    </section>}
    {tab === 'executions' && <ExecutionHistory flow={flow} owner={user?.account_owner_id} inspect={setExecution} detail={execution} />}
    {(tab === 'editor' || tab === 'executions' && execution) && <div className="workflow-stage">
      <WorkflowCanvas key={tab === 'editor' ? 'editor' : 'execution-' + execution.id} graph={model} appearance={appearance}
        editable={editable} actions={actions} execution={tab === 'executions' ? liveTrace : frame}
        selection={selection} snap={snap} toggleSnap={() => setSnap(!snap)} fullscreen={fullscreen} toggleFullscreen={() => setFullscreen(!fullscreen)}
        test={editable && canTest ? () => setTestOpen(true) : null} library={library} setLibrary={setLibrary} />
      {tab === 'editor' && activeInspector && !testOpen && <NodeEditor key={inspector} node={activeInspector} editable={editable} options={options} update={update} close={() => setInspector(null)}
        settings={<WorkflowSettings graph={graph} edit={editable} change={input} />} />}
      {tab === 'editor' && testOpen && <Simulation graph={graph} close={() => { setTestOpen(false); stopAnimation(); setFrame(null) }} renderTrace={playTrace} />}
    </div>}
    {tab !== 'settings' && <><footer className="workflow-footer"><span>{nodeCount} nodes · {connectionCount} connections</span>
      <span>{tab === 'editor' ? 'Shift + drag to select · Space + drag to pan' : execution ? 'Published version ' + execution.version : ''}</span></footer>
      <WorkflowConsole steps={tab === 'editor' ? testSteps : []} detail={tab === 'executions' ? execution : null} /></>}
  </section>
}

export default function FlowBuilder(props) {
  return <ReactFlowProvider><Editor {...props} /></ReactFlowProvider>
}
