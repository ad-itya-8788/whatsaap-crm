import { useRef, useState } from 'react'
import ConfirmDialog from '../common/ConfirmDialog.jsx'
import Icon from '../common/Icon.jsx'
import TemplatePreview from '../templates/TemplatePreview.jsx'
import { errorMessage, renderTemplate } from '../../lib/utils.js'

const emptyForm = {
  enquiry_type: '',
  message_template_id: '',
  whatsapp_config_id: '',
  template_language: '',
  variable_map: {},
  is_active: true,
}

const mediaTypes = {
  image: { label: 'Image', accept: 'image/jpeg,image/png', hint: 'JPEG or PNG · up to 5 MB' },
  video: { label: 'Video', accept: 'video/mp4,video/3gpp,.3gp', hint: 'MP4 or 3GP · up to 16 MB' },
  document: { label: 'Document', accept: '.pdf,.txt,.csv,.doc,.docx,.xls,.xlsx,.ppt,.pptx', hint: 'PDF, text, spreadsheet, or Office file · up to 100 MB' },
}

const fieldSamples = {
  enquiry_id: 'ENQ1001',
  enquiry_type: 'admission',
  phone: '+919876543210',
  name: 'Avery Sharma',
  parent_name: 'Avery Sharma',
  first_name: 'Avery',
  last_name: 'Sharma',
  course: 'Computer Science',
  branch: 'City Campus',
}

function templateVariables(template) {
  return template?.required_variables || []
}

function variableLocation(variable) {
  if (variable.component === 'button') return `Button ${Number(variable.index ?? 0) + 1}`
  return variable.component === 'header' ? 'Header' : 'Body'
}

function variableMapForEditing(variableMap, template) {
  if (!Array.isArray(variableMap)) return variableMap || {}

  let bodyIndex = 0
  return Object.fromEntries(templateVariables(template).map((variable) => [
    variable.key,
    variable.component === 'body' ? variableMap[bodyIndex++] || '' : variable.component === 'header' ? 'variables.header_text' : '',
  ]))
}

function MappingPreview({ template, variables, form }) {
  const header = Object.create(null)
  const body = Object.create(null)
  for (const variable of variables) {
    if (variable.component !== 'header' && variable.component !== 'body') continue
    const field = form.variable_map[variable.key]?.trim().replace(/^variables\./, '') || variable.name
    const sample = field === 'enquiry_type' && form.enquiry_type ? form.enquiry_type : Object.hasOwn(fieldSamples, field) && fieldSamples[field]
    const values = variable.component === 'header' ? header : body
    values[variable.name] = sample || `Sample ${field.replaceAll('_', ' ')}`
  }

  return (
    <aside className="api-mapping-preview" aria-labelledby="mapping-preview-title">
      <div className="api-subheading">
        <h3 id="mapping-preview-title">WhatsApp preview</h3>
        <span className="api-status">Sample data</span>
      </div>
      <TemplatePreview
        template={template}
        showChrome={false}
        values={{}}
        headerText={renderTemplate(template.header_content, header)}
        body={renderTemplate(template.body_text, body)}
        mediaUrl={template.header_media_stored ? template.header_media_preview_url || '' : ''}
        mediaName={template.header_media_stored ? template.header_media_filename || '' : ''}
      />
    </aside>
  )
}

