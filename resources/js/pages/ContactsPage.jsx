import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { router } from '@inertiajs/react'
import api, { getCachedApiResponse } from '../api/client.js'
import PageHeader from '../components/common/PageHeader.jsx'
import Icon from '../components/common/Icon.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import ContactDetail, { contactAvatarTone } from '../components/contacts/ContactDetail.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { errorMessage, extractList, extractPaginator } from '../lib/utils.js'

const blankContact = { name: '', phone: '', email: '', company: '' }
const CONTACTS_PAGE_SIZE = 10

function dateInputValue(date) {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

function getDateFilters(range, dateFrom, dateTo) {
  if (range === 'custom') return { dateFrom, dateTo }
  const days = { '7': 7, '30': 30, '90': 90 }[range]
  if (!days) return { dateFrom: '', dateTo: '' }

  const today = new Date()
  const start = new Date(today.getFullYear(), today.getMonth(), today.getDate() - days + 1)
  return { dateFrom: dateInputValue(start), dateTo: dateInputValue(today) }
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 0)
}

function getCount(value) {
  const count = Number(value ?? 0)
  return Number.isFinite(count) && count >= 0 ? count : 0
}

function countLoader() {
  return (
    <span className="contacts-count-loader" role="status" aria-label="Loading count">
      <span className="loading-state__ring" aria-hidden="true" />
    </span>
  )
}

