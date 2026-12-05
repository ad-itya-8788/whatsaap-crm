import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useState } from 'react'
import { useSearchParams } from '../lib/navigation.js'
import api, { getCachedApiResponse } from '../api/client.js'
import PageHeader from '../components/common/PageHeader.jsx'
import Icon from '../components/common/Icon.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import InteractiveBuilder from '../components/chat/InteractiveBuilder.jsx'
import InteractivePreview from '../components/chat/InteractivePreview.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { errorMessage, extractList } from '../lib/utils.js'

const tabs = [
  { key: 'tags', label: 'Tags', icon: 'tags' },
  { key: 'quick-replies', label: 'Quick Replies', icon: 'messageSquare' },
]

const blankTag = { name: '', color: '#2563eb' }
const blankReply = { title: '', kind: 'text', body: '', interactive_payload: null }
const tagColors = [
  { name: 'Red', value: '#ef4444' },
  { name: 'Orange', value: '#f97316' },
  { name: 'Amber', value: '#f59e0b' },
  { name: 'Emerald', value: '#10b981' },
  { name: 'Cyan', value: '#06b6d4' },
  { name: 'Blue', value: '#3b82f6' },
  { name: 'Violet', value: '#8b5cf6' },
  { name: 'Pink', value: '#ec4899' },
]

function formatCount(value) {
  return Number(value || 0).toLocaleString()
}

function countLoader(tone = 'primary', compact = false) {
  return (
    <span className={`count-dots tone-${tone}${compact ? ' is-compact' : ''}`} role="status" aria-label="Loading count">
      <span /><span /><span />
    </span>
  )
}

function formatDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' })
}

function tagStyle(color) {
  return { '--wf-tag-color': color || 'var(--primary)' }
}

function replyPreview(reply) {
  const body = reply?.body || reply?.interactive_payload?.body
  if (!body) return 'Interactive message'
  return reply?.kind === 'interactive' ? `Interactive · ${body}` : body
}

function matches(value, query) {
  return String(value || '').toLowerCase().includes(query)
}

function SectionHeader({ icon, title, description, actions }) {
  return (
    <header className="wf-section-header">
      <div className="wf-section-heading">
        <span className="wf-panel-icon"><Icon name={icon} size={18} /></span>
        <div>
          <h2>{title}</h2>
          <p>{description}</p>
        </div>
      </div>
      {actions && <div className="wf-section-actions">{actions}</div>}
    </header>
  )
}

function SearchInput({ label, placeholder, value, onChange }) {
  return (
    <label className="search-wrap wf-search">
      <Icon name="search" size={16} />
      <input
        className="input search-input"
        type="search"
        aria-label={label}
        placeholder={placeholder}
        value={value}
        onChange={(event) => onChange(event.target.value)}
      />
    </label>
  )
}

function EmptyState({ icon, title, message, children }) {
  return (
    <div className="empty-state wf-empty-state">
      <span className="wf-empty-icon"><Icon name={icon} size={20} /></span>
      <strong>{title}</strong>
      <p>{message}</p>
      {children}
    </div>
  )
}

function TableLoadingState({ columns, label }) {
  return (
    <div className="table-wrap">
      <table className="data-table wf-table">
        <thead><tr>{columns.map((column) => <th key={column}>{column}</th>)}</tr></thead>
        <tbody>
          <tr>
            <td className="table-empty" colSpan={columns.length}>
              <div className="loading-state loading-state--compact" role="status" aria-label={`Loading ${label}`}>
                <span className="loading-state__ring" aria-hidden="true" />
                <span className="loading-state__title">Loading {label}</span>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  )
}

function SectionLoadError({ onRetry }) {
  return (
    <div className="wf-load-error" role="alert">
      <span>Couldn’t load this section.</span>
      <button type="button" className="button button-sm button-secondary" onClick={onRetry}>Retry</button>
    </div>
  )
}