function MediaFields({ template, type, error, busy, disabled, onChange }) {
  const input = useRef(null)
  const [confirming, setConfirming] = useState(false)
  const media = mediaTypes[type]
  const stored = template.header_media_stored

  return (
    <section className="api-mapping-media" aria-labelledby="mapping-media-title">
      <div className="api-subheading">
        <h3 id="mapping-media-title">{media.label} header</h3>
        <span className={`api-status ${stored ? 'api-status-active' : 'api-status-disabled'}`}>{stored ? 'Stored in CRM' : 'Required'}</span>
      </div>
      <p className="field-hint">This file is shared by all enquiry mappings using this template.</p>
      <div className="api-media-file">
        <div className="api-media-detail">
          <span className="api-control-icon"><Icon name={type} size={19} /></span>
          <div>
            <strong>{stored ? template.header_media_filename || `${media.label} file` : `Choose a ${type} file`}</strong>
            {!stored && <small>{media.hint}</small>}
          </div>
        </div>
        <input
          hidden
          ref={input}
          type="file"
          aria-label={`Upload ${type} header`}
          accept={media.accept}
          disabled={disabled}
          onChange={(event) => {
            const file = event.target.files?.[0]
            event.target.value = ''
            if (file) onChange(file)
          }}
        />
        <div className="api-row-actions settings-actions">
          {stored && template.header_media_preview_url && (
            <a className="button button-sm button-secondary" href={template.header_media_preview_url} target="_blank" rel="noopener noreferrer">
              <Icon name="eye" size={15} /> Preview
            </a>
          )}
          <button type="button" className="button button-sm button-secondary" disabled={disabled} onClick={() => input.current?.click()}>
            <Icon name="upload" size={15} /> {busy && !confirming ? 'Uploading…' : stored ? 'Replace' : 'Upload'}
          </button>
          {stored && (
            <button type="button" className="button button-sm button-ghost" disabled={disabled} onClick={() => setConfirming(true)}>
              <Icon name="trash" size={15} /> Remove
            </button>
          )}
        </div>
      </div>
      {error && <p className="field-error" role="alert">{error}</p>}
      <ConfirmDialog
        open={confirming}
        title="Remove stored header file?"
        message="Enquiry mappings using this template will need a new file before they can send messages."
        confirmLabel="Remove file"
        busy={busy}
        onCancel={() => { if (!busy) setConfirming(false) }}
        onConfirm={async () => {
          await onChange(null)
          setConfirming(false)
        }}
      />
    </section>
  )
}

function Readiness({ missing, isActive }) {
  const state = missing.length ? 'Incomplete' : isActive ? 'Ready to send' : 'Ready · disabled'

  return (
    <div className={`api-readiness${missing.length ? ' is-incomplete' : ''}`} role="status">
      <Icon name={missing.length ? 'alertCircle' : 'checkCircle'} size={18} />
      <div>
        <strong>{state}</strong>
        {!!missing.length && <ul>{missing.map((item) => <li key={item}>{item}</li>)}</ul>}
      </div>
    </div>
  )
}

