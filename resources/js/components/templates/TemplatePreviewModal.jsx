import { useEffect, useState } from 'react'
import Icon from '../common/Icon.jsx'
import TemplatePreview, { previewButtons, previewValues } from './TemplatePreview.jsx'
import { errorMessage, formatDate, formatTime, placeholders, relativeTime } from '../../lib/utils.js'
import { templateMediaAccept, templateMediaType } from '../../lib/whatsappPayloads.js'

function categoryTone(category) {
  const value = String(category || '').toUpperCase()
  if (value === 'UTILITY') return 'blue'
  if (value === 'MARKETING') return 'purple'
  if (value === 'AUTHENTICATION') return 'orange'
  return 'neutral'
}

function HeaderMediaForm({ template, type, disabled, onSave }) {
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [saved, setSaved] = useState(false)
  const fileId = `template-media-file-${template.id}`
  const urlId = `template-media-url-${template.id}`

  const submit = async (event) => {
    event.preventDefault()
    if (disabled || saving) return
    const form = event.currentTarget
    const fields = new FormData(form)
    const file = fields.get('file')
    const hasFile = Boolean(file?.name)
    const url = String(fields.get('url') || '').trim()
    setError('')
    setSaved(false)
    if (hasFile === Boolean(url)) {
      setError('Choose one file or enter one public HTTPS URL.')
      return
    }
    if (url && !url.toLowerCase().startsWith('https://')) {
      setError('Enter a public HTTPS URL for the media file.')
      return
    }
    let payload = { url }
    if (hasFile) {
      payload = new FormData()
      payload.append('file', file)
    }
    setSaving(true)
    try {
      await onSave(template, payload)
      form.reset()
      setSaved(true)
    } catch (requestError) {
      setError(errorMessage(requestError, 'Unable to save header media.'))
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="template-detail-row">
      <span className="template-detail-label">Media for sending</span>
      <form className="template-detail-value template-preview-upload" onSubmit={submit}>
        <p>
          {template.header_media_configured
            ? `Saved header: ${template.header_media_filename || (template.header_media_url ? 'public HTTPS URL' : 'uploaded media')}. This header is used for messages and broadcasts.`
            : 'Save a reusable header for messages and broadcasts. WhatsApp can use the Meta sample when it is available as a public media file.'}
        </p>
        {error && <span role="alert">{error}</span>}
        {saved && <span role="status">Header media saved.</span>}
        <label htmlFor={fileId}>{type.charAt(0) + type.slice(1).toLowerCase()} file</label>
        <input id={fileId} className="input" name="file" type="file" accept={templateMediaAccept[type]} disabled={saving || disabled} />
        <label htmlFor={urlId}>Or public HTTPS URL</label>
        <input id={urlId} className="input" name="url" type="url" placeholder="https://" disabled={saving || disabled} />
        <button type="submit" className="button button-sm button-secondary" disabled={saving || disabled}>
          {saving ? 'Saving…' : 'Save header media'}
        </button>
      </form>
    </div>
  )
}

export default function TemplatePreviewModal({
  template,
  statusLabel,
  statusTone,
  permissions,
  busy,
  templates = [],
  activeId,
  onSelect,
  businessName,
  businessLogo,
  onClose,
  onSend,
  onRevision,
  onSubmit,
  onEdit,
  onDelete,
  actionError,
  detailsLoading,
  onUploadPreview,
  onSaveHeaderMedia,
}) {
  useEffect(() => {
    const onKeyDown = (event) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [onClose])

  useEffect(() => {
    if (!template || typeof window.matchMedia !== 'function') return undefined

    const media = window.matchMedia('(max-width: 1100px)')
    const previousOverflow = document.body.style.overflow
    const sync = () => {
      document.body.style.overflow = media.matches ? 'hidden' : previousOverflow
    }
    sync()
    media.addEventListener?.('change', sync)
    return () => {
      media.removeEventListener?.('change', sync)
      document.body.style.overflow = previousOverflow
    }
  }, [template])

  if (!template) return null

  const status = String(template.approval_status || template.status || 'PENDING').toUpperCase()
  const approved = status === 'APPROVED'
  const remoteManaged = Boolean(template?.meta_template_id) || !['DRAFT', 'REJECTED', 'DISAPPROVED'].includes(status)
  const isBusy = Boolean(busy)
  const headerType = String(template.header_type || '').toUpperCase()
  const mediaType = templateMediaType(template)
  const headerDetail = headerType === 'TEXT'
    ? template.header_content || '—'
    : headerType
      ? `${headerType}${template.header_preview_url || template.header_media_url ? ' · preview available' : ''}`
      : '—'
  const sampleValues = previewValues(template.sample_values)
  const headerSamples = previewValues(template.sample_values?._header ?? template.sample_values)
  const variableSamples = [
    ...placeholders(template.header_content).map((key) => ({ key, area: 'Header', value: headerSamples[key] })),
    ...placeholders(template.body_text).map((key) => ({ key, area: 'Body', value: sampleValues[key] })),
  ]
  const buttons = previewButtons(template.buttons)
  const rejected = status === 'REJECTED' || status === 'DISAPPROVED'
  const categoryLabel = String(template.category || 'UTILITY').toUpperCase()
  const updatedAt = template.updated_at || template.last_synced_at
  const updatedLabel = relativeTime(updatedAt) && formatDate(updatedAt)
    ? `${relativeTime(updatedAt)} · ${formatDate(updatedAt)}`
    : relativeTime(updatedAt) || formatDate(updatedAt) || '—'
  const previewOptions = templates.length ? templates : [template]
  const selectedId = String(activeId ?? template.id ?? '')

  return (
    <>
      <div className="template-preview-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }} />
      <aside className="template-preview-drawer" role="dialog" aria-modal="false" aria-labelledby="template-preview-title">
        <header className="template-preview-modal-head">
          <div className="template-preview-modal-title">
            <span className="template-preview-heading-icon"><Icon name="eye" size={18} /></span>
            <div>
              <h2 id="template-preview-title">Template Preview</h2>
              <p className="template-preview-modal-sub">{template.name}</p>
            </div>
            <span className={`badge badge-${statusTone}`}>{statusLabel}</span>
          </div>
          <button type="button" className="icon-button" onClick={onClose} aria-label="Close preview" title="Close preview"><Icon name="close" size={18} /></button>
        </header>

        <div className="template-preview-selectbar">
          <label className="visually-hidden" htmlFor="template-preview-select">Choose template</label>
          <select
            id="template-preview-select"
            className="select"
            value={selectedId}
            onChange={(event) => {
              const next = previewOptions.find((item) => String(item.id) === event.target.value)
              if (next) onSelect?.(next)
            }}
          >
            {!previewOptions.some((item) => String(item.id) === selectedId) && (
              <option value={selectedId}>{template.name}</option>
            )}
            {previewOptions.map((item) => (
              <option value={String(item.id)} key={item.id}>{item.name || `Template ${item.id}`}</option>
            ))}
          </select>
        </div>

        <div className="template-preview-modal-body">
          {actionError && <p className="alert alert-error" role="alert">{actionError}</p>}
          {detailsLoading && <p role="status">Loading full template details?</p>}
          <div className="template-preview-modal-visual">
            <TemplatePreview
              template={template}
              showChrome={false}
              phone
              businessName={businessName || 'Aayojan AI Ping'}
              businessLogo={businessLogo || ''}
              timestamp={formatTime(new Date())}
            />
          </div>
          <div className="template-preview-modal-details">
            <h3 className="template-details-title">Template details</h3>
            <div className="template-detail-row">
              <span className="template-detail-label">Template name</span>
              <span className="template-detail-value">{template.name || '—'}</span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Category</span>
              <span className="template-detail-value"><span className={`badge badge-category badge-category-${categoryTone(categoryLabel)}`}>{categoryLabel}</span></span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Language</span>
              <span className="template-detail-value">{template.language || 'en_US'}</span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Approval status</span>
              <span className="template-detail-value"><span className={`badge badge-${statusTone}`}>{statusLabel}</span></span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Last updated</span>
              <span className="template-detail-value">{updatedLabel}</span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Header</span>
              <span className="template-detail-value">{headerDetail}</span>
            </div>
            {approved && mediaType && permissions.update && (
              <HeaderMediaForm key={template.id} template={template} type={mediaType} onSave={onSaveHeaderMedia} disabled={isBusy || detailsLoading} />
            )}
            {!approved && headerType === 'IMAGE' && permissions.update && (
              <div className="template-detail-row">
                <label className="template-detail-label" htmlFor={`template-preview-upload-${template.id}`}>Image preview</label>
                <div className="template-detail-value template-preview-upload">
                  {!template.header_preview_url && (
                    <p>Meta does not provide the original image here. Upload it once to save a preview.</p>
                  )}
                  <input
                    id={`template-preview-upload-${template.id}`}
                    className="input"
                    type="file"
                    accept="image/jpeg,image/png"
                    disabled={isBusy || detailsLoading}
                    onChange={(event) => {
                      const file = event.target.files?.[0]
                      event.target.value = ''
                      if (file) onUploadPreview(template, file)
                    }}
                  />
                  {busy === `preview-${template.id}` && <span>Saving preview...</span>}
                </div>
              </div>
            )}
            <div className="template-detail-row">
              <span className="template-detail-label">Body</span>
              <span className="template-detail-value">{template.body_text || '—'}</span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Footer</span>
              <span className="template-detail-value">{template.footer_text || '—'}</span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Buttons</span>
              <span className="template-detail-value template-detail-chips">
                {buttons.length
                  ? buttons.map((button, index) => (
                    <span className="template-detail-chip" key={`${button.type}-${index}`}>
                      {button.type}{button.detail ? `: ${button.detail}` : ''} · {button.label || '—'}
                    </span>
                  ))
                  : '—'}
              </span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Variables</span>
              <span className="template-detail-value template-detail-chips">
                {variableSamples.length
                  ? variableSamples.map(({ key, area }) => (
                    <span className="template-detail-chip" key={`${area}-${key}`}>{`${area} {{${key}}}`}</span>
                  ))
                  : '—'}
              </span>
            </div>
            <div className="template-detail-row">
              <span className="template-detail-label">Sample values (preview data)</span>
              <span className="template-detail-value template-detail-chips">
                {variableSamples.length
                  ? variableSamples.map(({ key, area, value }) => (
                    <span className="template-detail-chip" key={`${area}-${key}`}>
                      {`${area} {{${key}}}`}: {value == null || value === '' ? '?' : String(value)}
                    </span>
                  ))
                  : 'No sample values'}
              </span>
            </div>
            {rejected && template.rejection_reason && (
              <div className="template-preview-reason"><Icon name="alert" size={16} /> <span>{template.rejection_reason}</span></div>
            )}
          </div>
        </div>

        <footer className="template-preview-modal-actions">
          <button type="button" className="button button-sm button-secondary" onClick={onClose}>Close</button>
          {approved && permissions.send && (
            <button
              type="button"
              className={`button button-sm button-secondary${busy === `send-${template.id}` ? ' button-loading' : ''}`}
              onClick={() => onSend(template)}
              disabled={busy === `send-${template.id}`}
            >
              <Icon name="send" size={14} /> {busy === `send-${template.id}` ? 'Sending...' : 'Send'}
            </button>
          )}
          {remoteManaged && permissions.create && (
            <button type="button" className="button button-sm button-secondary" onClick={() => onRevision(template)} disabled={isBusy}>
              <Icon name="copy" size={14} /> Create revision
            </button>
          )}
          {!remoteManaged && (
            <>
              {permissions.manage && <button
                type="button"
                className={`button button-sm button-secondary${busy === `submit-${template.id}` ? ' button-loading' : ''}`}
                onClick={() => onSubmit(template)}
                disabled={isBusy}
              >
                {busy === `submit-${template.id}` ? 'Submitting...' : 'Submit to Meta'}
              </button>}
              {permissions.update && <button type="button" className="button button-sm button-ghost" onClick={() => onEdit(template)} disabled={isBusy}>
                <Icon name="edit" size={14} /> Edit
              </button>}
            </>
          )}
          {permissions.delete && !remoteManaged && (
            <button
              type="button"
              className={`button button-sm button-ghost is-danger${busy === `delete-${template.id}` ? ' button-loading' : ''}`}
              onClick={() => onDelete(template)}
              disabled={isBusy}
            >
              <Icon name="trash" size={14} /> {busy === `delete-${template.id}` ? 'Deleting...' : 'Delete'}
            </button>
          )}
        </footer>
      </aside>
    </>
  )
}