function tagStyle(tag) {
  const color = tag?.color
  if (!color) return undefined

  const match = color.match(/^#([a-f\d]{3}|[a-f\d]{6})$/i)
  if (!match) return { backgroundColor: color }

  const hex = match[1].length === 3
    ? [...match[1]].map((channel) => channel + channel).join('')
    : match[1]
  const channels = [0, 2, 4].map((index) => parseInt(hex.slice(index, index + 2), 16) / 255)
  const luminance = channels
    .map((channel) => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
    .reduce((total, channel, index) => total + channel * [0.2126, 0.7152, 0.0722][index], 0)

  return {
    backgroundColor: color,
    color: luminance > 0.179 ? '#111827' : '#ffffff',
  }
}

function contactInitial(contact) {
  const source = String(contact?.name || contact?.phone || contact?.phone_normalized || '?').trim()
  return source ? source.charAt(0).toUpperCase() : '?'
}

function contactLabel(contact) {
  return contact?.name || contact?.phone || contact?.phone_normalized || 'contact'
}

function ImportResult({ result }) {
  if (!result) return null
  const errors = Array.isArray(result.errors) ? result.errors : []
  return (
    <div className="alert alert-info alert-inline import-result">
      {result.status && <strong>{result.status === 'queued' ? 'Queued' : result.status === 'processing' ? 'Importing' : result.status === 'completed' ? 'Import complete' : 'Import failed'}</strong>}
      <div className="import-result-counts">
        <span>Processed <strong>{getCount(result.total)}</strong></span>
        <span>Imported <strong>{getCount(result.imported)}</strong></span>
        <span>Updated <strong>{getCount(result.updated)}</strong></span>
        <span>Skipped <strong>{getCount(result.skipped)}</strong></span>
      </div>
      {errors.length > 0 && (
        <ul>
          {errors.slice(0, 5).map((issue, index) => (
            <li key={`${issue.row ?? index}-${index}`}>Row {issue.row ?? '?'}: {issue.message || 'Invalid row'}</li>
          ))}
        </ul>
      )}
    </div>
  )
}

export default function ContactsPage() {
  const toast = useToast()
  const { user } = useAuth()
  const canCreate = hasPermission(user, 'contacts', 'create')
  const canUpdate = hasPermission(user, 'contacts', 'edit')
  const canDelete = hasPermission(user, 'contacts', 'delete')
  const canExport = hasPermission(user, 'contacts', 'export')
  const cachedContacts = getCachedApiResponse('/api/app/contacts', { params: { page: 1, per_page: CONTACTS_PAGE_SIZE } })
  const cachedTags = getCachedApiResponse('/api/app/tags')
  const [contacts, setContacts] = useState(() => extractList(cachedContacts?.data))
  const [summary, setSummary] = useState(() => cachedContacts?.data?.summary ? {
    total: getCount(cachedContacts.data.summary.total),
    with_conversation: getCount(cachedContacts.data.summary.with_conversation),
    recently_added: getCount(cachedContacts.data.summary.recently_added),
    tags: getCount(cachedContacts.data.summary.tags),
  } : null)
  const [tags, setTags] = useState(() => extractList(cachedTags?.data))
  const [searchInput, setSearchInput] = useState('')
  const [selectedTagIds, setSelectedTagIds] = useState([])
  const [dateRange, setDateRange] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [filters, setFilters] = useState({ search: '', tagIds: [], dateFrom: '', dateTo: '' })
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(CONTACTS_PAGE_SIZE)
  const [paginator, setPaginator] = useState(() => cachedContacts
    ? extractPaginator(cachedContacts.data)
    : { currentPage: 1, lastPage: 1, total: 0 })
  const [form, setForm] = useState(blankContact)
  const [formTagIds, setFormTagIds] = useState([])
  const [editing, setEditing] = useState(null)
  const [showForm, setShowForm] = useState(false)
  const [detailContact, setDetailContact] = useState(null)
  const [loading, setLoading] = useState(() => !cachedContacts)
  const [saving, setSaving] = useState(false)
  const [exporting, setExporting] = useState(false)
  const [importing, setImporting] = useState(false)
  const [showImport, setShowImport] = useState(false)
  const [importFile, setImportFile] = useState(null)
  const [dryRun, setDryRun] = useState(false)
  const [importId, setImportId] = useState(null)
  const [importResult, setImportResult] = useState(null)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [deleteTarget, setDeleteTarget] = useState(null)
  const [deleting, setDeleting] = useState(false)

  const buildParams = useCallback((withPaging = true) => {
    const params = {}
    if (filters.search) params.search = filters.search
    if (filters.tagIds.length) params['tag_ids[]'] = filters.tagIds
    if (filters.dateFrom) params.date_from = filters.dateFrom
    if (filters.dateTo) params.date_to = filters.dateTo
    if (withPaging) {
      params.page = page
      params.per_page = perPage
    }
    return params
  }, [filters, page, perPage])

  const contactsRequest = useRef(null)

  const loadContacts = useCallback(async () => {
    contactsRequest.current?.abort()
    const controller = new AbortController()
    contactsRequest.current = controller
    const params = buildParams()
    const cached = getCachedApiResponse('/api/app/contacts', { params })
    if (cached) {
      setContacts(extractList(cached.data))
      setPaginator(extractPaginator(cached.data))
      setSummary({
        total: getCount(cached.data?.summary?.total),
        with_conversation: getCount(cached.data?.summary?.with_conversation),
        recently_added: getCount(cached.data?.summary?.recently_added),
        tags: getCount(cached.data?.summary?.tags),
      })
    }
    setLoading(true)
    setError('')
    try {
      const { data } = await api.get('/api/app/contacts', { params, signal: controller.signal })
      if (controller.signal.aborted) return
      setContacts(extractList(data))
      setPaginator(extractPaginator(data))
      setSummary({
        total: getCount(data?.summary?.total),
        with_conversation: getCount(data?.summary?.with_conversation),
        recently_added: getCount(data?.summary?.recently_added),
        tags: getCount(data?.summary?.tags),
      })
    } catch (requestError) {
      if (requestError.code !== 'ERR_CANCELED') setError(errorMessage(requestError, 'Unable to load contacts.'))
    } finally {
      if (contactsRequest.current === controller) setLoading(false)
    }
  }, [buildParams])

  const loadMeta = useCallback(async (signal) => {
    try {
      const { data } = await api.get('/api/app/tags', { signal })
      if (signal.aborted) return
      setTags(extractList(data))
    } catch (requestError) {
      if (requestError.code !== 'ERR_CANCELED') setError(errorMessage(requestError, 'Unable to load tags.'))
    }
  }, [])

  useEffect(() => {
    loadContacts()
    return () => {
      contactsRequest.current?.abort()
      contactsRequest.current = null
    }
  }, [loadContacts])

  useEffect(() => {
    const controller = new AbortController()
    loadMeta(controller.signal)
    return () => {
      controller.abort()
    }
  }, [loadMeta])

  useEffect(() => {
    if (!importId) return undefined

    let cancelled = false
    let timer
    const checkImport = async () => {
      try {
        const { data } = await api.get(`/api/app/contacts/import/${importId}`)
        if (cancelled) return
        setImportResult(data)
        if (data.status === 'completed') {
          setNotice(data.dry_run ? 'Dry run completed. No changes were saved.' : 'Contacts imported.')
          setImportId(null)
          setImporting(false)
          if (!data.dry_run) await loadContacts()
          return
        }
        if (data.status === 'failed') {
          setError(data.error_message || 'Unable to import contacts.')
          setImportId(null)
          setImporting(false)
          return
        }
      } catch (requestError) {
        if (!cancelled) setError(errorMessage(requestError, 'Unable to check import status.'))
      }
      if (!cancelled) timer = window.setTimeout(checkImport, 2000)
    }

    checkImport()
    return () => {
      cancelled = true
      window.clearTimeout(timer)
    }
  }, [importId, loadContacts])

  useEffect(() => {
    if (!showForm) return undefined
    const onKeyDown = (event) => {
      if (event.key === 'Escape' && !saving) setShowForm(false)
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [showForm, saving])

  const toggleFilterTag = (id) => {
    setSelectedTagIds((current) => current.includes(id)
      ? current.filter((tagId) => tagId !== id)
      : [...current, id])
  }

  const applyFilters = (event) => {
    event.preventDefault()
    const dateFilters = getDateFilters(dateRange, dateFrom, dateTo)
    if (dateRange === 'custom' && (!dateFilters.dateFrom || !dateFilters.dateTo)) {
      setError('Choose both a start date and an end date.')
      return
    }
    if (dateFilters.dateFrom && dateFilters.dateTo && dateFilters.dateFrom > dateFilters.dateTo) {
      setError('The start date must be on or before the end date.')
      return
    }

    setError('')
    const nextFilters = {
      search: searchInput.trim(),
      tagIds: [...selectedTagIds],
      dateFrom: dateFilters.dateFrom,
      dateTo: dateFilters.dateTo,
    }
    setFilters((current) => current.search === nextFilters.search
      && current.dateFrom === nextFilters.dateFrom
      && current.dateTo === nextFilters.dateTo
      && current.tagIds.length === nextFilters.tagIds.length
      && current.tagIds.every((id, index) => id === nextFilters.tagIds[index])
      ? current
      : nextFilters)
    setPage(1)
  }

  const clearFilters = () => {
    setError('')
    setSearchInput('')
    setSelectedTagIds([])
    setDateRange('')
    setDateFrom('')
    setDateTo('')
    setFilters((current) => current.search || current.tagIds.length || current.dateFrom || current.dateTo
      ? { search: '', tagIds: [], dateFrom: '', dateTo: '' }
      : current)
    setPage(1)
  }

  const goToPage = (nextPage) => {
    setPage(nextPage)
  }

  const resetForm = () => {
    setForm(blankContact)
    setFormTagIds([])
    setEditing(null)
  }

  const startCreate = () => {
    resetForm()
    setShowForm(true)
    setError('')
    setNotice('')
  }

  const startEdit = (contact) => {
    setEditing(contact.id)
    setForm({
      name: contact.name || '',
      phone: contact.phone || contact.phone_normalized || '',
      email: contact.email || '',
      company: contact.company || '',
    })
    setFormTagIds((contact.tags || []).map((tag) => tag.id))
    setShowForm(true)
    setError('')
    setNotice('')
  }

  const submit = async (event) => {
    event.preventDefault()
    if (saving) return
    const wasEditing = Boolean(editing)
    setSaving(true)
    setError('')
    setNotice('')
    try {
      const base = {
        name: form.name.trim() || null,
        phone: form.phone.trim(),
        email: form.email.trim(),
        company: form.company.trim(),
      }
      let contactId = editing
      if (editing) {
        await api.patch(`/api/app/contacts/${editing}`, base)
      } else {
        const { data } = await api.post('/api/app/contacts', base)
        const created = data?.contact || data?.data || data
        contactId = created?.id
      }
      if (!contactId) throw new Error('Contact saved, but its id was missing. Tags could not be synchronized.')
      await api.put(`/api/app/contacts/${contactId}/tags`, { tags: formTagIds })
      setShowForm(false)
      resetForm()
      toast.success(wasEditing ? 'Contact updated successfully.' : 'Contact created successfully.')
      await loadContacts()
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to save contact.')
      setError(message)
      toast.error(message)
    } finally {
      setSaving(false)
    }
  }

  const remove = (contact) => {
    setError('')
    setNotice('')
    setDeleteTarget(contact)
  }

  const confirmDelete = async () => {
    if (!deleteTarget || deleting) return
    setDeleting(true)
    setError('')
    setNotice('')
    try {
      await api.delete(`/api/app/contacts/${deleteTarget.id}`)
      setDeleteTarget(null)
      setNotice('Contact deleted.')
      toast.success('Contact deleted.')
      await loadContacts()
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to delete contact.')
      setError(message)
      toast.error(message)
    } finally {
      setDeleting(false)
    }
  }

  const openChat = async (contact) => {
    setError('')
    if (contact.conversation_id) {
      router.visit(`/inbox?c=${contact.conversation_id}`)
      return
    }
    try {
      const { data } = await api.post('/api/app/conversations/start', { contact_id: contact.id })
      const created = data?.conversation || data?.data || data
      if (!created?.id) throw new Error('The conversation response did not include an id.')
      router.visit(`/inbox?c=${created.id}`)
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to open a conversation for this contact.')
      setError(message)
      toast.error(message)
    }
  }

  const exportContacts = async () => {
    setExporting(true)
    setError('')
    setNotice('')
    try {
      const response = await api.get('/api/app/contacts/export', {
        params: { ...buildParams(false), format: 'xlsx' },
        responseType: 'blob',
      })
      const disposition = String(response.headers?.['content-disposition'] || '')
      const match = disposition.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i)
      const filename = match ? decodeURIComponent(match[1]) : 'contacts.xlsx'
      downloadBlob(response.data, filename)
      setNotice('Contacts exported.')
      toast.success('Contacts exported.')
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to export contacts.')
      setError(message)
      toast.error(message)
    } finally {
      setExporting(false)
    }
  }

  const uploadImport = async () => {
    if (!importFile) {
      setError('Choose a CSV or Excel file to import.')
      return
    }
    setImporting(true)
    setError('')
    setNotice('')
    setImportResult(null)
    const payload = new FormData()
    payload.append('file', importFile)
    if (dryRun) payload.append('dry_run', '1')
    let queued = false
    try {
      const { data } = await api.post('/api/app/contacts/import', payload)
      queued = true
      setImportId(data.id)
      setImportResult({ ...data, dry_run: dryRun, total: 0, imported: 0, updated: 0, skipped: 0, errors: [] })
      setNotice('File uploaded. Contact import is running in the background.')
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to import contacts.')
      setError(message)
      toast.error(message)
    } finally {
      if (!queued) setImporting(false)
    }
  }

  const hasFilters = Boolean(filters.search || filters.tagIds.length || filters.dateFrom || filters.dateTo)
  const loadFailed = Boolean(error && !contacts.length && !loading)
  const columnCount = 4
  const firstContact = paginator.total ? (page - 1) * perPage + 1 : 0
  const lastContact = Math.min(page * perPage, paginator.total)

  return (
    <>
      <PageHeader
        title="Contacts"
        subtitle="Manage contacts, tags and WhatsApp conversations."
        actions={
          <>
            {canExport && <button type="button" className="button button-secondary" onClick={exportContacts} disabled={exporting}><Icon name="download" size={16} /> {exporting ? 'Exporting...' : 'Export Excel'}</button>}
            {canCreate && <button type="button" className="button button-secondary" onClick={() => { setShowImport((current) => !current); setError(''); setNotice('') }}><Icon name="upload" size={16} /> Import contacts</button>}
            {canCreate && <button type="button" className="button button-primary" onClick={startCreate}><Icon name="plus" size={16} /> Add contact</button>}
          </>
        }
      />
      <section className="contacts-stats" aria-label="Contact summary" aria-busy={loading}>
        {[
          { key: 'total', label: 'Total Contacts', icon: 'contacts', value: summary?.total },
          { key: 'conversations', label: 'Contacts With Conversations', icon: 'chat', value: summary?.with_conversation },
          { key: 'recent', label: 'Added Last 7 Days', icon: 'plus', value: summary?.recently_added },
          { key: 'tags', label: 'Contact Tags', icon: 'tag', value: summary?.tags },
        ].map((card) => (
          <article className={`contact-stat-card contact-stat-card--${card.key}`} key={card.key}>
            <span className="stat-icon" aria-hidden="true"><Icon name={card.icon} size={17} /></span>
            <div className="stat-copy">
              <span className="stat-label">{card.label}</span>
              <strong className="stat-value">
                <span className="count-value">
                  {card.value === undefined || card.value === null
                    ? loading ? countLoader() : '—'
                    : card.value.toLocaleString()}
                </span>
              </strong>
            </div>
          </article>
        ))}
      </section>
      {error && !showForm && <div className="alert alert-error">{error}</div>}
      {notice && !showForm && <div className="alert alert-success">{notice}</div>}

      {showImport && (
        <section className="card import-panel">
          <header className="panel-header">
            <h2>Import contacts</h2>
            <button type="button" className="icon-button" onClick={() => setShowImport(false)} aria-label="Close import panel" title="Close import panel"><Icon name="close" size={18} /></button>
          </header>
          <div className="import-panel-body">
            <label className="contacts-file-drop" htmlFor="contact-import-file">
              <Icon name="file" size={22} />
              <strong className="text-truncate">{importFile ? importFile.name : 'Choose a CSV or Excel file'}</strong>
              <span className="muted">.csv, .txt, .xls or .xlsx · max 10,000 rows · 2 MB</span>
              <input id="contact-import-file" className="visually-hidden" type="file" accept=".csv,.txt,.xls,.xlsx" onChange={(event) => setImportFile(event.target.files?.[0] || null)} />
            </label>
            <div className="import-options">
              <label className="checkbox-label" htmlFor="contact-import-dry-run">
                <input id="contact-import-dry-run" type="checkbox" checked={dryRun} onChange={(event) => setDryRun(event.target.checked)} /> Dry run (validate without saving)
              </label>
              <a className="button button-sm button-secondary" href="/api/app/contacts/import-template"><Icon name="download" size={15} /> Download Excel template</a>
            </div>
            <div className="settings-actions">
              <button type="button" className="button button-primary" onClick={uploadImport} disabled={importing || !importFile}>
                {importing && <span className="spinner spinner-sm" />}
                {importing ? 'Importing...' : 'Upload'}
              </button>
            </div>
            <ImportResult result={importResult} />
          </div>
        </section>
      )}

      {showForm && (
        <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !saving) setShowForm(false) }}>
          <div className="contacts-form-dialog" role="dialog" aria-modal="true" aria-labelledby="contact-form-title">
            <header className="panel-header">
              <h2 id="contact-form-title">{editing ? 'Edit contact' : 'New contact'}</h2>
              <button type="button" className="icon-button" onClick={() => setShowForm(false)} disabled={saving} aria-label="Close form" title="Close form"><Icon name="close" size={18} /></button>
            </header>
            <form onSubmit={submit}>
              <div className="contacts-form-body">
                {error && <div className="alert alert-error">{error}</div>}
                <section className="contacts-form-section">
                  <h3>Contact details</h3>
                  <div className="form-grid">
                    <div className="field">
                      <label className="field-label" htmlFor="contact-name">Name</label>
                      <input id="contact-name" className="input" value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} />
                    </div>
                    <div className="field">
                      <label className="field-label" htmlFor="contact-phone">Phone <span className="contacts-required" aria-hidden="true">*</span></label>
                      <input id="contact-phone" className="input" type="tel" required value={form.phone} onChange={(event) => setForm({ ...form, phone: event.target.value })} />
                    </div>
                    <div className="field">
                      <label className="field-label" htmlFor="contact-email">Email</label>
                      <input id="contact-email" className="input" type="email" value={form.email} onChange={(event) => setForm({ ...form, email: event.target.value })} />
                    </div>
                    <div className="field">
                      <label className="field-label" htmlFor="contact-company">Company</label>
                      <input id="contact-company" className="input" value={form.company} onChange={(event) => setForm({ ...form, company: event.target.value })} />
                    </div>
                  </div>
                </section>
                <section className="contacts-form-section">
                  <h3>Tags</h3>
                  <div className="tag-picker">
                    {tags.map((tag) => (
                      <button
                        type="button"
                        key={tag.id}
                        className={`tag-chip${formTagIds.includes(tag.id) ? ' is-selected' : ''}`}
                        style={tagStyle(tag)}
                        aria-pressed={formTagIds.includes(tag.id)}
                        onClick={() => setFormTagIds((current) => current.includes(tag.id) ? current.filter((id) => id !== tag.id) : [...current, tag.id])}
                      >
                        {tag.name}
                      </button>
                    ))}
                    {!tags.length && <span className="muted">No tags available yet.</span>}
                  </div>
                </section>
              </div>
              <footer className="contacts-form-footer">
                <button type="button" className="button button-secondary" onClick={() => setShowForm(false)} disabled={saving}>Cancel</button>
                <button className="button button-primary" disabled={saving}>
                  {saving && <span className="spinner spinner-sm" />}
                  {saving ? 'Saving...' : 'Save contact'}
                </button>
              </footer>
            </form>
          </div>
        </div>
      )}

      <section className="card contacts-card">
        <form className="card-toolbar contacts-toolbar" onSubmit={applyFilters}>
          <div className="contacts-filter-form">
            <label className="search-wrap search-wide" htmlFor="contacts-search">
              <Icon name="search" size={16} />
              <input
                id="contacts-search"
                className="input search-input"
                type="search"
                placeholder="Search name or phone"
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
              />
            </label>
            <div className="field contacts-tag-filter">
              <span className="field-label">Tags</span>
              <details className="contacts-tag-dropdown">
                <summary className="input contacts-dropdown-trigger">
                  <span>{selectedTagIds.length ? `${selectedTagIds.length} selected` : 'All tags'}</span>
                  <Icon name="tag" size={15} />
                </summary>
                <div className="contacts-tag-options">
                  {tags.map((tag) => (
                    <label className="contacts-tag-option" key={tag.id}>
                      <input
                        type="checkbox"
                        checked={selectedTagIds.includes(tag.id)}
                        onChange={() => toggleFilterTag(tag.id)}
                      />
                      <span>{tag.name}</span>
                    </label>
                  ))}
                  {!tags.length && <span className="muted">No tags available.</span>}
                </div>
              </details>
            </div>
            <div className="field contacts-date-filter">
              <label className="field-label" htmlFor="contacts-date-range">Date added</label>
              <select
                id="contacts-date-range"
                className="select"
                value={dateRange}
                onChange={(event) => setDateRange(event.target.value)}
              >
                <option value="">Any time</option>
                <option value="7">Last 7 days</option>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
                <option value="custom">Custom range</option>
              </select>
            </div>
            <button type="submit" className="button button-primary contacts-search-button">
              <Icon name="search" size={15} /> Search
            </button>
            <button type="button" className="button button-secondary contacts-reset-button" onClick={clearFilters}>
              <Icon name="refresh" size={15} /> Reset
            </button>
            {dateRange === 'custom' && (
              <div className="contacts-custom-date-range">
                <label className="field">
                  <span className="field-label">From</span>
                  <input className="input" type="date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} />
                </label>
                <label className="field">
                  <span className="field-label">To</span>
                  <input className="input" type="date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} />
                </label>
              </div>
            )}
          </div>
          <div className="contacts-toolbar-meta">
            <span className="muted contacts-count">{paginator.total.toLocaleString()} contacts</span>
            {hasFilters && <span className="contacts-filter-active">Filters applied</span>}
          </div>
        </form>
        <div className="table-wrap">
          <table className="data-table contacts-table">
            <thead>
              <tr>
                <th scope="col" className="contacts-name-heading">Name</th>
                <th scope="col" className="contacts-phone-heading">Phone Number</th>
                <th scope="col" className="col-tags">Tags</th>
                <th scope="col" className="contacts-actions-heading">Actions</th>
              </tr>
            </thead>
            <tbody>
              {contacts.map((contact) => {
                const phone = contact.phone || contact.phone_normalized || ''
                const visibleTags = (contact.tags || []).slice(0, 2)
                const hiddenTags = Math.max(0, (contact.tags || []).length - visibleTags.length)
                return (
                  <tr key={contact.id}>
                    <td className="contacts-name-cell">
                      <button type="button" className="contact-name-button" onClick={() => setDetailContact(contact)} title={`View ${contactLabel(contact)}`}>
                        <span className={`contact-avatar ${contactAvatarTone(contact)}`} aria-hidden="true">{contactInitial(contact)}</span>
                        <span className="contact-name-text text-truncate">{contact.name || phone || 'Unnamed contact'}</span>
                      </button>
                    </td>
                    <td className="contacts-phone-cell"><span className="text-truncate" title={phone || undefined}>{phone || '—'}</span></td>
                    <td className="col-tags">
                      <div className="contact-tags">
                        {visibleTags.map((tag) => <span className="tag-chip" key={tag.id} style={tagStyle(tag)} title={tag.name}>{tag.name}</span>)}
                        {hiddenTags > 0 && <span className="tag-chip tag-chip-more" title={(contact.tags || []).map((tag) => tag.name).join(', ')}>+{hiddenTags}</span>}
                        {!visibleTags.length && '—'}
                      </div>
                    </td>
                    <td className="contacts-actions-cell">
                      <div className="actions-cell">
                        <button type="button" className="icon-button contacts-action-view" onClick={() => setDetailContact(contact)} aria-label={`View ${contactLabel(contact)}`} title="View contact"><Icon name="eye" size={16} /></button>
                        {hasPermission(user, 'inbox', 'create') && <button type="button" className="icon-button contacts-action-chat" onClick={() => openChat(contact)} aria-label={`Open conversation with ${contactLabel(contact)}`} title="Open conversation"><Icon name="chat" size={16} /></button>}
                        {canUpdate && <button type="button" className="icon-button contacts-action-edit" onClick={() => startEdit(contact)} aria-label={`Edit ${contactLabel(contact)}`} title="Edit contact"><Icon name="edit" size={16} /></button>}
                        {canDelete && <button type="button" className="icon-button is-danger" onClick={() => remove(contact)} aria-label={`Delete ${contactLabel(contact)}`} title="Delete contact"><Icon name="trash" size={16} /></button>}
                      </div>
                    </td>
                  </tr>
                )
              })}
              {loading && (
                <tr>
                  <td className="contacts-loading-status" colSpan={columnCount}>
                    <div className="loading-state loading-state--compact" role="status" aria-label="Loading contacts">
                      <span className="loading-state__ring" aria-hidden="true" />
                      <span className="loading-state__title">Loading Contacts</span>
                    </div>
                  </td>
                </tr>
              )}
              {!loading && !contacts.length && (
                <tr>
                  <td className="table-empty" colSpan={columnCount}>
                    <div className="empty-state">
                      <Icon name={loadFailed ? 'alert' : 'contacts'} size={20} />
                      <strong>{loadFailed ? 'Contacts could not be loaded' : hasFilters ? 'No matching contacts' : 'No contacts yet'}</strong>
                      <p>{loadFailed ? error : hasFilters ? 'Try changing or clearing your filters.' : 'Add your first contact to start tracking conversations.'}</p>
                      {loadFailed && <button type="button" className="button button-sm button-secondary" onClick={loadContacts}><Icon name="refresh" size={15} /> Retry</button>}
                      {!loadFailed && hasFilters && <button type="button" className="button button-sm button-secondary" onClick={clearFilters}>Clear filters</button>}
                      {!loadFailed && !hasFilters && canCreate && <button type="button" className="button button-sm button-primary" onClick={startCreate}><Icon name="plus" size={15} /> Add contact</button>}
                    </div>
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
        <div className="pagination">
          <div className="contacts-pagination-info">
            <span className="muted">{loading ? 'Loading contacts...' : `Showing ${firstContact}–${lastContact} of ${paginator.total.toLocaleString()}`}</span>
            <label className="contacts-page-size">
              <span>Rows</span>
              <select
                className="select"
                aria-label="Rows per page"
                value={perPage}
                onChange={(event) => {
                  setPerPage(Number(event.target.value))
                  setPage(1)
                }}
              >
                {[10, 25, 50].map((size) => <option value={size} key={size}>{size}</option>)}
              </select>
            </label>
          </div>
          <div className="pagination-actions page-controls">
            <button type="button" className="button button-sm button-secondary" disabled={loading || page <= 1} onClick={() => goToPage(page - 1)}>Previous</button>
            <span className="contacts-page-label">Page {paginator.currentPage} of {paginator.lastPage}</span>
            <button type="button" className="button button-sm button-secondary" disabled={loading || page >= paginator.lastPage} onClick={() => goToPage(page + 1)}>Next</button>
          </div>
        </div>
      </section>

      {detailContact && <ContactDetail
        key={detailContact.id}
        initialContact={detailContact}
        readOnly={!canUpdate}
        onClose={() => setDetailContact(null)}
        onEdit={(contact) => { setDetailContact(null); startEdit(contact) }}
        onOpenChat={hasPermission(user, 'inbox', 'create') ? openChat : null}
      />}
      <ConfirmDialog
        open={Boolean(deleteTarget)}
        title="Delete contact?"
        message={deleteTarget ? `${contactLabel(deleteTarget)} and its chat history will be removed. This cannot be undone.` : ''}
        confirmLabel="Delete contact"
        busy={deleting}
        onConfirm={confirmDelete}
        onCancel={() => { if (!deleting) setDeleteTarget(null) }}
      />
    </>
  )
}