function Modal({ open, title, description, onClose, onSubmit, submitLabel, saving = false, children }) {
  useEffect(() => {
    if (!open) return undefined
    const onKeyDown = (event) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [open, onClose])

  if (!open) return null

  return (
    <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <div className="wf-modal" role="dialog" aria-modal="true" aria-labelledby="wf-modal-title" aria-describedby="wf-modal-description">
        <header className="wf-modal-header">
          <div>
            <h2 id="wf-modal-title">{title}</h2>
            <p id="wf-modal-description">{description}</p>
          </div>
          <button type="button" className="icon-button" onClick={onClose} aria-label="Close dialog" title="Close dialog">
            <Icon name="close" size={18} />
          </button>
        </header>
        <form onSubmit={onSubmit}>
          <div className="wf-modal-body">{children}</div>
          <footer className="wf-modal-footer">
            <button type="button" className="button button-secondary" onClick={onClose} disabled={saving}>Cancel</button>
            <button type="submit" className="button button-primary" disabled={saving}>
              {saving && <span className="spinner spinner-sm" />}
              {saving ? 'Saving...' : submitLabel}
            </button>
          </footer>
        </form>
      </div>
    </div>
  )
}

export default function WorkspacePage() {
  const toast = useToast()
  const { user } = useAuth()
  const canCreate = hasPermission(user, 'workspace', 'create')
  const canUpdate = hasPermission(user, 'workspace', 'edit')
  const canDelete = hasPermission(user, 'workspace', 'delete')
  const [searchParams, setSearchParams] = useSearchParams()
  const requestedTab = searchParams.get('tab')
  const tab = tabs.some((item) => item.key === requestedTab) ? requestedTab : 'tags'
  const cachedTags = getCachedApiResponse('/api/app/tags')
  const cachedReplies = getCachedApiResponse('/api/app/quick-replies')
  const cachedSummary = getCachedApiResponse('/api/app/workspace/summary')
  const [tags, setTags] = useState(() => extractList(cachedTags?.data))
  const [replies, setReplies] = useState(() => extractList(cachedReplies?.data))
  const [summary, setSummary] = useState(() => cachedSummary?.data ?? null)
  const [loading, setLoading] = useState(() => !cachedTags || !cachedReplies || !cachedSummary)
  const [loadingTags, setLoadingTags] = useState(() => !cachedTags)
  const [loadingReplies, setLoadingReplies] = useState(() => !cachedReplies)
  const [loadingSummary, setLoadingSummary] = useState(() => !cachedSummary)
  const [sectionErrors, setSectionErrors] = useState({})
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [tagSearch, setTagSearch] = useState('')
  const [replySearch, setReplySearch] = useState('')
  const [tagForm, setTagForm] = useState(blankTag)
  const [editTag, setEditTag] = useState(null)
  const [showTagForm, setShowTagForm] = useState(false)
  const [replyForm, setReplyForm] = useState(blankReply)
  const [editReply, setEditReply] = useState(null)
  const [showReplyForm, setShowReplyForm] = useState(false)
  const [showReplyBuilder, setShowReplyBuilder] = useState(false)
  const [deleteTarget, setDeleteTarget] = useState(null)

  const load = useCallback(async (signal) => {
    const cached = {
      tags: getCachedApiResponse('/api/app/tags'),
      replies: getCachedApiResponse('/api/app/quick-replies'),
      summary: getCachedApiResponse('/api/app/workspace/summary'),
    }
    setLoading(Object.values(cached).some((entry) => !entry))
    setError('')
    setLoadingTags(!cached.tags)
    setLoadingReplies(!cached.replies)
    setLoadingSummary(!cached.summary)
    setSectionErrors({})

    const fetchSection = async (key, url, update, finish) => {
      try {
        const { data } = await api.get(url, { signal })
        if (!signal?.aborted) update(data)
      } catch (requestError) {
        if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
          const message = errorMessage(requestError, 'Unable to load Tags & Quick Replies.')
          setSectionErrors((current) => ({ ...current, [key]: message }))
          setError(message)
        }
      } finally {
        if (!signal?.aborted) finish()
      }
    }

    await Promise.all([
      fetchSection('tags', '/api/app/tags', (data) => setTags(extractList(data)), () => setLoadingTags(false)),
      fetchSection('replies', '/api/app/quick-replies', (data) => setReplies(extractList(data)), () => setLoadingReplies(false)),
      fetchSection('summary', '/api/app/workspace/summary', setSummary, () => setLoadingSummary(false)),
    ])
    if (!signal?.aborted) setLoading(false)
  }, [])

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const run = async (action, message) => {
    setSaving(true)
    setError('')
    try {
      await action()
      toast.success(message)
      await load()
      return true
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to complete the request.'))
      return false
    } finally {
      setSaving(false)
    }
  }

  const closeForms = () => {
    setShowTagForm(false)
    setShowReplyForm(false)
    setError('')
  }

  const selectTab = (key) => {
    setSearchParams({ tab: key })
    closeForms()
  }

  const startTag = (tag) => {
    closeForms()
    setTagForm(tag ? { name: tag.name || '', color: tag.color || '#2563eb' } : blankTag)
    setEditTag(tag?.id || null)
    setShowTagForm(true)
  }

  const saveTag = async (event) => {
    event.preventDefault()
    const payload = { name: tagForm.name.trim(), color: tagForm.color || '#2563eb' }
    if (!payload.name) {
      setError('Enter a tag name.')
      return
    }
    const done = await run(
      () => (editTag ? api.patch(`/api/app/tags/${editTag}`, payload) : api.post('/api/app/tags', payload)),
      editTag ? 'Tag updated.' : 'Tag created.',
    )
    if (done) {
      setShowTagForm(false)
      setTagForm(blankTag)
      setEditTag(null)
    }
  }

  const deleteTag = (tag) => setDeleteTarget({ type: 'tag', item: tag })

  const startReply = (reply) => {
    closeForms()
    setReplyForm(reply ? {
      title: reply.title || '',
      kind: reply.kind || 'text',
      body: reply.kind === 'interactive' ? '' : reply.body || '',
      interactive_payload: reply.interactive_payload || null,
    } : blankReply)
    setEditReply(reply?.id || null)
    setShowReplyForm(true)
  }

  const saveReply = async (event) => {
    event.preventDefault()
    const isInteractive = replyForm.kind === 'interactive'
    const payload = { title: replyForm.title.trim(), kind: replyForm.kind }
    if (isInteractive) {
      payload.interactive_payload = replyForm.interactive_payload
    } else {
      payload.body = replyForm.body.trim()
    }
    if (!payload.title || (isInteractive ? !payload.interactive_payload : !payload.body)) {
      setError(isInteractive ? 'Enter a title and create an interactive message.' : 'Enter both a title and a reply body.')
      return
    }
    const done = await run(
      () => (editReply ? api.patch(`/api/app/quick-replies/${editReply}`, payload) : api.post('/api/app/quick-replies', payload)),
      editReply ? 'Quick reply updated.' : 'Quick reply created.',
    )
    if (done) {
      setShowReplyForm(false)
      setReplyForm(blankReply)
      setEditReply(null)
    }
  }

  const deleteReply = (reply) => setDeleteTarget({ type: 'reply', item: reply })

  const confirmDelete = async () => {
    if (!deleteTarget) return
    const { type, item } = deleteTarget
    const routes = {
      tag: [`/api/app/tags/${item.id}`, 'Tag deleted.'],
      reply: [`/api/app/quick-replies/${item.id}`, 'Quick reply deleted.'],
    }
    const [url, message] = routes[type]
    const done = await run(() => api.delete(url), message)
    if (done) setDeleteTarget(null)
  }

  const deleteTitle = deleteTarget
    ? deleteTarget.type === 'tag'
      ? 'Delete tag?'
      : 'Delete quick reply?'
    : 'Delete item?'

  const deleteMessage = deleteTarget
    ? deleteTarget.type === 'tag'
      ? `Delete tag “${deleteTarget.item.name}”? Contacts will keep their other tags.`
      : `Delete quick reply “${deleteTarget.item.title}”? This cannot be undone.`
    : ''

  const tagQuery = tagSearch.trim().toLowerCase()
  const replyQuery = replySearch.trim().toLowerCase()
  const visibleTags = tags.filter((tag) => matches(tag.name, tagQuery))
  const visibleReplies = replies.filter((reply) => matches(reply.title, replyQuery) || matches(reply.body, replyQuery) || matches(reply.interactive_payload?.body, replyQuery))
  const anyFormOpen = showTagForm || showReplyForm

  const summaryCards = [
    { label: 'Total Tags', value: summary?.totalTags, icon: 'tags', tone: 'blue' },
    { label: 'Tagged Contacts', value: summary?.taggedContacts, icon: 'users', tone: 'green' },
    { label: 'Quick Replies', value: summary?.quickReplies, icon: 'messageSquare', tone: 'amber' },
  ]

  return (
    <>
      <PageHeader
        title={
          <span className="wf-page-title">
            <span className="wf-page-title-icon"><Icon name="tags" size={20} /></span>
            <span>Tags &amp; Quick Replies</span>
          </span>
        }
        subtitle="Organise contacts with tags and reuse answers across your team."
        actions={
          <button type="button" className="button button-secondary" onClick={load} disabled={loading}>
            <Icon name="refresh" size={15} /> Refresh
          </button>
        }
      />

      <div className="wf-tabs" role="tablist" aria-label="Tags and Quick Replies sections">
        {tabs.map((item) => (
          <button
            key={item.key}
            type="button"
            role="tab"
            aria-selected={tab === item.key}
            aria-controls={`wf-panel-${item.key}`}
            className={`wf-tab${tab === item.key ? ' is-active' : ''}`}
            onClick={() => selectTab(item.key)}
          >
            <Icon name={item.icon} size={16} />
            <span>{item.label}</span>
            <span className="wf-tab-count">
              {item.key === 'tags' && loadingTags && !tags.length ? countLoader('primary', true) : null}
              {item.key === 'quick-replies' && loadingReplies && !replies.length ? countLoader('primary', true) : null}
              {item.key === 'tags' && !loadingTags ? sectionErrors.tags && !tags.length ? '—' : tags.length : null}
              {item.key === 'quick-replies' && !loadingReplies ? sectionErrors.replies && !replies.length ? '—' : replies.length : null}
            </span>
          </button>
        ))}
      </div>

      {error && !anyFormOpen && <div className="alert alert-error wf-alert"><Icon name="alertCircle" size={16} /> {error}</div>}

      <section className="wf-summary-grid" aria-label="Tags and quick replies summary">
        {summaryCards.map((card) => (
          <article className={`wf-summary-card wf-tone-${card.tone}`} key={card.label}>
            <span className="wf-summary-icon"><Icon name={card.icon} size={18} /></span>
            <div className="wf-summary-copy">
              <span className="wf-summary-label">{card.label}</span>
              <strong><span className="count-value">{loadingSummary && summary === null
                ? countLoader(card.tone)
                : sectionErrors.summary || card.value === undefined || card.value === null ? '—' : formatCount(card.value)}</span></strong>
            </div>
          </article>
        ))}
      </section>

      {tab === 'tags' && (
        <section className="card wf-panel" id="wf-panel-tags" role="tabpanel">
          <SectionHeader
            icon="tags"
            title="Tags"
            description="Create labels to group contacts and keep your audience organised."
            actions={
              <>
                <SearchInput label="Search tags" placeholder="Search tags..." value={tagSearch} onChange={setTagSearch} />
                {canCreate && <button type="button" className="button button-sm button-primary" onClick={() => startTag(null)}>
                  <Icon name="plus" size={15} /> New Tag
                </button>}
              </>
            }
          />
          {loadingTags && !tags.length ? (
            <TableLoadingState label="tags" columns={['Tag', 'Contacts', 'Created', 'Actions']} />
          ) : sectionErrors.tags && !tags.length ? (
            <SectionLoadError onRetry={load} />
          ) : visibleTags.length ? (
            <div className="table-wrap">
              <table className="data-table wf-table">
                <thead>
                  <tr>
                    <th>Tag</th>
                    <th>Contacts</th>
                    <th>Created</th>
                    <th className="wf-actions-heading">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {visibleTags.map((tag) => (
                    <tr key={tag.id}>
                      <td>
                        <span className="wf-tag-chip" style={tagStyle(tag.color)}>
                          <span className="wf-tag-dot" />
                          {tag.name}
                        </span>
                      </td>
                      <td>{formatCount(tag.contacts_count)}</td>
                      <td className="muted">{formatDate(tag.created_at)}</td>
                      <td>
                        <div className="actions-cell">
                          {canUpdate && <button type="button" className="icon-button" onClick={() => startTag(tag)} aria-label={`Edit ${tag.name}`} title={`Edit ${tag.name}`}><Icon name="edit" size={16} /></button>}
                          {canDelete && <button type="button" className="icon-button is-danger" onClick={() => deleteTag(tag)} aria-label={`Delete ${tag.name}`} title={`Delete ${tag.name}`}><Icon name="trash" size={16} /></button>}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <EmptyState
              icon="tags"
              title={tagQuery ? 'No tags found' : 'No tags yet'}
              message={tagQuery ? 'Try a different search term.' : 'Create your first tag to organise your contacts.'}
            >
              {!tagQuery && <button type="button" className="button button-sm button-primary" onClick={() => startTag(null)}><Icon name="plus" size={15} /> New Tag</button>}
            </EmptyState>
          )}
        </section>
      )}

      {tab === 'quick-replies' && (
        <section className="card wf-panel" id="wf-panel-quick-replies" role="tabpanel">
          <SectionHeader
            icon="messageSquare"
            title="Quick Replies"
            description="Save reusable messages so your team can answer common questions faster."
            actions={
              <>
                <SearchInput label="Search quick replies" placeholder="Search replies..." value={replySearch} onChange={setReplySearch} />
                {canCreate && <button type="button" className="button button-sm button-primary" onClick={() => startReply(null)}>
                  <Icon name="plus" size={15} /> New Quick Reply
                </button>}
              </>
            }
          />
          {loadingReplies && !replies.length ? (
            <TableLoadingState label="quick replies" columns={['Shortcut', 'Message Preview', 'Audience', 'Actions']} />
          ) : sectionErrors.replies && !replies.length ? (
            <SectionLoadError onRetry={load} />
          ) : visibleReplies.length ? (
            <div className="table-wrap">
              <table className="data-table wf-table">
                <thead>
                  <tr>
                    <th>Shortcut</th>
                    <th>Message Preview</th>
                    <th>Audience</th>
                    <th className="wf-actions-heading">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {visibleReplies.map((reply) => (
                    <tr key={reply.id}>
                      <td><strong>{reply.title}</strong></td>
                      <td className="wrap-cell"><span className="wf-reply-preview">{replyPreview(reply)}</span></td>
                      <td><span className="badge">{reply.is_global ? 'Shared' : 'Personal'}</span></td>
                      <td>
                        <div className="actions-cell">
                          {canUpdate && <button type="button" className="icon-button" onClick={() => startReply(reply)} aria-label={`Edit ${reply.title}`} title={`Edit ${reply.title}`}><Icon name="edit" size={16} /></button>}
                          {canDelete && <button type="button" className="icon-button is-danger" onClick={() => deleteReply(reply)} aria-label={`Delete ${reply.title}`} title={`Delete ${reply.title}`}><Icon name="trash" size={16} /></button>}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <EmptyState
              icon="messageSquare"
              title={replyQuery ? 'No quick replies found' : 'No quick replies yet'}
              message={replyQuery ? 'Try a different search term.' : 'Create a reusable reply to save time in every conversation.'}
            >
              {!replyQuery && <button type="button" className="button button-sm button-primary" onClick={() => startReply(null)}><Icon name="plus" size={15} /> New Quick Reply</button>}
            </EmptyState>
          )}
        </section>
      )}

      <Modal
        open={showTagForm}
        title={editTag ? 'Edit tag' : 'Create tag'}
        description="Give the tag a clear name and choose a colour for your team."
        onClose={() => { setShowTagForm(false); setError('') }}
        onSubmit={saveTag}
        submitLabel={editTag ? 'Save changes' : 'Create tag'}
        saving={saving}
      >
        {error && <div className="alert alert-error alert-inline wf-alert"><Icon name="alertCircle" size={16} /> {error}</div>}
        <div className="field">
          <label htmlFor="wf-tag-name">Tag name</label>
          <input id="wf-tag-name" className="input" required maxLength="255" placeholder="e.g. Priority" value={tagForm.name} onChange={(event) => setTagForm({ ...tagForm, name: event.target.value })} />
        </div>
        <div className="field">
          <span className="field-label">Colour</span>
          <div className="wf-color-grid" role="group" aria-label="Tag colour">
            {tagColors.map((color) => (
              <button
                key={color.value}
                type="button"
                className="wf-color-swatch"
                style={{ backgroundColor: color.value }}
                aria-label={color.name}
                title={color.name}
                aria-pressed={tagForm.color === color.value}
                onClick={() => setTagForm({ ...tagForm, color: color.value })}
              />
            ))}
            <label className="wf-custom-color">
              <input type="color" aria-label="Custom tag colour" value={tagForm.color} onChange={(event) => setTagForm({ ...tagForm, color: event.target.value })} />
              <span>Custom</span>
            </label>
          </div>
        </div>
        <div className="field">
          <span className="field-label">Preview</span>
          <div className="wf-tag-preview-wrap">
            <span className="wf-tag-chip wf-tag-preview" style={tagStyle(tagForm.color)}>
              <span className="wf-tag-dot" />
              {tagForm.name.trim() || 'Tag name'}
            </span>
          </div>
        </div>
      </Modal>

      <Modal
        open={showReplyForm}
        title={editReply ? 'Edit quick reply' : 'Create quick reply'}
        description="Write a reusable message or build an interactive reply."
        onClose={() => { setShowReplyForm(false); setError('') }}
        onSubmit={saveReply}
        submitLabel={editReply ? 'Save changes' : 'Create reply'}
        saving={saving}
      >
        {error && <div className="alert alert-error alert-inline wf-alert"><Icon name="alertCircle" size={16} /> {error}</div>}
        <div className="field">
          <label htmlFor="wf-reply-title">Shortcut title</label>
          <input id="wf-reply-title" className="input" required maxLength="255" placeholder="Admission enquiry" value={replyForm.title} onChange={(event) => setReplyForm({ ...replyForm, title: event.target.value })} />
        </div>
        <div className="field">
          <label htmlFor="wf-reply-kind">Type</label>
          <select id="wf-reply-kind" className="select" value={replyForm.kind} onChange={(event) => setReplyForm({ ...replyForm, kind: event.target.value })}>
            <option value="text">Text</option>
            <option value="interactive">Interactive</option>
          </select>
        </div>
        {replyForm.kind === 'text' ? (
          <div className="field">
            <label htmlFor="wf-reply-body">Message</label>
            <textarea id="wf-reply-body" className="textarea" rows="5" required maxLength="5000" placeholder="Write your reply..." value={replyForm.body} onChange={(event) => setReplyForm({ ...replyForm, body: event.target.value })} />
          </div>
        ) : (
          <div className="field">
            <span className="field-label">Interactive message</span>
            <div className="wf-interactive-preview">
              <InteractivePreview payload={replyForm.interactive_payload} />
            </div>
            <button type="button" className="button button-sm button-secondary" onClick={() => setShowReplyBuilder(true)}>
              {replyForm.interactive_payload ? 'Edit interactive message' : 'Build interactive message'}
            </button>
          </div>
        )}
      </Modal>

      <InteractiveBuilder
        open={tab === 'quick-replies' && showReplyBuilder}
        initialPayload={replyForm.interactive_payload}
        onClose={() => setShowReplyBuilder(false)}
        onSend={(payload) => {
          setReplyForm((current) => ({ ...current, interactive_payload: payload }))
          setShowReplyBuilder(false)
        }}
        actionLabel="Use interactive message"
      />
      <ConfirmDialog
        open={Boolean(deleteTarget)}
        title={deleteTitle}
        message={deleteMessage}
        confirmLabel="Delete"
        busy={saving}
        onConfirm={confirmDelete}
        onCancel={() => setDeleteTarget(null)}
      />
    </>
  )
}
