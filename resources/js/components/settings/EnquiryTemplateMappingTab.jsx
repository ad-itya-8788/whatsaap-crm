import { useRef, useState } from 'react'
import ConfirmDialog from '../common/ConfirmDialog.jsx'
import Icon from '../common/Icon.jsx'
import TemplatePreview from '../templates/TemplatePreview.jsx'
import { errorMessage, renderTemplate } from '../../lib/utils.js'

const emptyForm = {
  enquiry_type: '',
  message_template_id: '',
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
  enquiry_type: 'general_enquiry',
  phone: '+919876543210',
  name: 'Avery Sharma',
  first_name: 'Avery',
  last_name: 'Sharma',
  branch: 'Downtown',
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

function MappingPreview({ template, variables, form, loading }) {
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
    <aside className="api-mapping-panel api-mapping-preview" aria-labelledby="mapping-preview-title">
      <PanelHeading icon="whatsapp" id="mapping-preview-title" title="Template Preview"
        description="Live preview of the selected WhatsApp template." />
      {template ? <TemplatePreview
        key={template.id}
        template={template}
        showChrome={false}
        showTimestamp
        values={{}}
        headerText={renderTemplate(template.header_content, header)}
        body={renderTemplate(template.body_text, body)}
        mediaUrl={template.header_media_stored ? template.header_media_preview_url || '' : ''}
        mediaName={template.header_media_stored ? template.header_media_filename || '' : ''}
      /> : loading ? <div className="api-mapping-skeleton" role="status" aria-label="Loading preview"><span /><span /><span /></div>
        : <div className="api-mapping-preview-empty">Select an approved template to preview the message.</div>}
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

function PanelHeading({ icon, id, title, description }) {
  return <div className="api-mapping-heading">
    <span className="api-control-icon"><Icon name={icon} size={20} /></span>
    <div><h3 id={id}>{title}</h3><p>{description}</p></div>
  </div>
}

function LanguageLabel({ value }) {
  let label = value || 'Unknown'
  if (value) {
    try {
      label = new Intl.DisplayNames(['en'], { type: 'language' }).of(value.replaceAll('_', '-')) || value
    } catch {
      // Gair standard language code ko jaisa hai waisa dikhata hai.
    }
  }
  return <span className="api-mapping-language" title={value}>{label}</span>
}

function Readiness({ missing, isActive }) {
  return (
    <div className={'api-mapping-readiness' + (missing.length ? ' is-incomplete' : '')} role="status">
      <Icon name={missing.length ? 'alertCircle' : 'checkCircle'} size={17} />
      <span>{missing[0] || (isActive ? 'Ready to send' : 'Inactive mapping')}</span>
    </div>
  )
}

export default function EnquiryTemplateMappingTab({
  applicationSelector, options, mappings, loading, busy, error, onSave, onDelete, onMediaChange,
}) {
  const [form, setForm] = useState(emptyForm)
  const [editingId, setEditingId] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [search, setSearch] = useState('')
  const [saving, setSaving] = useState(false)
  const savingRef = useRef(false)
  const [mediaBusy, setMediaBusy] = useState(false)
  const [mediaError, setMediaError] = useState('')
  const enquiryType = useRef(null)
  const templates = options.templates || []
  const senderAvailable = options.sender_available === true
  const query = search.trim().toLowerCase()
  const visibleMappings = mappings.filter((mapping) => [mapping.enquiry_type, mapping.template_name]
    .some((value) => value?.toLowerCase().includes(query)))
  const selectedTemplate = templates.find((template) => String(template.id) === form.message_template_id)
  const variables = templateVariables(selectedTemplate)
  const headerType = (selectedTemplate?.header_type || '').toLowerCase()
  const mediaType = Object.hasOwn(mediaTypes, headerType) ? headerType : null
  const unsupportedHeader = selectedTemplate && !['', 'none', 'text', 'image', 'video', 'document'].includes(headerType)
  const missing = []
  if (!form.enquiry_type) missing.push('Enter an enquiry type.')
  if (!selectedTemplate) missing.push('Choose an approved template.')
  if (!senderAvailable) missing.push('Connect WhatsApp in Settings.')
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
    if (savingRef.current || busy || mediaBusy || loading || !senderAvailable || !selectedTemplate) return
    const entries = variables.map(({ key }) => [key, form.variable_map[key]?.trim() || null])
    savingRef.current = true
    setSaving(true)
    try {
      const saved = await onSave({
        enquiry_type: form.enquiry_type.trim(),
        message_template_id: Number(form.message_template_id),
        template_language: form.template_language.trim() || undefined,
        variable_map: entries.length ? Object.fromEntries(entries) : [],
        is_active: form.is_active,
      }, editingId)
      if (saved) reset()
    } finally {
      savingRef.current = false
      setSaving(false)
    }
  }

  const changeMedia = async (file) => {
    setMediaError('')
    if (file && mediaType === 'image') {
      if (file.type ? !['image/jpeg', 'image/png'].includes(file.type) : !/\.(jpe?g|png)$/i.test(file.name)) {
        setMediaError('Choose a JPEG or PNG image for this template.')
        return
      }
      if (file.size > 5 * 1024 * 1024) {
        setMediaError('Choose an image that is 5 MB or smaller.')
        return
      }
    }
    setMediaBusy(true)
    try {
      await onMediaChange(selectedTemplate.id, file)
    } catch (err) {
      setMediaError(errorMessage(err, 'Unable to update the header file.'))
    } finally {
      setMediaBusy(false)
    }
  }

  const locked = busy || mediaBusy
  return (
    <div className="api-mapping-section">
      {error && <div className="alert alert-error" role="alert">{error}</div>}
      <div className="api-mapping-layout">
        <form onSubmit={submit} className="api-mapping-panel api-mapping-form" aria-labelledby="mapping-form-heading" aria-busy={saving || loading}>
          <PanelHeading icon={editingId ? 'edit' : 'plus'} id="mapping-form-heading"
            title={editingId ? 'Edit Template Mapping' : 'Add Template Mapping'}
            description="Link an enquiry type to an approved WhatsApp template." />
          {applicationSelector}
          <div className="field">
            <label className="field-label" htmlFor="mapping-type">Enquiry type <span aria-hidden="true">*</span></label>
            <input className="input" id="mapping-type" ref={enquiryType} value={form.enquiry_type} maxLength={100}
              pattern="[a-z0-9_\u002d]+" placeholder="general_enquiry" required disabled={locked}
              onChange={(event) => setForm({ ...form, enquiry_type: event.target.value.toLowerCase() })} />
          </div>
          <div className="field">
            <label className="field-label" htmlFor="mapping-template">Approved template <span aria-hidden="true">*</span></label>
            <select className="select" id="mapping-template" value={form.message_template_id}
              disabled={locked || loading} required onChange={(event) => changeTemplate(event.target.value)}>
              <option value="">{loading ? 'Loading templates...' : 'Choose a template'}</option>
              {templates.map((template) => <option key={template.id} value={template.id}>{template.name} ({template.language})</option>)}
            </select>
            {selectedTemplate && <LanguageLabel value={form.template_language || selectedTemplate.language} />}
            {!loading && !templates.length && <small className="muted">No approved WhatsApp templates available.</small>}
          </div>
          {!!variables.length && (
            <fieldset className="api-variable-fields">
              <legend>API request fields</legend>
              <p className="field-hint" id="mapping-variable-help">Enter a JSON field name such as <code>name</code> or <code>variables.otp</code>. Use letters, numbers, and underscores. Start the name with a letter or underscore.</p>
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
                      disabled={locked}
                      spellCheck={false}
                      maxLength={74}
                      pattern="(?:variables\.)?[a-zA-Z_][a-zA-Z0-9_]*"
                      title="Enter a field name such as name or variables.otp, without quotes or braces."
                      placeholder="Request field name"
                      value={form.variable_map[variable.key] || ''}
                      onChange={(event) => setForm({ ...form, variable_map: { ...form.variable_map, [variable.key]: event.target.value } })}
                      onBlur={(event) => {
                        const field = event.target.value.trim()
                        setForm((current) => ({ ...current, variable_map: { ...current.variable_map, [variable.key]: field } }))
                      }}
                    />
                  </label>
                ))}
              </div>
            </fieldset>
          )}
          {mediaType && <MediaFields key={selectedTemplate.id} template={selectedTemplate} type={mediaType} busy={mediaBusy} disabled={busy || mediaBusy} error={mediaError} onChange={changeMedia} />}
          <div className="api-mapping-footer">
            {!loading && <Readiness missing={missing} isActive={form.is_active} />}
            <label className="api-mapping-switch">
              Active mapping
              <input type="checkbox" role="switch" checked={form.is_active} disabled={locked}
                onChange={(event) => setForm({ ...form, is_active: event.target.checked })} />
              <span aria-hidden="true" />
            </label>
          </div>
          <div className="api-mapping-submit">
            {editingId && <button type="button" className="button button-secondary" disabled={locked} onClick={reset}>Cancel</button>}
            <button type="submit" className="button button-primary" disabled={locked || saving || loading || !templates.length || !senderAvailable}>
              <Icon name={saving ? 'refresh' : editingId ? 'check' : 'plus'} className={saving ? 'api-test-spinner' : undefined} size={16} />
              {saving ? 'Saving mapping...' : editingId ? 'Update Mapping' : 'Add Mapping'}
            </button>
          </div>
        </form>
        <MappingPreview template={selectedTemplate} variables={variables} form={form} loading={loading} />
      </div>

      <section className="api-mapping-panel api-mapping-records" aria-labelledby="mapping-records-title" aria-busy={loading}>
        <div className="api-mapping-records-header">
          <PanelHeading icon="layers" id="mapping-records-title" title="Existing Mappings"
            description="Template mappings for the selected application." />
          <label className="api-mapping-search">
            <Icon name="search" size={16} />
            <input className="input" type="search" aria-label="Search mappings" placeholder="Search by enquiry type or template..."
              value={search} onChange={(event) => setSearch(event.target.value)} />
          </label>
        </div>
        {loading && !mappings.length ? <div className="api-mapping-skeleton" role="status" aria-label="Loading template mappings"><span /><span /><span /></div>
          : visibleMappings.length ? (
            <div className="table-wrap api-records" role="region" aria-label="Template mappings" tabIndex={0}>
              <table className="data-table">
                <thead><tr><th scope="col">Enquiry Type</th><th scope="col">Template</th><th scope="col">Language</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                  {visibleMappings.map((mapping) => (
                    <tr key={mapping.id} className={editingId === mapping.id ? 'is-selected' : undefined}>
                      <td className="wrap-cell" data-label="Enquiry type"><code className="api-mapping-type">{mapping.enquiry_type}</code></td>
                      <td className="wrap-cell" data-label="Template">{mapping.template_name}</td>
                      <td data-label="Language"><LanguageLabel value={mapping.template_language} /></td>
                      <td data-label="Status">
                        <button type="button" className={'api-status api-mapping-status ' + (mapping.is_active ? 'api-status-active' : 'api-status-disabled')}
                          role="switch" aria-checked={mapping.is_active} aria-label={mapping.enquiry_type + ' active status'} disabled={locked || loading}
                          onClick={async () => {
                            const isActive = !mapping.is_active
                            if (await onSave({ is_active: isActive }, mapping.id) && editingId === mapping.id) {
                              setForm((current) => ({ ...current, is_active: isActive }))
                            }
                          }}>
                          <span aria-hidden="true" />{mapping.is_active ? 'Active' : 'Inactive'}
                        </button>
                        {!mapping.ready && <small className="api-table-secondary api-text-warning">Needs setup</small>}
                      </td>
                      <td data-label="Actions">
                        <div className="api-mapping-row-actions">
                          <button type="button" className="button button-sm button-secondary" disabled={locked || loading}
                            title="Edit mapping" aria-label={'Edit ' + mapping.enquiry_type + ' mapping'} onClick={() => startEdit(mapping)}><Icon name="edit" size={15} /></button>
                          <button type="button" className="button button-sm button-secondary api-mapping-delete" disabled={locked || loading}
                            title="Delete mapping" aria-label={'Delete ' + mapping.enquiry_type + ' mapping'} onClick={() => setRemoving(mapping)}><Icon name="trash" size={15} /></button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : !error && <p className="api-list-empty muted">{query ? 'No mappings match your search.' : 'No mappings for this application yet.'}</p>}
      </section>
      <ConfirmDialog
        open={Boolean(removing)}
        title="Delete mapping?"
        message={removing ? 'Delete the ' + removing.enquiry_type + ' mapping from this application?' : ''}
        confirmLabel="Delete mapping"
        busy={busy}
        onCancel={() => { if (!busy) setRemoving(null) }}
        onConfirm={async () => {
          if (await onDelete(removing)) {
            if (removing.id === editingId) reset()
            setRemoving(null)
          }
        }}
      />
    </div>
  )
}
