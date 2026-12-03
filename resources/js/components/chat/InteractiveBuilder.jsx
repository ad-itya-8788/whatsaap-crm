import { useEffect, useState } from 'react'
import Icon from '../common/Icon.jsx'
import { blankButtonsPayload, blankListPayload } from '../../lib/whatsappPayloads.js'
import InteractivePreview from './InteractivePreview.jsx'

function nextId(prefix, items) {
  const ids = new Set(items.map((item) => item.id))
  let index = 1
  while (ids.has(`${prefix}_${index}`)) index++
  return `${prefix}_${index}`
}

function withGeneratedIds(payload) {
  const assignIds = (items, prefix, maxLength, usedIds = new Set()) => items.map((item, index) => {
    let id = String(item?.id || '').trim()
    if (!id || id.length > maxLength || usedIds.has(id)) {
      let suffix = index + 1
      do {
        id = `${prefix}_${suffix++}`
      } while (usedIds.has(id))
    }
    usedIds.add(id)
    return { ...item, id }
  })

  if (payload.kind === 'list') {
    const usedIds = new Set()
    return {
      ...payload,
      sections: (payload.sections || []).map((section) => ({
        ...section,
        rows: assignIds(section.rows || [], 'row', 200, usedIds),
      })),
    }
  }

  return { ...payload, buttons: assignIds(payload.buttons || [], 'option', 20) }
}

function validationError(payload) {
  if (!String(payload.body || '').trim()) return 'Write the message customers will see.'

  if (payload.kind === 'buttons') {
    const missingChoice = payload.buttons?.findIndex((button) => !String(button.title || '').trim()) ?? -1
    if (missingChoice !== -1) return `Add a label for choice ${missingChoice + 1}.`
  } else {
    if (!String(payload.button_label || '').trim()) return 'Add a label for the list button.'
    const rows = payload.sections?.flatMap((section) => section.rows || []) || []
    if (rows.length > 10) return 'A list can have up to 10 choices total.'
    const missingChoice = rows.findIndex((row) => !String(row.title || '').trim())
    if (missingChoice !== -1) return `Add a label for list choice ${missingChoice + 1}.`
  }

  return ''
}

