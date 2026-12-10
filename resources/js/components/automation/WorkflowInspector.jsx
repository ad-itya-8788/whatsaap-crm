import { useState } from 'react'
import { Plus, X } from 'lucide-react'
import { nodeTypes, ports } from './WorkflowCanvas.jsx'

const button = 'button button-secondary'
const field = 'input'
export const identifier = () => 'n_' + (crypto.randomUUID?.() ?? Array.from(crypto.getRandomValues(new Uint8Array(10)), n => n.toString(16).padStart(2, '0')).join(''))
const entries = value => Array.isArray(value) ? Object.fromEntries(value.map((item, index) => [index, item])) : value ?? {}
export function Select({ label, value, onChange, children, disabled }) {
  return <label>{label}<select className={field} value={value ?? ''} onChange={event => onChange(event.target.value)} disabled={disabled}>{children}</select></label>
}

export function Text({ label, value, onChange, area, type = 'text', ...props }) {
  const options = { className: field, value: value ?? '', onChange: event => onChange(event.target.value), ...props }
  return <label>{label}{area ? <textarea {...options} rows={3} /> : <input {...options} type={type} />}</label>
}

function TemplateFields({ selection, set, options, disabled }) {
  const template = options.templates?.find(row => Number(row.id) === Number(selection.template_id))
  const placeholders = text => [...new Set(Array.from((text ?? '').matchAll(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g), match => match[1]))]
  const parameter = (group, key, label) => <Text key={group + key} label={label} value={selection[group]?.[key]}
    onChange={value => set(group, { ...entries(selection[group]), [key]: value })} disabled={disabled} maxLength={1024} />
  return <>
    <Select label="Approved template" value={selection.template_id} disabled={disabled}
      onChange={id => set('template_id', id ? Number(id) : null, { body: {}, header: {}, buttons: {} })}>
      <option value="">Select template</option>
      {options.templates?.map(row => <option key={row.id} value={row.id}>{row.name} ({row.language})</option>)}
    </Select>
    {template && <>
      {placeholders(template.body_text).map(name => parameter('body', /^\d+$/.test(name) ? Number(name) - 1 : name, 'Body {{' + name + '}}'))}
      {String(template.header_type).toLowerCase() === 'text' && placeholders(template.header_content).map(name =>
        parameter('header', /^\d+$/.test(name) ? Number(name) - 1 : name, 'Header {{' + name + '}}'))}
      {(template.buttons ?? []).map((item, index) => {
        const type = item.type?.toUpperCase()
        return (type === 'URL' && placeholders(item.url).length > 0 || ['COPY_CODE', 'QUICK_REPLY'].includes(type))
          ? parameter('buttons', index, 'Button ' + (index + 1) + ' parameter') : null
      })}
    </>}
  </>
}

