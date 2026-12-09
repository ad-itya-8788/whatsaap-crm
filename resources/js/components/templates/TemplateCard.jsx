import { useEffect, useRef, useState } from 'react'
import Icon from '../common/Icon.jsx'
import { formatDate, formatTime, relativeTime } from '../../lib/utils.js'
import { templateMediaType } from '../../lib/whatsappPayloads.js'
import TemplatePreview from './TemplatePreview.jsx'

function categoryTone(category) {
  const value = String(category || '').toUpperCase()
  if (value === 'UTILITY') return 'blue'
  if (value === 'MARKETING') return 'purple'
  if (value === 'AUTHENTICATION') return 'orange'
  return 'neutral'
}

export default function TemplateCard({
  template,
  statusLabel,
  statusTone,
  permissions,
  busy,
  isEditing,
  onPreview,
  onSend,
  onRevision,
  onSubmit,
  onEdit,
  onDelete,
}) {
  const [menuOpen, setMenuOpen] = useState(false)
  const menuRef = useRef(null)
  const status = String(template?.approval_status || template?.status || 'PENDING').toUpperCase()
  const approved = status === 'APPROVED'
  const remoteManaged = Boolean(template?.meta_template_id) || !['DRAFT', 'REJECTED', 'DISAPPROVED'].includes(status)
  const mediaType = templateMediaType(template)
  const isBusy = Boolean(busy)
  const category = String(template.category || 'UTILITY').toUpperCase()
  const updatedAt = template.updated_at || template.last_synced_at
  const updatedTitle = formatDate(updatedAt) && formatTime(updatedAt)
    ? `${formatDate(updatedAt)} · ${formatTime(updatedAt)}`
    : ''

  useEffect(() => {
    if (!menuOpen) return undefined

    const onMouseDown = (event) => {
      if (!menuRef.current?.contains(event.target)) setMenuOpen(false)
    }
    const onKeyDown = (event) => {
      if (event.key === 'Escape') setMenuOpen(false)
    }

    document.addEventListener('mousedown', onMouseDown)
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('mousedown', onMouseDown)
      document.removeEventListener('keydown', onKeyDown)
    }
  }, [menuOpen])

  const act = (action) => {
    setMenuOpen(false)
    action()
  }

  return (
    <article className={`template-card${menuOpen ? ' has-open-menu' : ''}${isEditing ? ' is-editing' : ''}`}>
      <header className="template-card-head">
        <div className="template-card-title">
          <div className="template-name-row">
            <span className="template-wa-icon" title="WhatsApp Business template"><Icon name="whatsapp" size={13} /></span>
            <h3 className="template-name" title={template.name}>{template.name}</h3>
          </div>
        </div>
        <div className="template-card-menu-wrap" ref={menuRef}>
          <span className={`badge badge-${statusTone}`}>{statusLabel}</span>
          <button
            type="button"
            className="icon-button icon-button-sm"
            aria-label={`Actions for ${template.name}`} title={`Actions for ${template.name}`}
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={() => setMenuOpen((current) => !current)}
          >
            <Icon name="moreVertical" size={16} />
          </button>
          {menuOpen && (
            <div className="template-card-menu" role="menu">
              <button type="button" role="menuitem" onClick={() => act(() => onPreview(template))}>
                <Icon name="eye" size={14} /> Preview
              </button>
              {permissions.update && approved && mediaType && (
                <button type="button" role="menuitem" onClick={() => act(() => onPreview(template))}>
                  <Icon name="edit" size={14} /> {template.header_media_configured ? 'Change header media' : 'Set up header media'}
                </button>
              )}
              {permissions.create && remoteManaged && (
                <button type="button" role="menuitem" disabled={isBusy} onClick={() => act(() => onRevision(template))}>
                  <Icon name="copy" size={14} /> Create revision
                </button>
              )}
              {!remoteManaged && (
                <>
                  {permissions.manage && <button type="button" role="menuitem" disabled={busy === `submit-${template.id}`} onClick={() => act(() => onSubmit(template))}>
                    <Icon name="send" size={14} /> Submit to Meta
                  </button>}
                  {permissions.update && <button type="button" role="menuitem" disabled={isBusy} onClick={() => act(() => onEdit(template))}>
                    <Icon name="edit" size={14} /> Edit
                  </button>}
                </>
              )}
              {permissions.delete && !remoteManaged && (
                <button
                  type="button"
                  role="menuitem"
                  className="is-danger"
                  disabled={busy === `delete-${template.id}`}
                  onClick={() => act(() => onDelete(template))}
                >
                  <Icon name="trash" size={14} /> Delete
                </button>
              )}
            </div>
          )}
        </div>
      </header>

      <div className="template-card-meta">
        <span className="template-meta-item">
          <span className={`badge badge-category badge-category-${categoryTone(category)}`}>{category}</span>
        </span>
        <span className="template-meta-item"><Icon name="users" size={13} /> {template.language || 'en_US'}</span>
        {template.quality_score && (
          <span className="template-meta-item"><Icon name="chart" size={13} /> Quality {String(template.quality_score).toLowerCase()}</span>
        )}
        <span className="template-meta-item" title={updatedTitle}>
          <Icon name="clock" size={13} /> Updated {relativeTime(updatedAt) || 'recently'}
        </span>
      </div>

      <div className="template-card-preview" role="button" tabIndex={0} aria-label={`Preview ${template.name}`}
        onClick={() => onPreview(template)}
        onKeyDown={(event) => {
          if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault()
            onPreview(template)
          }
        }}>
        <TemplatePreview template={template} compact />
      </div>

      {(status === 'REJECTED' || status === 'DISAPPROVED') && template.rejection_reason && (
        <p className="rejection-reason"><Icon name="alert" size={14} /> <span>{template.rejection_reason}</span></p>
      )}

      <footer className="template-actions">
        <div className="template-actions-primary">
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
        </div>
        <div className="template-actions-secondary">
          <button type="button" className="button button-sm button-ghost" onClick={() => onPreview(template)}>
            <Icon name="eye" size={14} /> Preview
          </button>
        </div>
      </footer>
    </article>
  )
}