export default function EnquiryTemplateMappingTab({ options, mappings, loading, busy, error, onSave, onDelete, onMediaChange }) {
  const [form, setForm] = useState(emptyForm)
  const [editingId, setEditingId] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [mediaBusy, setMediaBusy] = useState(false)
  const [mediaError, setMediaError] = useState('')
  const enquiryType = useRef(null)
  const templates = options.templates || []
  const senders = options.senders || []
  const selectedTemplate = templates.find((template) => String(template.id) === form.message_template_id)
  const variables = templateVariables(selectedTemplate)
  const headerType = (selectedTemplate?.header_type || '').toLowerCase()
  const mediaType = Object.hasOwn(mediaTypes, headerType) ? headerType : null
  const unsupportedHeader = selectedTemplate && !['', 'none', 'text', 'image', 'video', 'document'].includes(headerType)
  const missing = []
  if (!form.enquiry_type) missing.push('Enter an enquiry type.')
  if (!selectedTemplate) missing.push('Choose an approved template.')
  if (!senders.some((sender) => String(sender.id) === form.whatsapp_config_id)) missing.push('Choose a connected sender.')
  if (unsupportedHeader) missing.push('Choose a template with a supported header type.')
  for (const variable of variables) {
    if (!form.variable_map[variable.key]?.trim()) missing.push(`Map ${variableLocation(variable).toLowerCase()} variable {{${variable.name}}}.`)
  }
  if (mediaType && !selectedTemplate.header_media_stored) {
    const article = mediaType === 'image' ? 'an' : 'a'
    missing.push(`Upload ${article} ${mediaType} header file.`)
  }

  const reset = () => {
    setForm(emptyForm)
    setEditingId(null)
    setMediaError('')
  }

  const startEdit = (mapping) => {
    const templateId = mapping.template?.id ?? mapping.message_template_id
    const template = templates.find((item) => item.id === templateId) || mapping.template
    setEditingId(mapping.id)
    setForm({
      enquiry_type: mapping.enquiry_type,
      message_template_id: String(templateId ?? ''),
      whatsapp_config_id: String(mapping.whatsapp_config_id ?? ''),
      template_language: mapping.template_language || '',
      variable_map: mapping.mapped_fields || variableMapForEditing(mapping.variable_map, template),
      is_active: mapping.is_active,
    })
    setMediaError('')
    enquiryType.current?.focus()
  }

  const changeTemplate = (id) => {
    const template = templates.find((item) => String(item.id) === id)
    setForm({ ...form, message_template_id: id, template_language: template?.language || '', variable_map: {} })
    setMediaError('')
  }

  const submit = async (event) => {
    event.preventDefault()
    if (busy || mediaBusy || loading) return
    const entries = variables.map(({ key }) => [key, form.variable_map[key]?.trim() || null])
    const saved = await onSave({
      enquiry_type: form.enquiry_type.trim(),
      message_template_id: Number(form.message_template_id),
      whatsapp_config_id: Number(form.whatsapp_config_id),
      template_language: form.template_language.trim() || undefined,
      variable_map: entries.length ? Object.fromEntries(entries) : [],
      is_active: form.is_active,
    }, editingId)
    if (saved) reset()
  }

  const changeMedia = async (file) => {
    setMediaBusy(true)
    setMediaError('')
    try {
      await onMediaChange(selectedTemplate.id, file)
    } catch (err) {
      setMediaError(errorMessage(err, 'Unable to update the header file.'))
    } finally {
      setMediaBusy(false)
    }
  }

  return (
    <div className="settings-panel-stack">
      {error && <div className="alert alert-error" role="alert">{error}</div>}
      {!loading && (!templates.length || !senders.length) && (
        <div className="alert alert-warning">An approved WhatsApp template and a connected sender are required.</div>
      )}
      <form onSubmit={submit} className="api-config-card" aria-labelledby="mapping-form-heading">
        <div className="api-subheading">
          <h3 id="mapping-form-heading">{editingId ? 'Edit mapping' : 'New template mapping'}</h3>
        </div>
        <div className="api-mapping-layout">
          <div className="api-mapping-fields">
            <div className="api-key-grid">
              <div className="field">
                <label className="field-label" htmlFor="mapping-type">Enquiry type</label>
                <input className="input" id="mapping-type" ref={enquiryType} value={form.enquiry_type} maxLength={100} pattern="[a-z0-9_\u002d]+" placeholder="admission" required onChange={(event) => setForm({ ...form, enquiry_type: event.target.value.toLowerCase() })} />
              </div>
              <div className="field">
                <label className="field-label" htmlFor="mapping-template">Approved template</label>
                <select className="select" id="mapping-template" value={form.message_template_id} disabled={mediaBusy} required onChange={(event) => changeTemplate(event.target.value)}>
                  <option value="">Choose a template</option>
                  {templates.map((template) => <option key={template.id} value={template.id}>{template.name} ({template.language})</option>)}
                </select>
              </div>
              <div className="field">
                <label className="field-label" htmlFor="mapping-sender">Sender number</label>
                <select className="select" id="mapping-sender" value={form.whatsapp_config_id} required onChange={(event) => setForm({ ...form, whatsapp_config_id: event.target.value })}>
                  <option value="">Choose a connected number</option>
                  {senders.map((sender) => <option key={sender.id} value={sender.id}>{sender.label}</option>)}
                </select>
              </div>
            </div>
            {!!variables.length && (
              <fieldset className="api-variable-fields">
                <legend>API request fields</legend>
                <p className="field-hint" id="mapping-variable-help">Map each text placeholder to an incoming request field, such as <code>name</code> or <code>variables.campus</code>. These values come from the API request; template media is uploaded separately and never sent by the external app.</p>
                <div className="api-variable-grid">
                  {variables.map((variable, index) => (
                    <label className="api-variable-row" key={variable.key} htmlFor={`mapping-variable-${index}`}>
                      <span><small>{variableLocation(variable)}</small><code>{`{{${variable.name}}}`}</code></span>
                      <span className="api-variable-arrow"><Icon name="arrowRight" size={15} /></span>
                      <input
                        className="input"
                        id={`mapping-variable-${index}`}
                        aria-label={`${variableLocation(variable)} {{${variable.name}}} request field`}
                        aria-describedby="mapping-variable-help"
                        autoComplete="off"
                        spellCheck={false}
                        maxLength={64}
                        pattern="(?:variables\.)?[a-zA-Z_][a-zA-Z0-9_]*"
                        placeholder="Request field name"
                        value={form.variable_map[variable.key] || ''}
                        onChange={(event) => setForm({ ...form, variable_map: { ...form.variable_map, [variable.key]: event.target.value } })}
                      />
                    </label>
                  ))}
                </div>
              </fieldset>
            )}
            {mediaType && <MediaFields key={selectedTemplate.id} template={selectedTemplate} type={mediaType} busy={mediaBusy} disabled={busy || mediaBusy} error={mediaError} onChange={changeMedia} />}
          </div>
          {selectedTemplate && <MappingPreview template={selectedTemplate} variables={variables} form={form} />}
        </div>
        <Readiness missing={missing} isActive={form.is_active} />
        <div className="api-config-footer">
          <label className="checkbox-label"><input type="checkbox" checked={form.is_active} onChange={(event) => setForm({ ...form, is_active: event.target.checked })} /> Active mapping</label>
          <div className="api-row-actions settings-actions">
            {editingId && <button type="button" className="button button-ghost" disabled={mediaBusy} onClick={reset}>Cancel</button>}
            <button type="submit" className="button button-primary" disabled={busy || mediaBusy || loading || !templates.length || !senders.length}>
              <Icon name={editingId ? 'check' : 'plus'} size={16} /> {editingId ? 'Update mapping' : 'Add mapping'}
            </button>
          </div>
        </div>
      </form>
      {loading && !mappings.length && (
        <div className="loading-state loading-state--purple loading-state--compact" role="status" aria-label="Loading template mappings">
          <span className="loading-state__ring"><Icon name="document" /></span>
          <span className="loading-state__title">Loading Template Mappings</span>
        </div>
      )}
      {!loading && !mappings.length && !error && <p className="api-list-empty muted">No mappings for this application yet.</p>}
      {!!mappings.length && (
        <div className="table-wrap api-records" role="region" aria-label="Template mappings" tabIndex={0}>
          <table className="data-table">
            <thead><tr><th>Enquiry type</th><th>Template</th><th>Sender</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
              {mappings.map((mapping) => (
                <tr key={mapping.id} className={editingId === mapping.id ? 'is-selected' : undefined}>
                  <td className="wrap-cell"><code>{mapping.enquiry_type}</code></td>
                  <td className="wrap-cell"><strong>{mapping.template_name}</strong><small className="api-table-secondary">{mapping.template_language}</small></td>
                  <td>{mapping.sender?.phone_number_id || '—'}</td>
                  <td>
                    <span className={`api-status ${mapping.is_active ? 'api-status-active' : 'api-status-disabled'}`}>{mapping.is_active ? 'Active' : 'Disabled'}</span>
                    {typeof mapping.ready === 'boolean' && <small className={`api-table-secondary${mapping.ready ? '' : ' api-text-warning'}`}>{mapping.ready ? 'Ready' : 'Needs setup'}</small>}
                  </td>
                  <td>
                    <div className="settings-actions api-row-actions">
                      <button type="button" className="button button-sm button-secondary" disabled={busy || mediaBusy} onClick={() => startEdit(mapping)}><Icon name="edit" size={14} /> Edit</button>
                      <button type="button" className="button button-sm button-ghost" disabled={busy || mediaBusy || loading} onClick={() => onSave({ is_active: !mapping.is_active }, mapping.id)}>
                        {mapping.is_active ? 'Disable' : 'Enable'}
                      </button>
                      <button type="button" className="button button-sm button-ghost" disabled={busy || mediaBusy} onClick={() => setRemoving(mapping)} aria-label={`Delete ${mapping.enquiry_type} mapping`}><Icon name="trash" size={15} /></button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <ConfirmDialog
        open={Boolean(removing)}
        title="Delete mapping?"
        message={removing?.enquiry_type}
        confirmLabel="Delete mapping"
        busy={busy}
        onCancel={() => { if (!busy) setRemoving(null) }}
        onConfirm={async () => {
          if (await onDelete(removing) && removing.id === editingId) reset()
          setRemoving(null)
        }}
      />
    </div>
  )
}
