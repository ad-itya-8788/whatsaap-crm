import PageControls from '../components/common/PageControls.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useAuth } from '../context/AuthContext.jsx'
import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { router, usePage } from '@inertiajs/react'
import { usePageLocation } from '../lib/navigation.js'
import api, { getCachedApiResponse } from '../api/client.js'
import PageHeader from '../components/common/PageHeader.jsx'
import Icon from '../components/common/Icon.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import { createIdempotencyKey, errorMessage, extractList, placeholders, relativeTime } from '../lib/utils.js'
import TemplateCard from '../components/templates/TemplateCard.jsx'
import TemplatePreview from '../components/templates/TemplatePreview.jsx'
import { templateButtonParameterLabel, templateButtons, templateMediaAccept, templateMediaType } from '../lib/whatsappPayloads.js'

const TemplatePreviewModal = lazy(() => import('../components/templates/TemplatePreviewModal.jsx'))

function visitTemplates(href, options) {
  router.visit(href, options)
}

const blankForm = () => ({
  name: '',
  category: 'UTILITY',
  language: 'en_US',
  body_text: '',
  header_type: '',
  header_text: '',
  header_file: null,
  header_handle: '',
  storedPreview: '',
  footer_text: '',
  buttons: [],
  headerSamples: {},
  authentication: { add_security_recommendation: true, code_expiration_minutes: '', buttonText: 'Copy code' },
  unsupported: [],
  variables: [],
})

const mediaHeaderTypes = Object.keys(templateMediaAccept)
const categories = ['UTILITY', 'MARKETING', 'AUTHENTICATION']

const statuses = {
  DRAFT: 'Draft',
  APPROVED: 'Approved',
  PENDING: 'Pending',
  IN_REVIEW: 'In review',
  PENDING_REVIEW: 'Pending review',
  PENDING_DELETION: 'Pending deletion',
  PENDING_DELETE: 'Pending deletion',
  REJECTED: 'Rejected',
  DISAPPROVED: 'Rejected',
  PAUSED: 'Paused',
}

const pendingStatuses = new Set(['PENDING', 'IN_REVIEW', 'PENDING_REVIEW', 'PENDING_DELETION', 'PENDING_DELETE'])
const rejectedStatuses = new Set(['REJECTED', 'DISAPPROVED'])

function templateStatus(template) {
  return String(template?.approval_status || template?.status || 'PENDING').toUpperCase()
}

function canEditDraft(template) {
  return !template.meta_template_id && ['DRAFT', 'REJECTED', 'DISAPPROVED'].includes(templateStatus(template))
}

function templateActionError(error, fallback) {
  const message = errorMessage(error, fallback)
  const meta = error.response?.data?.meta_error
  if (!meta) return message
  const reference = [meta.code && `code ${meta.code}`, meta.subcode && `subcode ${meta.subcode}`, meta.fbtrace_id && `trace ${meta.fbtrace_id}`].filter(Boolean)
  return [message, meta.details !== message && meta.details, reference.length > 0 && `Meta ${reference.join(', ')}.`].filter(Boolean).join(' ')
}

function isPendingStatus(status) {
  return pendingStatuses.has(status)
}

function isRejectedStatus(status) {
  return rejectedStatuses.has(status)
}

function statusTone(status) {
  if (status === 'APPROVED') return 'approved'
  if (isPendingStatus(status)) return 'pending'
  if (isRejectedStatus(status)) return 'rejected'
  if (status === 'PAUSED') return 'paused'
  if (status === 'DRAFT') return 'draft'
  return 'neutral'
}

function variableRows(body, source = {}) {
  const keys = placeholders(body)
  const samples = Array.isArray(source?.[0]) ? source[0] : source

  return keys.map((key, index) => {
    const value = Array.isArray(samples)
      ? samples[/^[1-9]\d*$/.test(key) ? Number(key) - 1 : index]
      : samples[key] ?? samples[`{{${key}}}`]

    return { key, value: value == null ? '' : String(value) }
  })
}

function formFromTemplate(template) {
  const headerType = String(template.header_type || '').toUpperCase()
  const buttons = templateButtons(template).map((button) => typeof button === 'string' ? { type: 'QUICK_REPLY', text: button } : button)
  const authentication = template.sample_values?._authentication
  const unsupported = [...(template.sample_values?._unsupported || [])]
  if (template.category === 'AUTHENTICATION' && buttons.some((button) =>
    (button.type === 'OTP' && button.otp_type !== 'COPY_CODE') || !['OTP', 'URL'].includes(button.type))) {
    unsupported.push('authentication buttons')
  }

  return {
    name: template.name || '',
    category: String(template.category || 'UTILITY').toUpperCase(),
    language: template.language || 'en_US',
    body_text: template.body_text || '',
    header_type: headerType,
    header_text: template.header_content || '',
    header_file: null,
    header_handle: /^[0-9]+::\S{8,}$/.test(template.header_handle || '') ? template.header_handle : '',
    storedPreview: template.header_preview_url || template.header_media_preview_url || template.header_media_url || '',
    footer_text: template.footer_text || '',
    buttons,
    headerSamples: template.sample_values?._header || {},
    authentication: { add_security_recommendation: authentication?.add_security_recommendation ?? true,
      code_expiration_minutes: authentication?.code_expiration_minutes ?? '', buttonText: buttons[0]?.text || 'Copy code' },
    unsupported,
    variables: variableRows(template.body_text || '', template.sample_values || {}),
  }
}

