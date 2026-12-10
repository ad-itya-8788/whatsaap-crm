import { memo, useEffect, useMemo, useRef, useState } from 'react'
import { Background, BackgroundVariant, BaseEdge, ConnectionMode, EdgeLabelRenderer, Handle, MarkerType, MiniMap, Panel, Position, ReactFlow, SelectionMode, applyNodeChanges, getBezierPath, useReactFlow, useUpdateNodeInternals } from '@xyflow/react'
import { Bot, Check, CircleAlert, Clock, Copy, Expand, GitBranch, Image, List, Mail, Maximize, MessageSquare, Minus, Pencil, Plus, Scan, Search, Tag, Trash2, UserRound, Video, X, Zap } from 'lucide-react'
import '@xyflow/react/dist/style.css'

export const nodeTypes = {
  start: 'WhatsApp Trigger', text: 'Text Message', buttons: 'Reply Buttons', list: 'Interactive List', template: 'WhatsApp Template',
  image: 'Image', video: 'Video', document: 'Document', input: 'User Input', condition: 'Condition', delay: 'Delay',
  tag: 'Assign Tag', agent: 'Assign Agent', handover: 'Human Handover', end: 'End Conversation',
}
export const triggers = {
  incoming: 'Incoming message', first: 'First conversation', exact: 'Exact keyword', contains: 'Keyword contains',
  button: 'Button reply', list: 'List reply', template_reply: 'Template quick reply', manual: 'Manual activation',
}
export const ports = node => {
  if (node.type === 'end') return []
  if (node.type === 'condition') return [['yes', 'True'], ['no', 'False']]
  if (['buttons', 'list'].includes(node.type)) return (Array.isArray(node.config?.options) ? node.config.options : []).map(item => [item.key, item.title || 'Untitled option'])
  return [['next', node.type === 'handover' ? 'Resume' : 'Next']]
}

const groups = {
  Messages: ['text', 'buttons', 'list', 'template', 'image', 'video', 'document'],
  'Flow logic': ['condition', 'input', 'delay'],
  Actions: ['tag', 'agent', 'handover', 'end'],
}
const icons = { start: Zap, text: Mail, buttons: List, list: List, template: MessageSquare, image: Image, video: Video, document: Mail, input: MessageSquare, condition: GitBranch, delay: Clock, tag: Tag, agent: UserRound, handover: UserRound, end: Check }
const family = type => type === 'start' ? 'trigger' : groups.Messages.includes(type) ? 'message' : groups['Flow logic'].includes(type) ? 'logic' : 'action'
const edgeKey = (source, port) => source + ':' + port

function summary(node, trigger) {
  const config = node.config ?? {}
  if (node.type === 'start') return triggers[trigger?.type] ?? 'Select trigger'
  if (node.type === 'delay') return config.seconds ? config.seconds + ' seconds' : 'Set a duration'
  if (node.type === 'condition') return config.key ? config.key + ' · ' + (config.operator ?? 'choose operator') : 'Select a variable'
  if (node.type === 'input') return config.key ? 'Save reply to ' + config.key : 'Set a session variable'
  if (['buttons', 'list'].includes(node.type)) return (config.options?.length ?? 0) + ' options'
  if (node.type === 'template') return config.template_id ? 'Approved template selected' : 'Select a template'
  if (['agent', 'handover', 'tag'].includes(node.type)) return config.agent_id || config.tag_id ? 'Assignment configured' : 'Select assignment'
  if (node.type === 'end') return 'Close the conversation'
  return config.text || (config.url ? 'HTTPS attachment' : 'Add message content')
}

function incomplete(node) {
  const config = node.config ?? {}
  if (['buttons', 'list'].includes(node.type) && (!config.text || !config.options?.length || (!Array.isArray(config.options) || config.options.some(option => !option.title?.trim())) || node.type === 'list' && !config.label)) return true
  const required = { text: 'text', template: 'template_id', image: 'url', video: 'url', document: 'url', input: 'key', delay: 'seconds', tag: 'tag_id', agent: 'agent_id', handover: 'agent_id', condition: 'operator' }
  return (required[node.type] && !config[required[node.type]]) || ports(node).some(([port]) => node.type !== 'handover' && !node.edges?.[port])
}