export default function InteractiveBuilder({
  open,
  initialPayload = null,
  onClose,
  onSend,
  onSave,
  sending = false,
  actionLabel = 'Send interactive message',
}) {
  const [payload, setPayload] = useState(() => withGeneratedIds(initialPayload ? { ...initialPayload } : blankButtonsPayload()))
  const [formError, setFormError] = useState('')
  const [advancedOpen, setAdvancedOpen] = useState(false)

  useEffect(() => {
    if (open) {
      setPayload(withGeneratedIds(initialPayload ? { ...initialPayload } : blankButtonsPayload()))
      setFormError('')
      setAdvancedOpen(Boolean(initialPayload?.header || initialPayload?.footer))
    }
  }, [open, initialPayload])
  useEffect(() => {
    if (!open || sending) return
    const closeOnEscape = (event) => { if (event.key === 'Escape') onClose() }
    window.addEventListener('keydown', closeOnEscape)
    return () => window.removeEventListener('keydown', closeOnEscape)
  }, [open, onClose, sending])

  if (!open) return null

  const update = (field, value) => {
    setFormError('')
    setPayload((current) => ({ ...current, [field]: value }))
  }
  const switchKind = (kind) => {
    setFormError('')
    setPayload((current) => withGeneratedIds({
      ...(kind === 'list' ? blankListPayload() : blankButtonsPayload()),
      body: current.body || '',
      header: current.header || '',
      footer: current.footer || '',
    }))
  }
  const updateButton = (index, field, value) => {
    setFormError('')
    setPayload((current) => ({
      ...current,
      buttons: current.buttons.map((button, position) => position === index ? { ...button, [field]: value } : button),
    }))
  }
  const updateSection = (index, field, value) => {
    setFormError('')
    setPayload((current) => ({
      ...current,
      sections: current.sections.map((section, position) => position === index ? { ...section, [field]: value } : section),
    }))
  }
  const updateRow = (sectionIndex, rowIndex, field, value) => {
    setFormError('')
    setPayload((current) => ({
      ...current,
      sections: current.sections.map((section, position) => position === sectionIndex
        ? { ...section, rows: section.rows.map((row, rowPosition) => rowPosition === rowIndex ? { ...row, [field]: value } : row) }
        : section),
    }))
  }
  const runAction = (action) => {
    const error = validationError(payload)
    if (error) {
      setFormError(error)
      return
    }
    setFormError('')
    action(withGeneratedIds(payload))
  }

  const rows = payload.sections?.flatMap((section) => section.rows) || []

  return (
    <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !sending) onClose() }}>
      <div className="template-picker-dialog interactive-builder-dialog" role="dialog" aria-modal="true" aria-labelledby="interactive-builder-title">
        <div className="dash-failed-head">
          <div>
            <h2 id="interactive-builder-title">Create an interactive message</h2>
            <p>Write your message, add choices, then send. Option IDs are handled automatically.</p>
          </div>
          <button type="button" className="icon-button" onClick={onClose} disabled={sending} aria-label="Close" title="Close"><Icon name="close" size={17} /></button>
        </div>
        <div className="interactive-kind-switch" role="group" aria-label="Interactive type">
          <button type="button" className={`button button-sm interactive-kind-option ${payload.kind === 'buttons' ? 'button-primary' : 'button-secondary'}`} aria-pressed={payload.kind === 'buttons'} disabled={sending} onClick={() => payload.kind !== 'buttons' && switchKind('buttons')}>
            <strong>Buttons</strong><span>Up to 3 choices</span>
          </button>
          <button type="button" className={`button button-sm interactive-kind-option ${payload.kind === 'list' ? 'button-primary' : 'button-secondary'}`} aria-pressed={payload.kind === 'list'} disabled={sending} onClick={() => payload.kind !== 'list' && switchKind('list')}>
            <strong>List</strong><span>Up to 10 choices</span>
          </button>
        </div>
        <div className="interactive-builder-grid">
          <div className="field">
            <label className="field-label" htmlFor="interactive-body">Message text <span className="interactive-required">Required</span></label>
            <textarea id="interactive-body" className="input" rows="3" maxLength="1024" placeholder="Example: How can we help you today?" value={payload.body || ''} onChange={(event) => update('body', event.target.value)} />
            <small className="interactive-field-hint">{String(payload.body || '').length}/1024 characters</small>
          </div>
          {payload.kind === 'buttons' ? (
            <div className="interactive-editor-section">
              <div className="interactive-editor-head">
                <strong>Reply choices <span className="interactive-required">Required</span></strong>
                <button type="button" className="button button-sm button-secondary" onClick={() => update('buttons', [...payload.buttons, { id: nextId('option', payload.buttons), title: '' }])} disabled={sending || payload.buttons.length >= 3}>
                  <Icon name="plus" size={13} /> Add choice
                </button>
              </div>
              <p className="interactive-field-hint">Each choice is a button customers can tap. Labels can be up to 20 characters.</p>
              {payload.buttons.map((button, index) => (
                <div className="interactive-row" key={index}>
                  <label className="visually-hidden" htmlFor={`interactive-button-${index}`}>Choice {index + 1}</label>
                  <input id={`interactive-button-${index}`} className="input" maxLength="20" placeholder={`Choice ${index + 1}, e.g. Pricing`} value={button.title || ''} onChange={(event) => updateButton(index, 'title', event.target.value)} />
                  <button type="button" className="icon-button is-danger" disabled={sending || payload.buttons.length <= 1} onClick={() => update('buttons', payload.buttons.filter((_, position) => position !== index))} aria-label={`Remove choice ${index + 1}`} title={`Remove choice ${index + 1}`}><Icon name="trash" size={14} /></button>
                </div>
              ))}
            </div>
          ) : (
            <div className="interactive-editor-section">
              <div className="field">
                <label className="field-label" htmlFor="interactive-list-button">List button label <span className="interactive-required">Required</span></label>
                <input id="interactive-list-button" className="input" maxLength="20" placeholder="Example: Choose an option" value={payload.button_label || ''} onChange={(event) => update('button_label', event.target.value)} />
              </div>
              <div className="interactive-editor-head">
                <strong>List choices <span className="interactive-required">Required</span></strong>
                <span className="interactive-field-hint">{rows.length}/10</span>
              </div>
              <p className="interactive-field-hint">Customers tap the list button to see these options. Each option needs a title.</p>
              {payload.sections.map((section, sectionIndex) => (
                <div className="interactive-section-editor" key={sectionIndex}>
                  <div className="interactive-editor-head">
                    <strong>Group {sectionIndex + 1} <span className="interactive-field-hint">(optional)</span></strong>
                    <button type="button" className="icon-button is-danger" disabled={sending || payload.sections.length <= 1} onClick={() => update('sections', payload.sections.filter((_, position) => position !== sectionIndex))} aria-label={`Remove group ${sectionIndex + 1}`} title={`Remove group ${sectionIndex + 1}`}><Icon name="trash" size={14} /></button>
                  </div>
                  <div className="field">
                    <label htmlFor={`interactive-section-${sectionIndex}`} className="field-label">Group name (optional)</label>
                    <input id={`interactive-section-${sectionIndex}`} className="input" maxLength="24" placeholder="Example: Services" value={section.title || ''} onChange={(event) => updateSection(sectionIndex, 'title', event.target.value)} />
                  </div>
                  {section.rows.map((row, rowIndex) => (
                    <div className="interactive-row" key={rowIndex}>
                      <input className="input" maxLength="24" placeholder={`Choice ${rowIndex + 1}, e.g. Book an appointment`} aria-label={`Choice ${rowIndex + 1} in group ${sectionIndex + 1}`} value={row.title || ''} onChange={(event) => updateRow(sectionIndex, rowIndex, 'title', event.target.value)} />
                      <input className="input" maxLength="72" placeholder="Short description (optional)" aria-label={`Description for choice ${rowIndex + 1}`} value={row.description || ''} onChange={(event) => updateRow(sectionIndex, rowIndex, 'description', event.target.value)} />
                      <button type="button" className="icon-button is-danger" disabled={sending || section.rows.length <= 1} onClick={() => updateSection(sectionIndex, 'rows', section.rows.filter((_, position) => position !== rowIndex))} aria-label={`Remove choice ${rowIndex + 1}`} title={`Remove choice ${rowIndex + 1}`}><Icon name="trash" size={14} /></button>
                    </div>
                  ))}
                  <button type="button" className="button button-sm button-secondary" disabled={sending || rows.length >= 10} onClick={() => updateSection(sectionIndex, 'rows', [...section.rows, { id: nextId('row', rows), title: '' }])}>
                    <Icon name="plus" size={13} /> Add choice
                  </button>
                </div>
              ))}
              <button type="button" className="button button-sm button-secondary" disabled={sending || rows.length >= 10 || payload.sections.length >= 10} onClick={() => update('sections', [...payload.sections, { title: '', rows: [{ id: nextId('row', rows), title: '' }] }])}>
                <Icon name="plus" size={13} /> Add group
              </button>
            </div>
          )}
          <details className="interactive-advanced" open={advancedOpen} onToggle={(event) => setAdvancedOpen(event.currentTarget.open)}>
            <summary>Optional header and footer</summary>
            <div className="field-grid-two">
              <div className="field">
                <label className="field-label" htmlFor="interactive-header">Header (optional)</label>
                <input id="interactive-header" className="input" maxLength="60" placeholder="Short heading" value={payload.header || ''} onChange={(event) => update('header', event.target.value)} />
              </div>
              <div className="field">
                <label className="field-label" htmlFor="interactive-footer">Footer (optional)</label>
                <input id="interactive-footer" className="input" maxLength="60" placeholder="Small note" value={payload.footer || ''} onChange={(event) => update('footer', event.target.value)} />
              </div>
            </div>
          </details>
          <div>
            <strong className="interactive-preview-label">WhatsApp preview</strong>
            <InteractivePreview payload={payload} />
          </div>
          {formError && <p className="composer-validation" role="alert">{formError}</p>}
          <div className="template-picker-actions">
            <button type="button" className="button button-secondary" onClick={onClose} disabled={sending}>Cancel</button>
            {onSave && <button type="button" className="button button-secondary" onClick={() => runAction(onSave)} disabled={sending}>Save as quick reply</button>}
            <button type="button" className="button button-primary" onClick={() => runAction(onSend)} disabled={sending}>{actionLabel}</button>
          </div>
        </div>
      </div>
    </div>
  )
}