export default function TemplatesPage() {
  const { pathname, search } = usePageLocation()
  const { templateId, templateEditor, branding, templateLanguages = ['en_US'] } = usePage().props
  const revisionId = new URLSearchParams(search).get('revision')
  const isEditor = pathname !== '/templates' && (templateEditor === 'create' || pathname === '/templates/create' || Boolean(templateId))
  const editorRoute = templateId ? `edit:${templateId}` : `create:${revisionId || ''}`
  const { user } = useAuth()
  const permissions = {
    create: hasPermission(user, 'templates', 'create'),
    update: hasPermission(user, 'templates', 'edit'),
    delete: hasPermission(user, 'templates', 'delete'),
    manage: hasPermission(user, 'templates', 'manage'),
    send: hasPermission(user, 'templates', 'send'),
  }
  const [templates, setTemplates] = useState([])
  const [contacts, setContacts] = useState([])
  const [contactsState, setContactsState] = useState('idle')
  const [contactsAttempt, setContactsAttempt] = useState(0)
  const [revisionSource, setRevisionSource] = useState(null)
  const [editorSource, setEditorSource] = useState(null)
  const [facets, setFacets] = useState({})
  const [nextTemplateCursor, setNextTemplateCursor] = useState(null)
  const [previousTemplateCursor, setPreviousTemplateCursor] = useState(null)
  const [templatePage, setTemplatePage] = useState(1)
  const [loadingMoreTemplates, setLoadingMoreTemplates] = useState(false)
  const templateRequest = useRef(null)
  const [form, setForm] = useState(blankForm)
  const [editingId, setEditingId] = useState(null)
  const canManage = editingId != null ? permissions.update : permissions.create
  const [query, setQuery] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [categoryFilter, setCategoryFilter] = useState('')
  const [languageFilter, setLanguageFilter] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const editorErrorRef = useRef(null)
  const actionPending = useRef(false)
  const [sendTarget, setSendTarget] = useState(null)
  const [sendContact, setSendContact] = useState('')
  const [sendValues, setSendValues] = useState({})
  const [sendHeaderText, setSendHeaderText] = useState('')
  const [sendHeaderFile, setSendHeaderFile] = useState(null)
  const [sendButtonParams, setSendButtonParams] = useState({})
  const [headerPreviewUrl, setHeaderPreviewUrl] = useState('')
  const [deleteTarget, setDeleteTarget] = useState(null)
  const panelRequest = useRef(null)
  const mediaUploadRequest = useRef(null)
  const [panelLoading, setPanelLoading] = useState('')
  const [previewTarget, setPreviewTarget] = useState(null)
  const sendAttempt = useRef(null)
  const [loadedEditorRoute, setLoadedEditorRoute] = useState('')
  const editorReady = isEditor && loadedEditorRoute === editorRoute

  const load = useCallback(async ({ cursor = null, page = 1, force = false } = {}) => {
    if (isEditor || (page > 1 && templateRequest.current)) return
    templateRequest.current?.abort()
    const controller = new AbortController()
    templateRequest.current = controller
    const params = {
      per_page: 30, view: 'card', cursor: cursor || undefined, search: query || undefined,
      category: categoryFilter || undefined, language: languageFilter || undefined, status: statusFilter || undefined,
    }
    const cached = !cursor && !force && getCachedApiResponse('/api/app/whatsapp/templates', { params })
    if (cached) {
      setTemplates(extractList(cached.data))
      setNextTemplateCursor(cached.data.next_cursor)
      setPreviousTemplateCursor(null)
      setTemplatePage(1)
      setFacets(cached.data.facets || {})
    }
    setLoading(!cursor && !cached && !force)
    setLoadingMoreTemplates(Boolean(cursor))
    setError('')
    try {
      const { data } = await api.get('/api/app/whatsapp/templates', { params, signal: controller.signal, cache: !force })
      if (controller.signal.aborted) return
      const rows = extractList(data)
      setTemplates(rows)
      setNextTemplateCursor(data.next_cursor)
      setPreviousTemplateCursor(data.prev_cursor)
      setTemplatePage(page)
      if (!cursor) setFacets(data.facets || {})
    } catch (requestError) {
      if (!controller.signal.aborted && requestError.code !== 'ERR_CANCELED') {
        setError(errorMessage(requestError, 'Unable to load message templates.'))
      }
    } finally {
      if (templateRequest.current === controller) {
        templateRequest.current = null
        setLoading(false)
        setLoadingMoreTemplates(false)
      }
    }
  }, [isEditor, query, categoryFilter, languageFilter, statusFilter])

  useEffect(() => {
    void load()
    return () => {
      templateRequest.current?.abort()
      templateRequest.current = null
    }
  }, [load])

  const sendPanelOpen = Boolean(sendTarget)
  useEffect(() => {
    if (isEditor || !permissions.send || !sendPanelOpen) return
    const controller = new AbortController()
    setContactsState('loading')
    api.get('/api/app/whatsapp/template-contacts', { signal: controller.signal })
      .then(({ data }) => {
        if (controller.signal.aborted) return
        setContacts(extractList(data))
        setContactsState('ready')
      })
      .catch(() => {
        if (!controller.signal.aborted) setContactsState('error')
      })
    return () => controller.abort()
  }, [isEditor, permissions.send, sendPanelOpen, contactsAttempt])

  const statusIds = useMemo(() => templates.filter((item) => isPendingStatus(templateStatus(item)) || item.meta_template_id)
    .slice(0, 100).map(({ id }) => id).join(','), [templates])
  useEffect(() => {
    if (isEditor || !statusIds) return
    let request
    const refresh = async () => {
      if (document.hidden || request || templateRequest.current || actionPending.current) return
      const controller = new AbortController()
      request = controller
      try {
        const { data } = await api.get('/api/app/whatsapp/templates', {
          params: { status_ids: statusIds.split(',') }, signal: controller.signal, cache: false, timeout: 8000,
        })
        if (controller.signal.aborted || actionPending.current || templateRequest.current) return
        const updates = new Map(extractList(data).map((row) => [String(row.id), row]))
        setTemplates((current) => {
          let changed = false
          const next = current.map((row) => {
            const update = updates.get(String(row.id))
            if (!update || ['status', 'meta_template_id', 'rejection_reason', 'quality_score', 'submission_error']
              .every((key) => row[key] === update[key])) return row
            changed = true
            return { ...row, ...update, approval_status: update.status }
          })
          return changed ? next : current
        })
      } catch {
        // Explicit sync still reports failures, and a transient status check retries on the next tick.
      } finally {
        request = null
      }
    }
    const timer = window.setInterval(refresh, 30000)
    document.addEventListener('visibilitychange', refresh)
    return () => {
      window.clearInterval(timer)
      document.removeEventListener('visibilitychange', refresh)
      request?.abort()
    }
  }, [isEditor, statusIds])

  useEffect(() => {
    const timer = window.setTimeout(() => setQuery(searchInput.trim()), 200)
    return () => window.clearTimeout(timer)
  }, [searchInput])

  useEffect(() => {
    if (!isEditor) {
      setLoadedEditorRoute('')
      setEditingId(null)
      return
    }
    setRevisionSource(null)
    setEditorSource(null)

    const sourceId = templateId || revisionId
    if (!sourceId) {
      setLoadedEditorRoute(editorRoute)
      setForm(blankForm())
      setEditingId(null)
      setSendTarget(null)
      setLoading(false)
      setError('')
      setNotice('')
      return
    }

    const controller = new AbortController()
    setLoading(true)
    setError('')
    api.get(`/api/app/whatsapp/templates/${encodeURIComponent(sourceId)}`, {
      signal: controller.signal, params: revisionId && !templateId ? { revision: true } : undefined,
    }).then(({ data: template }) => {
      if (controller.signal.aborted) return
      if (templateId && !canEditDraft(template)) {
        setError('Create a revision to edit a template managed by Meta.')
        visitTemplates('/templates', { replace: true })
        return
      }
      setLoadedEditorRoute(editorRoute)
      if (revisionId && !templateId) setRevisionSource(template)
      setForm(revisionId && !templateId ? { ...formFromTemplate(template), name: template.revision_name } : formFromTemplate(template))
      setEditingId(templateId ? template.id : null)
      if (templateId) setEditorSource(template)
      setSendTarget(null)
      setNotice('')
    }).catch((failure) => {
      if (controller.signal.aborted) return
      setError(errorMessage(failure, 'Unable to load this template.'))
    }).finally(() => { if (!controller.signal.aborted) setLoading(false) })
    return () => controller.abort()
  }, [editorRoute, isEditor, revisionId, templateId])

  useEffect(() => {
    if (!form.header_file || !['IMAGE', 'VIDEO'].includes(form.header_type)) {
      setHeaderPreviewUrl('')
      return undefined
    }

    const url = URL.createObjectURL(form.header_file)
    setHeaderPreviewUrl(url)
    return () => URL.revokeObjectURL(url)
  }, [form.header_file, form.header_type])

  useEffect(() => () => panelRequest.current?.abort(), [isEditor])

  useEffect(() => {
    setBusy((current) => current === 'header-media' ? '' : current)
    return () => {
      if (!mediaUploadRequest.current) return
      mediaUploadRequest.current.abort()
      mediaUploadRequest.current = null
      actionPending.current = false
    }
  }, [editorRoute, isEditor])


  function replaceTemplate(next, previous = null) {
    if (!next?.id && !previous?.id) return
    const id = next?.id ?? previous.id
    if (templateRequest.current) {
      templateRequest.current.abort()
      templateRequest.current = null
      setLoading(false)
      setLoadingMoreTemplates(false)
    }
    const matches = (item, withStatus = true) => {
      if (!item) return false
      const term = query.toLowerCase()
      const status = templateStatus(item)
      const statusMatches = !statusFilter || statusFilter === status
        || (statusFilter === 'PENDING' && isPendingStatus(status))
        || (statusFilter === 'REJECTED' && isRejectedStatus(status))
      return (!withStatus || statusMatches)
        && (!categoryFilter || item.category === categoryFilter)
        && (!languageFilter || item.language === languageFilter)
        && (!term || String(item.name).toLowerCase().includes(term) || String(item.body_text || '').toLowerCase().includes(term))
    }
    setTemplates((current) => {
      const existing = current.find((item) => item.id === id)
      if (!existing && (previous || !matches(next))) return current
      const remaining = current.filter((item) => item.id !== id)
      return matches(next) ? [next, ...remaining] : remaining
    })
    setPreviewTarget((current) => current?.id === id ? next : current)
    setSendTarget((current) => current?.id === id ? next : current)
    setFacets((current) => {
      const adjust = (counts, before, after) => {
        if (!counts) return counts
        const nextCounts = { ...counts }
        for (const [item, delta] of [[before, -1], [after, 1]]) {
          if (!item) continue
          const status = templateStatus(item)
          const group = status === 'APPROVED' ? 'approved' : isPendingStatus(status) ? 'pending' : isRejectedStatus(status) ? 'rejected' : null
          nextCounts.total = Math.max(0, (nextCounts.total || 0) + delta)
          if (group) nextCounts[group] = Math.max(0, (nextCounts[group] || 0) + delta)
        }
        return nextCounts
      }
      return { ...current,
        summary: adjust(current.summary, previous, next),
        tabs: adjust(current.tabs, matches(previous, false) ? previous : null, matches(next, false) ? next : null),
      }
    })
  }

  const run = async (key, action, successMessage, onSuccess) => {
    if (actionPending.current) return false
    actionPending.current = true
    setBusy(key)
    setFieldErrors({})
    setError('')
    setNotice('')
    try {
      const result = await action()
      onSuccess?.(result?.data)
      if (key.startsWith('submit-') && result?.data?.status === 'REJECTED') {
        const message = result.data.rejection_reason || 'Meta rejected the template.'
        setError(message)
        return false
      }
      if (key.startsWith('send-') && result?.data?.status === 'failed') {
        sendAttempt.current = null
        setError(result.data.error_details || 'The template was not sent. Check the failed message in Inbox before retrying.')
        return false
      }
      setNotice(typeof successMessage === 'function' ? successMessage(result?.data) : successMessage)
      if (key === 'sync') await load({ force: true })
      return true
    } catch (requestError) {
      setFieldErrors(requestError.response?.data?.errors || {})
      const message = templateActionError(requestError, 'Unable to complete the request.')
      setError(message)
      if (isEditor) window.requestAnimationFrame(() => editorErrorRef.current?.focus())
      return false
    } finally {
      actionPending.current = false
      setBusy('')
    }
  }

  const sampleValues = useMemo(() => form.variables.reduce((values, row) => {
    if (row.key) values[row.key] = row.value || ''
    return values
  }, {}), [form.variables])

  const authenticationOnly = form.category === 'AUTHENTICATION'
  const headerVariables = form.header_type === 'TEXT' ? placeholders(form.header_text) : []
  const bodyLimit = form.header_type || form.footer_text || form.buttons.length ? 1024 : 4096
  const fieldIssue = (key) => fieldErrors[key]?.[0]
  const complete = authenticationOnly
    ? Boolean(form.authentication.buttonText.trim())
    : form.body_text.trim() && form.body_text.length <= bodyLimit
      && (form.header_type !== 'TEXT' || form.header_text.trim())
      && form.buttons.every((button) => (button.type === 'COPY_CODE' || button.text?.trim())
        && (button.type !== 'URL' || (button.url?.trim() && (!button.url.includes('{{') || button.example?.[0]?.trim())))
        && (button.type !== 'PHONE_NUMBER' || /^\+[1-9]\d{6,14}$/.test(button.phone_number || ''))
        && (button.type !== 'COPY_CODE' || button.example?.[0]?.trim()))

  const summary = facets.summary || { total: 0, approved: 0, pending: 0, rejected: 0 }
  const categoryOptions = [...new Set([...categories, ...(facets.categories || [])])]
  const languageOptions = [...new Set(['en_US', ...(facets.languages || [])])]
  const tabCounts = { all: facets.tabs?.total || 0, ...facets.tabs }
  const filteredTemplates = templates

  const activePreview = useMemo(() => {
    if (!previewTarget) return null
    const row = templates.find((item) => item.id === previewTarget.id)
    if (!row || previewTarget.card_preview) return row || previewTarget
    return { ...previewTarget, status: row.status, approval_status: row.approval_status,
      meta_template_id: row.meta_template_id, rejection_reason: row.rejection_reason, quality_score: row.quality_score }
  }, [previewTarget, templates])
  const sendMediaType = templateMediaType(sendTarget)
  const hasSendHeaderText = String(sendTarget?.header_type).toUpperCase() === 'TEXT' && placeholders(sendTarget?.header_content).length > 0

  const statusTabs = [
    { label: 'All Templates', value: '', count: tabCounts.all },
    { label: 'Approved', value: 'APPROVED', count: tabCounts.approved },
    { label: 'Pending', value: 'PENDING', count: tabCounts.pending },
    { label: 'Rejected', value: 'REJECTED', count: tabCounts.rejected },
  ]

  const summaryCards = [
    { label: 'Total Templates', value: summary.total, icon: 'template', tone: 'primary' },
    { label: 'Approved Templates', value: summary.approved, icon: 'checkCircle', tone: 'success' },
    { label: 'Pending Review', value: summary.pending, icon: 'clock', tone: 'warning' },
    { label: 'Rejected Templates', value: summary.rejected, icon: 'alertCircle', tone: 'danger' },
  ]

  const emptyState = !summary.total
    ? { title: 'No templates yet', description: 'Create a template or sync from Meta to get started.' }
    : statusFilter === 'APPROVED' && !summary.approved
      ? { title: 'No approved templates', description: 'Submit a draft for review or sync approved templates from Meta.' }
      : { title: 'No matching templates', description: 'Try a different search or filter.' }

  const updateVariable = (key, value) => {
    setForm((current) => ({
      ...current,
      variables: current.variables.map((row) => row.key === key ? { ...row, value } : row),
    }))
  }

  const updateBody = (body_text) => {
    setForm((current) => {
      const currentValues = current.variables.reduce((values, row) => {
        values[row.key] = row.value
        return values
      }, {})

      return {
        ...current,
        body_text,
        variables: variableRows(body_text, currentValues),
      }
    })
  }

  const addVariable = () => {
    setForm((current) => {
      const keys = placeholders(current.body_text)
      const numericKeys = keys.map(Number).filter(Number.isInteger)
      let nextIndex = Math.max(0, ...numericKeys) + 1
      const named = keys.some((key) => !/^\d+$/.test(key))
      let nextKey = named ? 'variable_' + (keys.length + 1) : String(nextIndex)
      while (keys.includes(nextKey)) {
        nextIndex += 1
        nextKey = named ? 'variable_' + (keys.length + nextIndex) : String(nextIndex)
      }
      const separator = current.body_text && !/\s$/.test(current.body_text) ? ' ' : ''

      return {
        ...current,
        body_text: `${current.body_text}${separator}{{${nextKey}}}`,
        variables: [...current.variables, { key: String(nextKey), value: '' }],
      }
    })
  }

  const openNewTemplate = () => {
    closePreview()
    setSendTarget(null)
    router.push({
      url: '/templates/create',
      component: 'TemplatesPage',
      props: (current) => ({ ...current, templateId: null, templateEditor: 'create', errors: {} }),
      preserveState: true,
    })
  }

  const openEdit = (template) => {
    closePreview()
    visitTemplates(`/templates/${encodeURIComponent(template.id)}/edit`)
  }

  const createRevision = (template) => {
    if (!permissions.create) return
    closePreview()
    visitTemplates(`/templates/create?revision=${encodeURIComponent(template.id)}`)
  }

  const closePreview = () => {
    panelRequest.current?.abort()
    setPanelLoading('')
    setPreviewTarget(null)
  }

  async function loadPanelTemplate(template, panel, onReady) {
    panelRequest.current?.abort()
    if (!template.card_preview) {
      setPanelLoading('')
      onReady(template)
      return
    }
    const controller = new AbortController()
    panelRequest.current = controller
    setPanelLoading(panel)
    try {
      const { data } = await api.get(`/api/app/whatsapp/templates/${encodeURIComponent(template.id)}`, { signal: controller.signal })
      if (!controller.signal.aborted) onReady(data)
    } catch (failure) {
      if (!controller.signal.aborted) setError(templateActionError(failure, 'Unable to load this template. Please try again.'))
    } finally {
      if (panelRequest.current === controller) {
        panelRequest.current = null
        setPanelLoading('')
      }
    }
  }

  const openPreview = (template) => {
    setPreviewTarget(template)
    setError('')
    setNotice('')
    void loadPanelTemplate(template, 'preview', setPreviewTarget)
  }

  const clearFilters = () => {
    setSearchInput('')
    setQuery('')
    setCategoryFilter('')
    setLanguageFilter('')
    setStatusFilter('')
  }

  const saveTemplate = async (event) => {
    event.preventDefault()
    if (!editorReady || !canManage || !complete || form.unsupported.length || busy || actionPending.current) return
    const headerData = form.header_type === 'TEXT'
      ? { type: 'TEXT', text: form.header_text.trim(), samples: Object.fromEntries(headerVariables.map((key) => [key, form.headerSamples[key]])) }
      : mediaHeaderTypes.includes(form.header_type)
        ? { type: form.header_type, handle: form.header_handle }
        : null
    const payload = {
      name: form.name.trim(),
      category: form.category,
      language: form.language,
      body_text: authenticationOnly ? null : form.body_text.trim(),
      header_data: authenticationOnly ? null : headerData,
      footer_text: authenticationOnly ? null : form.footer_text.trim() || null,
      buttons: authenticationOnly
        ? [{ type: 'OTP', otp_type: 'COPY_CODE', text: form.authentication.buttonText.trim() }]
        : form.buttons,
      sample_values: authenticationOnly ? {} : sampleValues,
      ...(authenticationOnly ? { authentication: {
        add_security_recommendation: form.authentication.add_security_recommendation,
        code_expiration_minutes: form.authentication.code_expiration_minutes === '' ? null : Number(form.authentication.code_expiration_minutes),
      } } : {}),
    }
    const isEditing = editingId !== null
    const done = await run(
      isEditing ? `update-${editingId}` : 'create',
      () => isEditing
        ? api.patch(`/api/app/whatsapp/templates/${editingId}`, payload)
        : api.post('/api/app/whatsapp/templates', payload),
      isEditing ? 'Template updated.' : 'Template created. Submit it to Meta for review.',
      (template) => replaceTemplate(template, isEditing ? editorSource : null),
    )
    if (done) {
      setForm(blankForm())
      setEditingId(null)
      visitTemplates('/templates')
    }
  }

  const uploadHeader = async (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file || !canManage || actionPending.current) return

    const controller = new AbortController()
    mediaUploadRequest.current = controller
    const type = form.header_type
    const payload = new FormData()
    payload.append('type', type)
    payload.append('file', file)
    actionPending.current = true
    setBusy('header-media')
    setError('')
    setNotice('')
    try {
      const { data } = await api.post('/api/app/whatsapp/templates/media', payload, {
        signal: controller.signal, timeout: 100000,
      })
      if (controller.signal.aborted) return
      setForm((current) => current.header_type === type ? { ...current, header_file: file, header_handle: data.handle } : current)
      setNotice('Header media uploaded to Meta.')
    } catch (requestError) {
      if (!controller.signal.aborted) setError(templateActionError(requestError, 'Unable to upload template media.'))
    } finally {
      if (mediaUploadRequest.current === controller) {
        mediaUploadRequest.current = null
        actionPending.current = false
        setBusy('')
      }
    }
  }

  const sync = () => {
    if (!permissions.manage) return Promise.resolve(false)
    return run('sync', () => api.post('/api/app/whatsapp/templates/sync'), 'Templates synced from Meta.')
  }

  const uploadPreview = (template, file) => {
    const payload = new FormData()
    payload.append('file', file)
    return run(
      `preview-${template.id}`,
      () => api.post(`/api/app/whatsapp/templates/${template.id}/preview`, payload),
      'Template preview image saved.',
      (saved) => replaceTemplate(saved, template),
    )
  }

  const saveHeaderMedia = async (template, payload) => {
    const { data } = await api.post(`/api/app/whatsapp/templates/${template.id}/header-media`, payload)
    replaceTemplate(data, template)
  }

  const submitTemplate = (template) => {
    if (!permissions.manage) return Promise.resolve(false)
    return run(
      `submit-${template.id}`,
      () => api.post(`/api/app/whatsapp/templates/${template.id}/submit`),
      `Template "${template.name}" submitted to Meta.`,
      (submitted) => replaceTemplate(submitted, template),
    )
  }

  const deleteTemplate = (template) => {
    if (!permissions.delete) return
    setError('')
    setNotice('')
    closePreview()
    setDeleteTarget(template)
  }

  const confirmDelete = async () => {
    if (!deleteTarget) return
    const template = deleteTarget
    const done = await run(`delete-${template.id}`, async () => {
      await api.delete(`/api/app/whatsapp/templates/${template.id}`)
      if (editingId === template.id) {
        setForm(blankForm())
        setEditingId(null)
        visitTemplates('/templates')
      }
    }, 'Template deleted.', () => replaceTemplate(null, template))
    if (done) setDeleteTarget(null)
  }

  const openSend = (template) => {
    setError('')
    setNotice('')
    void loadPanelTemplate(template, 'send', openSendForm)
  }

  function openSendForm(template) {
    const initial = Object.fromEntries(variableRows(template.body_text, template.sample_values || {})
      .map(({ key, value }) => [key, value]))
    setPreviewTarget(null)
    setSendTarget(template)
    setSendContact('')
    setSendValues(initial)
    setSendHeaderText('')
    setSendHeaderFile(null)
    setSendButtonParams({})
    sendAttempt.current = null
    setError('')
    setNotice('')
  }

  const sendTemplate = async () => {
    if (!permissions.send) return
    if (!sendTarget) {
      setError('Choose a template before sending.')
      return
    }
    if (!sendContact) {
      setError('Choose a contact before sending this template.')
      return
    }
    if (Object.values(sendValues).some((value) => !String(value).trim()) || (hasSendHeaderText && !sendHeaderText.trim())) {
      setError('Fill every body and header variable before sending.')
      return
    }
    if (templateButtons(sendTarget).some((button, index) =>
      templateButtonParameterLabel(button, index, sendTarget)
      && !String(sendButtonParams[index] || (button.type === 'COPY_CODE' ? [].concat(button.example ?? '')[0] : '') || '').trim())) {
      setError('Fill the required button values before sending.')
      return
    }
    const request = {
      templateId: sendTarget.id,
      contactId: sendContact,
      variables: sendValues,
      headerText: sendHeaderText,
      buttonParams: sendButtonParams,
      headerFile: sendHeaderFile
        ? `${sendHeaderFile.name}:${sendHeaderFile.size}:${sendHeaderFile.lastModified}`
        : '',
    }
    const signature = JSON.stringify(request)
    if (!sendAttempt.current || sendAttempt.current.signature !== signature) {
      sendAttempt.current = { signature, key: createIdempotencyKey() }
    }

    const fields = {
      contact_id: sendContact,
      variables: sendValues,
      header_text: sendHeaderText || undefined,
      button_params: sendButtonParams,
      idempotency_key: sendAttempt.current.key,
    }
    let sendPayload = fields
    if (sendHeaderFile) {
      sendPayload = new FormData()
      for (const [key, value] of Object.entries(fields)) {
        if (value == null) continue
        if (typeof value === 'object') {
          for (const [index, entry] of Object.entries(value)) sendPayload.append(`${key}[${index}]`, entry)
        } else {
          sendPayload.append(key, value)
        }
      }
      sendPayload.append('header_file', sendHeaderFile)
    }

    const done = await run(
      `send-${sendTarget.id}`,
      () => api.post(`/api/app/whatsapp/templates/${sendTarget.id}/send`, sendPayload),
      (message) => ['queued', 'sending'].includes(message?.status) ? 'Template queued. Track delivery in Inbox.'
        : 'Template send status is available in Inbox.',
    )
    if (done) {
      sendAttempt.current = null
      setSendTarget(null)
    }
  }

  return (
    <>
      <PageHeader
        title={isEditor ? (editingId ? 'Edit template' : 'Create template') : 'Message Templates'}
        subtitle={isEditor
          ? revisionSource
            ? `Create a new draft based on ${revisionSource.name}; it will need Meta approval.`
            : 'Create your template and preview it as you work.'
          : 'Create, review, and send WhatsApp message templates.'}
        actions={isEditor ? (
          <button type="button" className="button button-secondary" onClick={() => visitTemplates('/templates')}>
            Back to templates
          </button>
        ) : (
          <>
            {permissions.manage && <button
              type="button"
              className={`button button-secondary${busy === 'sync' ? ' button-loading' : ''}`}
              onClick={sync}
              disabled={busy === 'sync'}
            >
              <Icon name="sync" size={16} /> {busy === 'sync' ? 'Syncing...' : 'Sync from Meta'}
            </button>}
            {permissions.create && <button type="button" className="button button-primary" onClick={openNewTemplate}>
              <Icon name="plus" size={16} /> New Template
            </button>}
          </>
        )}
      />
      {error && <div ref={editorErrorRef} className="alert alert-error" role="alert" tabIndex={-1}>{error}</div>}
      {notice && <div className="alert alert-success" role="status">{notice}</div>}
      {panelLoading === 'send' && <div className="alert" role="status">Loading template for sending?</div>}

      {!isEditor && (
        <div className="template-summary" aria-label="Template summary">
          {summaryCards.map((card) => (
            <article className={`template-stat tone-${card.tone}`} key={card.label}>
              <span className={`template-stat-icon tone-${card.tone}`}><Icon name={card.icon} size={18} /></span>
              <div className="template-stat-copy">
                <span className="template-stat-label">{card.label}</span>
                <strong className="template-stat-value">{card.value}</strong>
              </div>
            </article>
          ))}
        </div>
      )}

      <div className={`templates-layout${isEditor ? ' template-editor-layout' : ''}${sendTarget && !isEditor ? ' has-send-target' : ''}${activePreview && !isEditor ? ' has-preview' : ''}`}>
        {!isEditor && (
          <section className="card template-library">
            <header className="panel-header template-library-header">
              <h2>Template library <span className="template-count">{summary.total}</span></h2>
            </header>
            <div className="template-tabs-wrap">
              <div className="tabs template-status-tabs" role="tablist" aria-label="Filter templates by status">
                {statusTabs.map((tab) => (
                  <button
                    type="button"
                    role="tab"
                    aria-selected={statusFilter === tab.value}
                    key={tab.label}
                    className={`tab template-status-tab${statusFilter === tab.value ? ' is-active' : ''}`}
                    onClick={() => setStatusFilter(tab.value)}
                  >
                    {tab.label}<span className="tab-count">{tab.count}</span>
                  </button>
                ))}
              </div>
            </div>
            <div className="template-tools">
              <label className="search-wrap">
                <Icon name="search" size={16} />
                <input
                  className="input search-input"
                  type="search"
                  value={searchInput}
                  onChange={(event) => setSearchInput(event.target.value)}
                  placeholder="Search name or message..."
                  aria-label="Search templates"
                />
              </label>
              <select className="select" value={categoryFilter} onChange={(event) => setCategoryFilter(event.target.value)} aria-label="Filter by category">
                <option value="">All categories</option>
                {categoryOptions.map((category) => <option value={category} key={category}>{category}</option>)}
              </select>
              <select className="select" value={languageFilter} onChange={(event) => setLanguageFilter(event.target.value)} aria-label="Filter by language">
                <option value="">All languages</option>
                {languageOptions.map((language) => <option value={language} key={language}>{language}</option>)}
              </select>
              <div className="template-tools-actions">
                {(query || categoryFilter || languageFilter || statusFilter) && (
                  <button type="button" className="button button-sm button-ghost" onClick={clearFilters}>
                    Clear filters
                  </button>
                )}
              </div>
            </div>
            <div className="template-list">
              {loading && (
                <div className="loading-state loading-state--compact" role="status" aria-label="Loading message templates">
                  <span className="loading-state__ring" aria-hidden="true" />
                  <span className="loading-state__title">Loading Message Templates</span>
                </div>
              )}
              {!loading && !!filteredTemplates.length && (
                <div className="template-card-grid">
                  {filteredTemplates.map((template) => {
                    const status = templateStatus(template)
                    return (
                      <TemplateCard
                        key={template.id}
                        template={template}
                        statusLabel={statuses[status] || status}
                        statusTone={statusTone(status)}
                        permissions={permissions}
                        busy={busy}
                        isEditing={editingId === template.id}
                        onPreview={openPreview}
                        onSend={openSend}
                        onRevision={createRevision}
                        onSubmit={submitTemplate}
                        onEdit={openEdit}
                        onDelete={deleteTemplate}
                      />
                    )
                  })}
                </div>
              )}
              {!loading && !filteredTemplates.length && (
                <div className="empty-state">
                  <Icon name="template" size={20} />
                  <strong>{emptyState.title}</strong>
                  <p>{emptyState.description}</p>
                </div>
              )}
            </div>
            {!loading && templates.length > 0 && (
              <div className="template-list-footer">
                Showing {filteredTemplates.length} of {(statusFilter ? tabCounts[statusFilter.toLowerCase()] : tabCounts.all) ?? summary.total} templates
                <PageControls label="Template pages" page={templatePage} busy={loadingMoreTemplates}
                  onPrevious={templatePage > 1 ? () => load({ cursor: templatePage === 2 ? null : previousTemplateCursor, page: templatePage - 1 }) : undefined}
                  onNext={nextTemplateCursor ? () => load({ cursor: nextTemplateCursor, page: templatePage + 1 }) : undefined} />
              </div>
            )}
          </section>
        )}

        {!isEditor && activePreview && (
          <Suspense fallback={<div className="loading-state loading-state--compact" role="status">Opening preview?</div>}>
            <TemplatePreviewModal
              template={activePreview}
              statusLabel={statuses[templateStatus(activePreview)] || templateStatus(activePreview)}
              statusTone={statusTone(templateStatus(activePreview))}
              permissions={permissions}
              busy={busy}
              templates={templates}
              activeId={activePreview.id}
              onSelect={openPreview}
              businessName={branding?.name || 'Aayojan AI Ping'}
              businessLogo={branding?.icon || branding?.logo || ''}
              onClose={closePreview}
              onSend={openSend}
              onRevision={createRevision}
              onSubmit={submitTemplate}
              onEdit={openEdit}
              onDelete={deleteTemplate}
              detailsLoading={panelLoading === 'preview'}
              actionError={error}
              onUploadPreview={uploadPreview}
              onSaveHeaderMedia={saveHeaderMedia}
            />
          </Suspense>
        )}

        {editorReady && (
          <div className="template-editor-preview">
            <TemplatePreview
              name={form.name}
              category={form.category}
              language={form.language}
              body={authenticationOnly ? 'Your verification code is {{1}}.' : form.body_text}
              header={authenticationOnly ? '' : form.header_text}
              headerValues={form.headerSamples}
              footer={authenticationOnly && form.authentication.code_expiration_minutes ? `This code expires in ${form.authentication.code_expiration_minutes} minutes.` : authenticationOnly ? '' : form.footer_text}
              values={authenticationOnly ? { 1: '123456' } : sampleValues}
              mediaType={authenticationOnly ? '' : form.header_type}
              mediaUrl={headerPreviewUrl || form.storedPreview}
              mediaName={form.header_file?.name || (form.header_handle ? 'Previously uploaded media' : '')}
              buttons={authenticationOnly ? [{ type: 'OTP', text: form.authentication.buttonText }] : form.buttons}
            />
          </div>
        )}
        <div className="template-side">
          {isEditor && !editorReady && loading && (
            <div className="loading-state loading-state--compact" role="status">
              <span className="loading-state__ring" aria-hidden="true" />
              <span className="loading-state__title">Loading template</span>
            </div>
          )}
          {editorReady && (
          <section className="card template-form">
            <header className="panel-header template-form-header">
              <div>
                <h2>{editingId ? 'Edit template' : 'Create template'}</h2>
                <p>{editingId ? `Editing ${form.name}` : 'Build and preview your WhatsApp message.'}</p>
              </div>
              {editingId && <span className="badge badge-pending">Draft changes</span>}
            </header>
            <form onSubmit={saveTemplate}>
              {form.unsupported.length > 0 && <p className="alert alert-error">This template contains components the editor cannot recreate: {form.unsupported.join(', ')}.</p>}
              {Object.keys(fieldErrors).length > 0 && <ul className="alert alert-error" role="alert">
                {Object.entries(fieldErrors).map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
              </ul>}
              <section className="template-form-section">
                <h3>Template details</h3>
                <div className="form-grid">
                  <div className="field">
                    <label className="field-label" htmlFor="template-name">Template name</label>
                    <input
                      id="template-name"
                      className="input"
                      required
                      pattern="[a-z0-9_]+"
                      maxLength={255}
                      aria-invalid={Boolean(fieldIssue('name'))}
                      title="Use lowercase letters, numbers, and underscores only."
                      value={form.name}
                      onChange={(event) => setForm({ ...form, name: event.target.value })}
                    />
                  </div>
                  <div className="field">
                    <label className="field-label" htmlFor="template-category">Category</label>
                    <select id="template-category" className="select" value={form.category} onChange={(event) => setForm({ ...form, category: event.target.value })}>
                      {categories.map((category) => <option value={category} key={category}>{category}</option>)}
                    </select>
                  </div>
                  <div className="field">
                    <label className="field-label" htmlFor="template-language">Language</label>
                    <select id="template-language" className="select" value={form.language} onChange={(event) => setForm({ ...form, language: event.target.value })}>
                      {[...new Set([...templateLanguages, form.language])].map((code) => <option key={code} value={code}>{code}</option>)}
                    </select>
                  </div>
                  {!authenticationOnly && <>
                  <div className="field">
                    <label className="field-label" htmlFor="template-header-type">Header type <span className="muted">(optional)</span></label>
                    <select
                      id="template-header-type"
                      className="select"
                      value={form.header_type}
                      disabled={busy === 'header-media'}
                      onChange={(event) => setForm((current) => ({
                        ...current,
                        header_type: event.target.value,
                        header_text: '',
                        header_file: null,
                        header_handle: '',
                        storedPreview: '',
                        headerSamples: {},
                      }))}
                    >
                      <option value="">No header</option>
                      <option value="TEXT">Text</option>
                      <option value="IMAGE">Image</option>
                      <option value="VIDEO">Video</option>
                      <option value="DOCUMENT">Document</option>
                    </select>
                  </div>
                  {form.header_type === 'TEXT' && (
                    <div className="field field-full">
                      <label className="field-label" htmlFor="template-header-text">Header text</label>
                      <input id="template-header-text" className="input" maxLength="60" value={form.header_text} onChange={(event) => setForm({ ...form, header_text: event.target.value })} />
                      <span className="field-hint">{form.header_text.length}/60</span>
                      {headerVariables.map((key) => <label key={key} className="field">
                        <span className="field-label">{`Header sample for {{${key}}}`}</span>
                        <input className="input" maxLength={255} value={form.headerSamples[key] || ''}
                          onChange={(event) => setForm({ ...form, headerSamples: { ...form.headerSamples, [key]: event.target.value } })} />
                      </label>)}
                    </div>
                  )}
                  {mediaHeaderTypes.includes(form.header_type) && (
                    <div className="field field-full template-media-upload">
                      <label className="field-label" htmlFor="template-header-file">{form.header_type.toLowerCase()} header media</label>
                      <input
                        id="template-header-file"
                        className="input"
                        type="file"
                        accept={templateMediaAccept[form.header_type]}
                        onChange={uploadHeader}
                        disabled={busy === 'header-media' || !canManage}
                      />
                      <span className="field-hint">
                        {busy === 'header-media' ? 'Uploading to Meta...' : 'Upload an approval sample before submitting to Meta.'}
                      </span>
                      {(form.header_file || form.header_handle) && (
                        <div className="template-media-preview">
                          {headerPreviewUrl && form.header_type === 'IMAGE'
                            ? <img src={headerPreviewUrl} alt="Selected header" />
                            : headerPreviewUrl && form.header_type === 'VIDEO'
                              ? <video src={headerPreviewUrl} controls />
                              : <Icon name={form.header_type.toLowerCase()} size={20} />}
                          <span>{form.header_file?.name || 'Previously uploaded Meta media'}</span>
                          {form.header_file && (
                            <button
                              type="button"
                              className="icon-button"
                              aria-label="Remove header file" title="Remove header file"
                              onClick={() => setForm((current) => ({ ...current, header_file: null, header_handle: '' }))}
                            >
                              <Icon name="close" size={15} />
                            </button>
                          )}
                        </div>
                      )}
                    </div>
                  )}
                  </>}
                </div>
              </section>

              {authenticationOnly ? <section className="template-form-section">
                <h3>Authentication</h3>
                <p>Meta generates the message and optional expiry notice. This editor supports OTP Copy Code.</p>
                <label className="field"><span className="field-label">Copy button label</span>
                  <input className="input" required maxLength={25} value={form.authentication.buttonText}
                    onChange={(event) => setForm({ ...form, authentication: { ...form.authentication, buttonText: event.target.value } })} />
                </label>
                <label><input type="checkbox" checked={Boolean(form.authentication.add_security_recommendation)}
                  onChange={(event) => setForm({ ...form, authentication: { ...form.authentication, add_security_recommendation: event.target.checked } })} /> Include security guidance</label>
                <label className="field"><span className="field-label">Code expiry in minutes (optional)</span>
                  <input className="input" type="number" min={1} max={90} value={form.authentication.code_expiration_minutes ?? ''}
                    onChange={(event) => setForm({ ...form, authentication: { ...form.authentication, code_expiration_minutes: event.target.value } })} />
                </label>
              </section> : <>
              <section className="template-form-section">
                <h3>Message content</h3>
                <div className="field">
                  <label className="field-label" htmlFor="template-body">Message body</label>
                  <textarea id="template-body" className="textarea" rows="4" maxLength={bodyLimit} required aria-invalid={Boolean(fieldIssue('body_text'))} value={form.body_text} onChange={(event) => updateBody(event.target.value)} />
                  <span className="field-hint">{form.body_text.length}/{bodyLimit}. Use {'{{1}}'} or {'{{student_name}}'} consistently.</span>
                </div>
                <div className="form-grid">
                  <div className="field">
                    <label className="field-label" htmlFor="template-footer">Footer <span className="muted">(optional)</span></label>
                    <input id="template-footer" className="input" maxLength="60" value={form.footer_text} onChange={(event) => setForm({ ...form, footer_text: event.target.value })} />
                  </div>
                </div>
                <div className="field">
                  <span className="field-label">Buttons</span>
                  {form.buttons.map((button, index) => {
                    const change = (next) => setForm({ ...form, buttons: form.buttons.map((row, i) => i === index ? { ...row, ...next } : row) })
                    return <div key={index} className="form-grid">
                      <label className="field"><span className="field-label">Button {index + 1} type</span>
                        <select className="select" value={button.type} onChange={(event) => change({ type: event.target.value, example: [] })}>
                          {Array.from(new Set(['QUICK_REPLY', 'URL', 'PHONE_NUMBER', 'COPY_CODE', button.type])).filter(Boolean).map((type) => <option key={type}>{type}</option>)}
                        </select>
                      </label>
                      {button.type !== 'COPY_CODE' && <label className="field"><span className="field-label">Button label</span>
                        <input className="input" required maxLength={25} value={button.text || ''} onChange={(event) => change({ text: event.target.value })} />
                      </label>}
                      {button.type === 'URL' && <label className="field"><span className="field-label">{'Website URL (optional {{1}} suffix)'}</span>
                        <input className="input" required value={button.url || ''} onChange={(event) => change({ url: event.target.value })} />
                      </label>}
                      {button.type === 'PHONE_NUMBER' && <label className="field"><span className="field-label">International phone number</span>
                        <input className="input" type="tel" required value={button.phone_number || ''} onChange={(event) => change({ phone_number: event.target.value })} />
                      </label>}
                      {(button.type === 'COPY_CODE' || (button.type === 'URL' && button.url?.includes('{{'))) && <label className="field">
                        <span className="field-label">{button.type === 'COPY_CODE' ? 'Example coupon code' : 'Complete example URL'}</span>
                        <input className="input" required maxLength={button.type === 'COPY_CODE' ? 15 : 2000}
                          value={typeof button.example === 'string' ? button.example : button.example?.[0] || ''} onChange={(event) => change({ example: [event.target.value] })} />
                      </label>}
                      <button type="button" className="button button-sm button-secondary" onClick={() => setForm({ ...form, buttons: form.buttons.filter((_, i) => i !== index) })}>Remove button {index + 1}</button>
                    </div>
                  })}
                  <button type="button" className="button button-sm button-secondary" disabled={form.buttons.length >= 10} onClick={() => setForm({ ...form, buttons: [...form.buttons, { type: 'QUICK_REPLY', text: '' }] })}>Add button</button>
                </div>
              </section>

              <section className="variables-editor">
                <div className="variables-head">
                  <div>
                    <strong>Variables &amp; sample values</strong>
                    <p>Meta uses these values to review your template.</p>
                  </div>
                  <button type="button" className="button button-sm button-secondary" onClick={addVariable} disabled={!canManage}><Icon name="plus" size={14} /> Add variable</button>
                </div>
                {form.variables.length ? form.variables.map((row) => (
                  <div className="var-row" key={row.key}>
                    <span className="variable-token">{`{{${row.key}}}`}</span>
                    <input className="input" maxLength={255} placeholder={row.key === '1' ? 'Sample name' : 'Sample value'} aria-label={`Sample value for variable ${row.key}`} value={row.value} onChange={(event) => updateVariable(row.key, event.target.value)} />
                  </div>
                )) : <p className="variables-empty">Add a placeholder to the body to provide its sample value.</p>}
              </section>

              </>}
              <div className="template-form-actions">
                {editingId && <button type="button" className="button button-secondary" onClick={() => visitTemplates('/templates')}>Cancel edit</button>}
                <button
                  className="button button-primary"
                  type="submit"
                  disabled={
                    busy === 'create'
                    || busy === `update-${editingId}`
                    || busy === 'header-media'
                    || !canManage
                    || !complete || form.unsupported.length > 0
                  }
                >
                  {busy === 'create' || busy === `update-${editingId}`
                    ? 'Saving...'
                    : editingId ? 'Update template' : 'Save draft'}
                </button>
              </div>
            </form>
          </section>
          )}

          {!isEditor && sendTarget && (
            <section className="card send-panel">
              <header className="panel-header">
                <h2>Send “{sendTarget.name}”</h2>
                <button type="button" className="icon-button" onClick={() => setSendTarget(null)} aria-label="Close send panel" title="Close send panel"><Icon name="close" size={18} /></button>
              </header>
              <div className="send-panel-body">
                <div className="field">
                  <label className="field-label" htmlFor="send-contact">Contact</label>
                  <select id="send-contact" className="select" value={sendContact} onChange={(event) => setSendContact(event.target.value)}>
                    <option value="">{contactsState === 'loading' ? 'Loading contacts...' : 'Choose a contact'}</option>
                    {contacts.map((contact) => (
                      <option key={contact.id} value={contact.id}>{contact.name && contact.phone ? `${contact.name} · ${contact.phone}` : contact.name || contact.phone}</option>
                    ))}
                  </select>
                  {contactsState === 'error' && <button type="button" className="button button-sm button-secondary"
                    onClick={() => setContactsAttempt((attempt) => attempt + 1)}>Retry loading contacts</button>}
                  {contactsState === 'ready' && !contacts.length && <span className="field-hint">No available contacts.</span>}
                </div>
                {sendMediaType && (
                  <div className="field template-media-upload">
                    <label className="field-label" htmlFor="send-template-header">
                      {sendTarget.header_media_configured ? 'Replace header for this send (optional)' : 'Header file'}
                    </label>
                    <input
                      key={sendTarget.id}
                      id="send-template-header"
                      className="input"
                      type="file"
                      accept={templateMediaAccept[sendMediaType]}
                      aria-describedby="send-template-header-hint"
                      onChange={(event) => setSendHeaderFile(event.target.files?.[0] || null)}
                    />
                    <span id="send-template-header-hint" className="field-hint">
                      {sendTarget.header_media_configured
                        ? 'The saved header will be used automatically.'
                        : 'Attach a file for this message or save a reusable header.'}
                    </span>
                    {!sendTarget.header_media_configured && (
                      <button type="button" className="button button-sm button-secondary" onClick={() => openPreview(sendTarget)}>
                        Set up reusable header
                      </button>
                    )}
                  </div>
                )}
                {hasSendHeaderText && (
                  <div className="field">
                    <label className="field-label" htmlFor="send-header-text">Header variable</label>
                    <input id="send-header-text" className="input" value={sendHeaderText} onChange={(event) => setSendHeaderText(event.target.value)} />
                  </div>
                )}
                {error && <div className="alert alert-error" role="alert">{error}</div>}
                <div className="send-vars">
                  {placeholders(sendTarget.body_text).map((key) => (
                    <div className="field" key={key}>
                      <label className="field-label" htmlFor={`send-var-${key}`}>{'{{'}{key}{'}}'}</label>
                      <input id={`send-var-${key}`} className="input" value={sendValues[key] || ''} onChange={(event) => setSendValues({ ...sendValues, [key]: event.target.value })} />
                    </div>
                  ))}
                </div>
                {templateButtons(sendTarget).map((button, index) => {
                  const label = templateButtonParameterLabel(button, index, sendTarget)
                  if (!label) return null
                  return (
                    <div className="field" key={index}>
                      <label className="field-label" htmlFor={`send-button-${index}`}>{label}</label>
                      <input id={`send-button-${index}`} className="input" value={sendButtonParams[index] || ''} onChange={(event) => setSendButtonParams({ ...sendButtonParams, [index]: event.target.value })} />
                    </div>
                  )
                })}
                <button type="button" className="button button-primary" onClick={sendTemplate} disabled={!sendContact || busy === `send-${sendTarget.id}` || !permissions.send}>
                  {busy === `send-${sendTarget.id}` ? 'Sending...' : 'Send template'}
                </button>
              </div>
            </section>
          )}
        </div>
      </div>

      <ConfirmDialog
        open={Boolean(deleteTarget)}
        title="Delete message template?"
        message={deleteTarget && <>
          {deleteTarget.name} will be removed from the template library.
          {error && <span className="alert alert-error" role="alert">{error}</span>}
        </>}
        confirmLabel="Delete template"
        busy={busy.startsWith('delete-')}
        onConfirm={confirmDelete}
        onCancel={() => setDeleteTarget(null)}
      />
    </>
  )
}