const WorkflowNode = memo(function WorkflowNode({ id, data, selected }) {
  const { node, actions, editable, trigger, state } = data
  const Icon = icons[node.type] ?? Bot
  const outputs = ports(node)
  const updateInternals = useUpdateNodeInternals()
  const handles = outputs.map(([key]) => key).join(',')
  useEffect(() => { updateInternals(id) }, [handles, id, updateInternals])
  const stateLabel = { active: 'Executing', completed: 'Completed', waiting: 'Waiting', delayed: 'Delayed', failed: 'Failed', handover: 'Human handover' }[state]
  return <div className={'workflow-node workflow-' + family(node.type) + (selected ? ' is-selected' : '') + (stateLabel ? ' is-' + state : '')}>
    {node.type !== 'start' && <Handle type="target" id="in" position={Position.Left} isConnectable={editable} aria-label="Input" />}
    <div className="workflow-node-body">
      <span className="workflow-node-icon"><Icon size={21} /></span>
      <div className="workflow-node-name"><small>{nodeTypes[node.type]}</small><strong>{node.name || nodeTypes[node.type]}</strong></div>
      <span className="workflow-node-indicator" title={stateLabel || (incomplete(node) ? 'Configuration or connections missing' : 'Configured')}>
        {state === 'completed' ? <Check size={15} /> : ['waiting', 'delayed', 'handover'].includes(state) ? <Clock size={15} /> : state === 'failed' || incomplete(node) ? <CircleAlert size={15} /> : null}
      </span>
      <p title={summary(node, trigger)}>{summary(node, trigger)}</p>
    </div>
    {!!outputs.length && <div className="workflow-ports">{outputs.map(([key, label]) => <div key={key} className="workflow-port">
      <span>{label}</span>
      {editable && <button type="button" className="nodrag nopan" aria-label={'Add node after ' + label} title={'Add node after ' + label} onClick={() => actions.add({ source: id, port: key })}><Plus size={12} /></button>}
      <Handle type="source" id={key} position={Position.Right} isConnectable={editable} aria-label={'Output ' + label} />
    </div>)}</div>}
    {selected && <div className="workflow-node-actions nodrag nopan">
      <button type="button" onClick={() => actions.edit(id)} aria-label="Edit node" title="Edit node"><Pencil size={14} /></button>
      {editable && node.type !== 'start' && <>
        <button type="button" onClick={() => actions.duplicate(id)} aria-label="Duplicate node" title="Duplicate node"><Copy size={14} /></button>
        <button type="button" onClick={() => actions.remove([id], [])} aria-label="Delete node" title="Delete node"><Trash2 size={14} /></button>
      </>}
    </div>}
  </div>
})

function WorkflowEdge({ id, source, sourceHandleId, markerEnd, selected, data, ...coordinates }) {
  const [path, x, y] = getBezierPath(coordinates)
  return <>
    <BaseEdge id={id} path={path} markerEnd={markerEnd} interactionWidth={20} className={'workflow-edge' + (selected ? ' is-selected' : '') + (data?.visited ? ' is-visited' : '')} />
    {data?.active && <BaseEdge path={path} className="workflow-edge-pulse" interactionWidth={0} />}
    {selected && data?.editable && <EdgeLabelRenderer><button type="button" style={{ transform: `translate(-50%, -50%) translate(${x}px,${y}px)` }}
      className="workflow-edge-add nodrag nopan" aria-label="Insert node on connection" title="Insert node on connection"
      onClick={() => data.add({ source, port: sourceHandleId, position: { x, y } })}><Plus size={15} /></button></EdgeLabelRenderer>}
  </>
}

const renderers = { workflow: WorkflowNode }
const edgeRenderers = { workflow: WorkflowEdge }

export function WorkflowLibrary({ context, close, choose, trigger }) {
  const [search, setSearch] = useState('')
  const match = title => title.toLowerCase().includes(search.trim().toLowerCase())
  return <aside className="workflow-library" aria-label="Node library">
    <header><strong>{context?.source ? 'Add connected node' : 'Node library'}</strong><button type="button" className="workflow-icon" onClick={close} aria-label="Close node library"><X size={17} /></button></header>
    <label className="workflow-search"><Search size={16} /><input autoFocus placeholder="Search nodes" aria-label="Search nodes" value={search} onChange={event => setSearch(event.target.value)} /></label>
    <div className="workflow-library-list">
      {!context?.source && <section><h3>Triggers</h3>{Object.entries(triggers).filter(([, label]) => match(label)).map(([type, label]) =>
        <button type="button" key={type} onClick={() => trigger(type)}><Zap size={16} />{label}</button>)}</section>}
      {Object.entries(groups).map(([group, types]) => {
        const visible = types.filter(type => (!context?.insert || type !== 'end') && match(nodeTypes[type]))
        if (!visible.length) return null
        return <section key={group}><h3>{group}</h3>{visible.map(type => {
          const Icon = icons[type]
          return <button type="button" key={type} draggable onDragStart={event => {
            event.dataTransfer.setData('application/workflow-node', type)
            event.dataTransfer.effectAllowed = 'copy'
          }} onClick={() => choose(type)}><Icon size={16} />{nodeTypes[type]}</button>
        })}</section>
      })}
      {search && !Object.values(nodeTypes).some(match) && (context?.source || !Object.values(triggers).some(match)) && <p>No matching nodes.</p>}
    </div>
  </aside>
}