export function NodeEditor({ node, update, close, editable, options, settings }) {
  const config = node.config ?? {}
  const disabled = !editable
  const set = (key, value, extra = {}) => update(node.id, { config: { ...config, ...extra, [key]: value } })
  const type = node.type
  const list = Array.isArray(config.options) ? config.options : []
  const [unit, setUnit] = useState(1)
  const editOption = (key, change) => set('options', list.map(item => item.key === key ? { ...item, ...change } : item))
  const text = (label, key = 'text', props = {}) => <Text label={label} value={config[key]} onChange={value => set(key, value)} disabled={disabled} {...props} />
  return <aside className="automation-inspector">
    <header><h3>{nodeTypes[type]}</h3>
      <button type="button" className="workflow-icon" onClick={close} aria-label="Close inspector"><X size={17} /></button></header>
    <Text label="Node name" value={node.name} onChange={name => update(node.id, { name })} disabled={disabled} maxLength={100} />
    {type === 'start' && settings}
    {['text', 'buttons', 'list', 'input', 'image', 'video', 'document'].includes(type) &&
      text(type === 'input' ? 'Prompt (optional)' : ['image', 'video', 'document'].includes(type) ? 'Caption' : 'Message', 'text', { area: true })}
    {type === 'list' && text('Open list button label', 'label', { maxLength: 20 })}
    {['buttons', 'list'].includes(type) && <>
      {list.map((option, index) => <div className="automation-option" key={option.key}>
        <Text label={'Option ' + (index + 1)} value={option.title} onChange={title => editOption(option.key, { title })} disabled={disabled} maxLength={type === 'buttons' ? 20 : 24} />
        {type === 'list' && <Text label="Description" value={option.description} onChange={description => editOption(option.key, { description })} disabled={disabled} maxLength={72} />}
        {editable && <div className="automation-actions">{[-1, 1].map(direction =>
          <button key={direction} type="button" className={button} disabled={!list[index + direction]} onClick={() => {
            const sorted = [...list]
            ;[sorted[index], sorted[index + direction]] = [sorted[index + direction], sorted[index]]
            set('options', sorted)
          }}>{direction < 0 ? 'Move up' : 'Move down'}</button>)}</div>}
        {editable && <button type="button" className={button} onClick={() => {
          const edges = { ...node.edges }
          delete edges[option.key]
          update(node.id, { config: { ...config, options: list.filter(item => item.key !== option.key) }, edges })
        }}>Remove option</button>}
      </div>)}
      {editable && list.length < (type === 'buttons' ? 3 : 10) &&
        <button type="button" className={button} onClick={() => set('options', [...list, { key: identifier().slice(0, 14), title: '' }])}><Plus size={15} /> Add option</button>}
    </>}
    {['image', 'video', 'document'].includes(type) && text('HTTPS media URL', 'url', { type: 'url' })}
    {type === 'template' && <TemplateFields selection={config} set={set} options={options} disabled={disabled} />}
    {['input', 'condition'].includes(type) && text('Session variable', 'key', { maxLength: 40 })}
    {type === 'condition' && <>
      <Select label="Comparison" value={config.operator} onChange={value => set('operator', value)} disabled={disabled}>
        <option value="">Choose comparison</option><option value="equals">Equals</option><option value="contains">Contains</option><option value="exists">Has a value</option>
      </Select>
      {config.operator !== 'exists' && text('Compare with', 'value')}
    </>}
    {type === 'delay' && <>
      <Text label="Duration" value={config.seconds == null ? '' : config.seconds / unit} onChange={value => set('seconds', Math.round(Number(value) * unit))} type="number" min={1 / unit} max={86400 / unit} step="any" disabled={disabled} />
      <Select label="Time unit" value={unit} onChange={value => setUnit(Number(value))} disabled={disabled}>
        <option value="1">Seconds</option><option value="60">Minutes</option><option value="3600">Hours</option>
      </Select>
    </>}
    {['agent', 'handover', 'tag'].includes(type) && <Select label={type === 'tag' ? 'Contact tag' : 'Inbox agent'}
      value={config[type === 'tag' ? 'tag_id' : 'agent_id']} onChange={value => set(type === 'tag' ? 'tag_id' : 'agent_id', Number(value))} disabled={disabled}>
      <option value="">Select</option>
      {(type === 'tag' ? options.tags : options.agents)?.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
    </Select>}
    {['text', 'buttons', 'list', 'input', 'image', 'video', 'document', 'template'].includes(type) && <>
      <small>Use <code>{'{{name}}'}</code>, <code>{'{{phone}}'}</code>, or a captured session variable.</small>
      <div className="workflow-phone" aria-label="WhatsApp preview">
        <div className="workflow-bubble">{config.text || options.templates?.find(item => item.id === config.template_id)?.body_text || 'Message preview'}</div>
        {list.map(option => <span className="workflow-bubble-option" key={option.key}>{option.title || 'Untitled option'}</span>)}
      </div>
    </>}
    {ports(node).map(([key, label]) => <div className="workflow-connection-summary" key={key}>
      <span>{label}</span><small>{node.edges?.[key] ? 'Connected' : 'Unconnected'}</small>
    </div>)}
  </aside>
}