function reachable(graph, from, target, omit) {
  const pending = [from]
  const seen = new Set()
  const byId = new Map(graph.nodes.map(node => [node.id, node]))
  while (pending.length) {
    const id = pending.pop()
    if (id === target) return true
    if (seen.has(id)) continue
    seen.add(id)
    for (const [port, next] of Object.entries(byId.get(id)?.edges ?? {})) {
      if (edgeKey(id, port) !== omit) pending.push(next)
    }
  }
  return false
}

export function WorkflowCanvas({ graph, editable, actions, execution, selection, snap, toggleSnap, fullscreen, toggleFullscreen, test, library, setLibrary, appearance }) {
  const flow = useReactFlow()
  const bounds = useRef(null)
  const reconnecting = useRef(null)
  const [zoom, setZoom] = useState(graph.viewport?.zoom ?? 1)
  const [positions, setPositions] = useState([])
  const [dimensions, setDimensions] = useState({})
  const [scrollPan, setScrollPan] = useState(false)
  const selectedNodes = selection.nodes
  const selectedEdges = selection.edges
  const nodes = useMemo(() => graph.nodes.map(node => ({
    id: node.id, measured: dimensions[node.id], type: 'workflow', position: { x: node.x, y: node.y },
    selected: selectedNodes.includes(node.id), data: { node, actions, editable, trigger: graph.trigger, state: execution?.states[node.id] },
    dragHandle: '.workflow-node-body',
  })), [graph.nodes, graph.trigger, selectedNodes, editable, actions, execution, dimensions])
  const mergedNodes = useMemo(() => applyNodeChanges(positions, nodes), [positions, nodes])
  const edges = useMemo(() => graph.nodes.flatMap(node => Object.entries(node.edges ?? {}).map(([port, target]) => ({
    id: edgeKey(node.id, port), source: node.id, sourceHandle: port, target, targetHandle: 'in', type: 'workflow',
    markerEnd: { type: MarkerType.ArrowClosed, color: 'var(--workflow-edge)' }, selected: selectedEdges.includes(edgeKey(node.id, port)),
    data: { editable, add: actions.add, visited: execution?.visitedEdges?.[edgeKey(node.id, port)] === target, active: execution?.activeEdge === edgeKey(node.id, port) && execution?.activeTarget === target },
  }))), [graph.nodes, selectedEdges, editable, actions, execution])

  function valid({ source, sourceHandle, target, targetHandle }) {
    const origin = graph.nodes.find(node => node.id === source)
    const destination = graph.nodes.find(node => node.id === target)
    return Boolean(editable && origin && destination && source !== target && destination.type !== 'start' && targetHandle === 'in'
      && (!origin.edges?.[sourceHandle] || reconnecting.current === edgeKey(source, sourceHandle))
      && ports(origin).some(([key]) => key === sourceHandle) && !reachable(graph, target, source, reconnecting.current))
  }

  function startAdd(type, position) {
    const box = bounds.current.getBoundingClientRect()
    actions.choose(type, library, position ?? flow.screenToFlowPosition({ x: box.left + box.width / 2, y: box.top + box.height / 2 }))
  }

  return <div ref={bounds} className="workflow-canvas" data-testid="workflow-canvas">
    <ReactFlow nodes={mergedNodes} edges={edges} nodeTypes={renderers} edgeTypes={edgeRenderers}
      colorMode={appearance} defaultViewport={graph.viewport ?? { x: 0, y: 0, zoom: 1 }} fitView={!graph.viewport} fitViewOptions={{ padding: .28, maxZoom: 1 }}
      minZoom={.16} maxZoom={2.6} snapToGrid={snap} snapGrid={[16, 16]} nodesDraggable={editable} nodesConnectable={editable}
      edgesReconnectable={editable} connectionMode={ConnectionMode.Strict} isValidConnection={valid} deleteKeyCode={null}
      selectionKeyCode="Shift" multiSelectionKeyCode={['Control', 'Meta', 'Shift']} selectionMode={SelectionMode.Partial} panActivationKeyCode="Space"
      panOnDrag={[0, 1, 2]} zoomOnScroll={!scrollPan} panOnScroll={scrollPan} zoomOnPinch zoomOnDoubleClick={false} preventScrolling
      onNodesChange={changes => {
        const measured = changes.filter(change => change.type === 'dimensions' && change.dimensions)
        if (measured.length) setDimensions(current => ({ ...current, ...Object.fromEntries(measured.map(change => [change.id, change.dimensions])) }))
        const movement = changes.filter(change => change.type === 'position')
        if (movement.length) setPositions(current => [...current.filter(old => !movement.some(change => change.id === old.id)), ...movement])
        const picked = changes.filter(change => change.type === 'select')
        if (picked.length) actions.pick(picked, 'nodes')
      }}
      onEdgesChange={changes => {
        const picked = changes.filter(change => change.type === 'select')
        if (picked.length) actions.pick(picked, 'edges')
      }}
      onNodeDragStop={(_, node, dragged) => {
        actions.move(dragged?.length ? dragged : [node])
        setPositions([])
      }}
      onNodeDoubleClick={(_, node) => actions.edit(node.id)}
      onNodeClick={(_, node) => { if (window.matchMedia('(pointer: coarse)').matches) actions.edit(node.id) }}
      onPaneClick={actions.clear}
      onConnect={connection => { if (valid(connection)) actions.connect(connection) }}
      onReconnectStart={(_, edge) => { reconnecting.current = edge.id }}
      onReconnectEnd={() => { reconnecting.current = null }}
      onReconnect={(oldEdge, connection) => { if (valid(connection)) actions.connect(connection, oldEdge) }}
      onMove={(_, view) => setZoom(view.zoom)}
      onMoveEnd={(_, view) => { if (editable) actions.viewport(view) }}
      onDragOver={event => { if (editable) { event.preventDefault(); event.dataTransfer.dropEffect = 'copy' } }}
      onDrop={event => {
        const type = event.dataTransfer.getData('application/workflow-node')
        if (editable && Object.values(groups).flat().includes(type)) {
          event.preventDefault()
          startAdd(type, flow.screenToFlowPosition({ x: event.clientX, y: event.clientY }))
        }
      }}>
      <Background variant={BackgroundVariant.Dots} gap={22} size={1} />
      {graph.nodes.length > 4 && <MiniMap position="bottom-right" pannable zoomable nodeColor="var(--workflow-minimap-node)" />}
      {editable && <Panel position="top-right"><button type="button" className="workflow-tool" onClick={() => setLibrary({})}><Plus size={16} /> Add node</button></Panel>}
      <Panel position="bottom-left"><div className="workflow-tools">
        <button type="button" className="workflow-tool" aria-label="Zoom out" onClick={() => flow.zoomOut()}><Minus size={16} /></button>
        <button type="button" className="workflow-tool" aria-label="Reset zoom" onClick={() => flow.zoomTo(1)}>{Math.round(zoom * 100)}%</button>
        <button type="button" className="workflow-tool" aria-label="Zoom in" onClick={() => flow.zoomIn()}><Plus size={16} /></button>
        <button type="button" className="workflow-tool" aria-label="Fit workflow" onClick={() => flow.fitView({ padding: .22, duration: 180 })}><Scan size={16} /></button>
        <button type="button" className="workflow-tool" aria-label="Scroll to pan" aria-pressed={scrollPan} onClick={() => setScrollPan(!scrollPan)}><Expand size={15} /></button>
        {editable && <button type="button" className="workflow-tool" aria-label="Snap to grid" aria-pressed={snap} onClick={toggleSnap}><GitBranch size={15} /></button>}
        <button type="button" className="workflow-tool" aria-label={fullscreen ? 'Exit fullscreen' : 'Fullscreen'} onClick={toggleFullscreen}><Maximize size={16} /></button>
      </div></Panel>
      {test && <Panel position={graph.nodes.length > 4 ? 'top-left' : 'bottom-right'}><button type="button" className="button button-primary" onClick={test}>Test flow</button></Panel>}
    </ReactFlow>
    {library && <WorkflowLibrary context={{ ...library, insert: Boolean(graph.nodes.find(node => node.id === library.source)?.edges?.[library.port]) }} close={() => setLibrary(null)} choose={startAdd} trigger={actions.trigger} />}
  </div>
}
