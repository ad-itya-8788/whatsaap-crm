import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { router } from '@inertiajs/react'
import api, { csrf, getCachedApiResponse, invalidateApiCache } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import TemplatePreview from '../components/templates/TemplatePreview.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { createIdempotencyKey, errorMessage } from '../lib/utils.js'
import { extractTemplateVariables, templateButtonParameterLabel, templateButtons, templateMediaType } from '../lib/whatsappPayloads.js'

const STEPS = ['Template', 'Audience', 'Personalize', 'Review']
const FIELDS = [
  ['name', 'Name'],
  ['email', 'Email'],
  ['company', 'Company'],
  ['phone', 'Phone'],
]

const blank = {
  name: '',
  template_id: '',
  scheduled_at: '',
  audience: {
    type: 'all',
    tag_ids: [],
    exclude_tag_ids: [],
    phones: '',
    csv_file: null,
    opt_in_confirmed: false,
  },
  personalization: {},
  header_text: '',
  button_params: {},
}

const formatFileSize = (bytes) => bytes < 1024
  ? `${bytes} B`
  : `${(bytes / (1024 * 1024)).toFixed(1)} MB`

const downloadBlob = (blob) => {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'broadcast-rejected-rows.xlsx'
  link.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 0)
}

function audiencePayload({ type, tag_ids, exclude_tag_ids, phones, csv_file, opt_in_confirmed }) {
  return type === 'csv'
    ? { type, exclude_tag_ids, phones, ...(csv_file && { csv_file }), ...(opt_in_confirmed && { opt_in_confirmed: 1 }) }
    : { type: tag_ids.length ? 'tags' : 'all', tag_ids, exclude_tag_ids }
}

function broadcastPayload(payload) {
  if (!payload.audience.csv_file) return payload
  const data = new FormData()
  function append(fields, prefix) {
    Object.entries(fields).forEach(([key, value]) => {
      const name = prefix ? `${prefix}[${key}]` : key
      if (value && typeof value === 'object' && !(value instanceof File)) append(value, name)
      else data.append(name, value)
    })
  }
  append(payload)
  return data
}

function AudienceTagGroup({ title, help, tags, selected, onToggle, excluded, loading }) {
  return (
    <fieldset className={`bc-audience-tags${excluded ? ' is-exclusion' : ''}`}>
      <legend>{title}</legend>
      <p className="field-hint">{help}</p>
      <div className="bc-chip-grid">
        {tags.map((tag) => {
          const active = selected.includes(Number(tag.id))
          return (
            <button key={tag.id} type="button" className={`bc-chip${active ? ' is-active' : ''}`} aria-pressed={active} onClick={() => onToggle(tag.id)}>
              <Icon name={active ? 'check' : 'plus'} size={14} />
              <span>{tag.name}</span>
              <span className="bc-chip-count" aria-label={`${tag.contacts_count} contacts`}>{tag.contacts_count}</span>
            </button>
          )
        })}
        {!tags.length && <span className="field-hint">{loading ? 'Loading tags…' : 'No tags in this workspace.'}</span>}
      </div>
    </fieldset>
  )
}

export default function BroadcastWizardPage() {
  const { user } = useAuth()
  const canSend = hasPermission(user, 'broadcasts', 'send')
  const canManageTemplates = hasPermission(user, 'templates', 'manage')
  const toast = useToast()
  const cachedOptions = getCachedApiResponse('/api/app/broadcasts/options')
  const hasCachedOptions = Boolean(cachedOptions)
  const [options, setOptions] = useState(() => cachedOptions?.data || { templates: [], tags: [] })
  const [optionsLoading, setOptionsLoading] = useState(() => !cachedOptions)
  const [optionsRefreshing, setOptionsRefreshing] = useState(() => Boolean(cachedOptions))
  const [optionsError, setOptionsError] = useState('')
  const [syncingTemplates, setSyncingTemplates] = useState(false)
  const [form, setForm] = useState(blank)
  const [step, setStep] = useState(0)
  const [previewState, setPreviewState] = useState(null)
  const [audiencePage, setAudiencePage] = useState(1)
  const [previewAttempt, setPreviewAttempt] = useState(0)
  const [downloadingRejected, setDownloadingRejected] = useState(false)
  const [importProgress, setImportProgress] = useState(null)
  const [saving, setSaving] = useState(false)
  const submission = useRef(null)
  const submitting = useRef(false)
  const [error, setError] = useState('')
  const [templateSearch, setTemplateSearch] = useState('')
  const [templateCategory, setTemplateCategory] = useState('')
  const [templateLanguage, setTemplateLanguage] = useState('')
  const { type, tag_ids, exclude_tag_ids, phones, csv_file } = form.audience
  const filters = useMemo(() => ({ type, tag_ids, exclude_tag_ids, phones, csv_file }), [type, tag_ids, exclude_tag_ids, phones, csv_file])
  const canPreview = type !== 'csv' || Boolean(phones.trim() || csv_file)
  const audienceActive = step > 0 && canPreview
  const currentPreview = previewState?.filters === filters && previewState?.attempt === previewAttempt ? previewState : null
  const pagePreview = currentPreview?.page === audiencePage ? currentPreview : null
  const preview = currentPreview?.result
  const busy = audienceActive && !pagePreview
  const audienceReady = !busy && !pagePreview?.error && preview?.count > 0

  useEffect(() => {
    if (!audienceActive || pagePreview) return undefined
    const controller = new AbortController()
    const { signal } = controller
    const timer = window.setTimeout(async () => {
      const data = broadcastPayload({ audience: audiencePayload(filters), page: audiencePage })
      if (filters.type === 'csv') {
        setImportProgress({ phase: filters.csv_file ? 'uploading' : 'processing', percent: 0 })
      }
      try {
        const { data: result } = await api.post('/api/app/broadcasts/preview', data, {
          signal,
          onUploadProgress: (event) => {
            if (signal.aborted || filters.type !== 'csv' || !filters.csv_file) return
            const percent = event.total ? Math.min(100, Math.round(event.loaded * 100 / event.total)) : null
            setImportProgress({ phase: percent === 100 ? 'processing' : 'uploading', percent })
          },
        })
        if (signal.aborted) return
        if (result.last_page < audiencePage) {
          setAudiencePage(result.last_page)
          return
        }
        setPreviewState((previous) => ({
          filters,
          page: audiencePage,
          attempt: previewAttempt,
          result,
          firstRecipient: audiencePage === 1 ? result.sample[0] : previous?.firstRecipient,
        }))
      } catch (requestError) {
        if (!signal.aborted) {
          setPreviewState({ filters, page: audiencePage, attempt: previewAttempt, error: errorMessage(requestError, 'Unable to preview this audience.') })
        }
      } finally {
        if (!signal.aborted) setImportProgress(null)
      }
    }, 300)
    return () => {
      window.clearTimeout(timer)
      controller.abort()
    }
  }, [audienceActive, audiencePage, filters, pagePreview, previewAttempt])

  const loadOptions = useCallback(async ({ background = false, signal, refresh = false } = {}) => {
    if (background) setOptionsRefreshing(true)
    else setOptionsLoading(true)
    setOptionsError('')
    try {
      if (refresh) invalidateApiCache('/api/app/broadcasts/options')
      const { data } = await api.get('/api/app/broadcasts/options', { signal, cache: false })
      if (!signal?.aborted) {
        setOptions(data)
        return true
      }
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setOptionsError(errorMessage(requestError, 'Unable to load broadcast templates.'))
      }
    } finally {
      if (!signal?.aborted) {
        setOptionsLoading(false)
        setOptionsRefreshing(false)
      }
    }
    return false
  }, [])

  useEffect(() => {
    const controller = new AbortController()
    loadOptions({ background: hasCachedOptions, signal: controller.signal })
    return () => controller.abort()
  }, [hasCachedOptions, loadOptions])

  const syncTemplates = async () => {
    if (syncingTemplates) return
    setSyncingTemplates(true)
    setOptionsError('')
    try {
      await api.post('/api/app/whatsapp/templates/sync')
      if (!await loadOptions({ background: true, refresh: true })) {
        throw new Error('Templates synced, but the updated template list could not be loaded.')
      }
      toast.success('Templates synced from Meta.')
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to sync templates from Meta.')
      setOptionsError(message)
      toast.error(message)
    } finally {
      setSyncingTemplates(false)
    }
  }

  const template = useMemo(
    () => options.templates.find((item) => String(item.id) === String(form.template_id)),
    [options.templates, form.template_id],
  )
  const mediaType = templateMediaType(template)

  const placeholders = useMemo(() => extractTemplateVariables(template?.body_text).map(String), [template?.body_text])
  const hasHeaderVariable = String(template?.header_type).toUpperCase() === 'TEXT' && extractTemplateVariables(template?.header_content).length > 0
  const buttonParams = templateButtons(template)
    .map((button, index) => ({ label: templateButtonParameterLabel(button, index, template), index }))
    .filter(({ label }) => label)
  const previewValues = useMemo(() => Object.fromEntries(placeholders.map((key) => {
    const config = form.personalization[key] || { source: 'static', value: '' }
    const value = config.source === 'field'
      ? currentPreview?.firstRecipient?.[config.value] ?? ''
      : config.value
    return [key, String(value)]
  })), [placeholders, form.personalization, currentPreview?.firstRecipient])
  const languages = useMemo(
    () => [...new Set(options.templates.map((item) => item.language).filter(Boolean))].sort(),
    [options.templates],
  )
  const filteredTemplates = useMemo(() => {
    const query = templateSearch.trim().toLowerCase()
    return options.templates.filter((item) => (
      (!query || `${item.name} ${item.body_text || ''}`.toLowerCase().includes(query))
      && (!templateCategory || String(item.category || '').toUpperCase() === templateCategory)
      && (!templateLanguage || item.language === templateLanguage)
    ))
  }, [options.templates, templateSearch, templateCategory, templateLanguage])

  const setAudience = (patch) => {
    setAudiencePage(1)
    setImportProgress(null)
    setError('')
    setForm((current) => ({
      ...current,
      audience: {
        ...current.audience,
        ...patch,
        opt_in_confirmed: false,
      },
    }))
  }
  const onCsvFileChange = (event) => {
    const file = event.target.files?.[0] || null
    if (!file) {
      setAudience({ csv_file: null })
      return
    }

    const extension = file.name.split('.').pop()?.toLowerCase()
    if (!['csv', 'txt'].includes(extension) || file.size > 10 * 1024 * 1024) {
      event.target.value = ''
      setAudience({ csv_file: null })
      setError(file.size > 10 * 1024 * 1024
        ? 'The import file must be 10 MB or smaller.'
        : 'Choose a .csv or .txt file.')
      return
    }

    setError('')
    setAudience({ csv_file: file })
  }
  const setPersonalization = (key, patch) => setForm((current) => ({
    ...current,
    personalization: { ...current.personalization, [key]: { ...(current.personalization[key] || { source: 'static', value: '' }), ...patch } },
  }))

  const toggleTag = (field, id) => setAudience({
    [field]: form.audience[field].includes(Number(id))
      ? form.audience[field].filter((item) => item !== Number(id))
      : [...form.audience[field], Number(id)],
  })

  const buildData = (mode, submissionId) => {
    return broadcastPayload({
      name: form.name,
      template_id: form.template_id,
      submission_id: submissionId,
      send_now: mode === 'send' ? 1 : 0,
      ...(mode === 'schedule' && { scheduled_at: new Date(form.scheduled_at).toISOString() }),
      audience: audiencePayload(form.audience),
      personalization: {
        body: form.personalization,
        ...(form.header_text.trim() && { header_text: form.header_text }),
        button_params: Object.fromEntries(Object.entries(form.button_params).filter(([, value]) => value.trim())),
      },
    })
  }

  const downloadRejectedRows = async () => {
    if (downloadingRejected || !preview?.import_summary?.rejected_count) return
    setDownloadingRejected(true)
    try {
      const data = new FormData()
      data.append('audience[type]', 'csv')
      data.append('audience[phones]', form.audience.phones)
      if (form.audience.csv_file) data.append('audience[csv_file]', form.audience.csv_file)
      const { data: file } = await api.post('/api/app/broadcasts/rejected-rows?format=xlsx', data, { responseType: 'blob' })
      downloadBlob(file)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to download rejected rows.'))
    } finally {
      setDownloadingRejected(false)
    }
  }

  const submit = async (mode) => {
    if (submitting.current) return
    if (!form.name.trim() || !form.template_id) {
      toast.error('Add a name and choose a template first.')
      setStep(mode === 'send' ? 3 : 0)
      return
    }
    if (mode === 'schedule' && !form.scheduled_at) {
      toast.error('Choose a send time first.')
      return
    }
    if (!audienceReady) {
      toast.error('Select an audience with eligible recipients.')
      setStep(1)
      return
    }
    if (mode !== 'draft' && form.audience.type === 'csv' && !form.audience.opt_in_confirmed) {
      toast.error('Confirm WhatsApp opt-in for every imported recipient before scheduling or sending.')
      setStep(1)
      return
    }
    if (mode === 'send' && !window.confirm(`Send "${form.name}" to ${preview.count} selected recipients now? This will deliver real WhatsApp messages.`)) return

    if (submission.current?.form !== form || submission.current?.mode !== mode) {
      submission.current = { form, mode, id: createIdempotencyKey() }
    }
    const dataToSubmit = buildData(mode, submission.current.id)
    submitting.current = true
    setSaving(true)
    setError('')
    try {
      await csrf()
      const { data } = await api.post('/api/app/broadcasts', dataToSubmit)
      toast.success(mode === 'send' ? 'Broadcast queued for delivery.' : mode === 'schedule' ? 'Broadcast scheduled.' : 'Broadcast saved as a draft.')
      router.visit(`/broadcasts/${data.id}`)
    } catch (requestError) {
      setError(errorMessage(requestError, 'Unable to save this broadcast.'))
    } finally {
      submitting.current = false
      setSaving(false)
    }
  }

  const continueStep = () => {
    if (step === 0 && !template) {
      toast.error('Choose an approved template to continue.')
      return
    }
    if (step === 1 && !audienceReady) return
    if (step === 2) {
      const missing = placeholders.some((key) => {
        const config = form.personalization[key] || { source: 'static', value: '' }
        return !String(config.value || '').trim()
      }) || (hasHeaderVariable && !form.header_text.trim())
        || buttonParams.some(({ index }) => !String(form.button_params[index] || '').trim())
      if (missing) {
        toast.error('Complete all required template variables before continuing.')
        return
      }
    }
    setStep((current) => Math.min(current + 1, STEPS.length - 1))
  }

  const cancel = () => {
    const hasChanges = form.name.trim() || form.template_id || form.scheduled_at
      || form.audience.type !== blank.audience.type || form.audience.tag_ids.length
      || form.audience.exclude_tag_ids.length || form.audience.phones.trim() || form.audience.csv_file
      || Object.keys(form.personalization).length
    if (hasChanges && !window.confirm('Discard this broadcast draft? Your unsaved changes will be lost.')) return
    router.visit('/broadcasts')
  }

  return (
    <div className="dash-page bc-wizard">
      <header className="dash-header">
        <div>
          <h1>New broadcast</h1>
          <p>Build and send an approved WhatsApp template campaign.</p>
        </div>
        <button type="button" className="button button-secondary" onClick={cancel}>Cancel</button>
      </header>

      {error ? <div className="alert alert-error">{error}</div> : null}
      {optionsError && <div className="alert alert-error">
        <span>{optionsError}</span>
        <button type="button" className="button button-sm button-secondary" onClick={() => loadOptions({ background: Boolean(options.templates.length), refresh: true })}>Retry</button>
      </div>}

      <ol className="bc-steps" aria-label="Broadcast creation progress">
        {STEPS.map((label, index) => (
          <li key={label} className={index === step ? 'is-active' : index < step ? 'is-done' : ''} aria-current={index === step ? 'step' : undefined}>
            <button type="button" disabled={index >= step || saving} onClick={() => setStep(index)}>
              <span className="bc-step-number" aria-hidden="true">{index < step ? <Icon name="check" size={12} /> : index + 1}</span>
              <span className="bc-step-label">{label}</span>
            </button>
          </li>
        ))}
      </ol>

      <section className="dash-card bc-wizard-card">
        {step === 0 ? (
          <div className="bc-step bc-template-step">
            <div className="bc-template-heading">
              <div>
                <h2>Choose an approved template</h2>
                <p className="field-hint">Only approved Meta templates can be sent in a broadcast.</p>
              </div>
              <div className="bc-template-heading-actions">
                <button type="button" className="button button-sm button-secondary" disabled={optionsRefreshing || optionsLoading} onClick={() => loadOptions({ background: Boolean(options.templates.length), refresh: true })}>
                  <Icon name="refresh" size={14} className={optionsRefreshing ? 'bc-action-icon is-spinning' : 'bc-action-icon'} /> {optionsRefreshing ? 'Refreshing…' : 'Refresh'}
                </button>
                {canManageTemplates && <button type="button" className="button button-sm button-secondary" disabled={syncingTemplates || optionsLoading} onClick={syncTemplates}>
                  <Icon name="sync" size={14} className={syncingTemplates ? 'bc-action-icon is-spinning' : 'bc-action-icon'} /> {syncingTemplates ? 'Syncing…' : 'Sync with Meta'}
                </button>}
              </div>
            </div>
            <div className="bc-template-filters">
              <label className="search-wrap">
                <Icon name="search" size={14} />
                <input className="input" type="search" value={templateSearch} onChange={(event) => setTemplateSearch(event.target.value)} placeholder="Search templates" aria-label="Search templates" />
              </label>
              <select className="select" value={templateCategory} onChange={(event) => setTemplateCategory(event.target.value)} aria-label="Filter by template category">
                <option value="">All categories</option>
                {['MARKETING', 'UTILITY', 'AUTHENTICATION'].map((category) => <option key={category} value={category}>{category}</option>)}
              </select>
              <select className="select" value={templateLanguage} onChange={(event) => setTemplateLanguage(event.target.value)} aria-label="Filter by template language">
                <option value="">All languages</option>
                {languages.map((language) => <option key={language} value={language}>{language}</option>)}
              </select>
            </div>
            {optionsLoading && !options.templates.length && <span className="bc-template-load-status" role="status"><span className="bc-inline-loader" aria-hidden="true" /> Loading approved WhatsApp templates…</span>}
            <div className="bc-template-grid" aria-busy={optionsLoading}>
              {optionsLoading && !options.templates.length ? Array.from({ length: 3 }, (_, index) => (
                <div className="bc-template-skeleton" key={`template-skeleton-${index}`} aria-hidden="true">
                  <span /><span /><span />
                </div>
              )) : filteredTemplates.map((item) => {
                const type = templateMediaType(item)
                return (
                  <button
                    key={item.id}
                    type="button"
                    className={`bc-template${String(form.template_id) === String(item.id) ? ' is-active' : ''}`}
                    onClick={() => setForm((current) => String(current.template_id) === String(item.id) ? current : {
                      ...current, template_id: item.id, personalization: {}, header_text: '', button_params: {},
                    })}
                  >
                    <span className="bc-template-meta"><strong>{item.name}</strong>{String(form.template_id) === String(item.id) && <Icon name="checkCircle" size={16} />}</span>
                    <small>{item.category || 'Template'} · {item.language}</small>
                    <p>{item.body_text}</p>
                    <small>{type ? `${type} header${item.header_media_configured ? ' · media ready' : ' · media required'}` : 'Text header'} · {extractTemplateVariables(item.body_text).length} variables</small>
                  </button>
                )
              })}
              {!optionsLoading && options.templates.length > 0 && !filteredTemplates.length && <div className="dash-empty">No templates match these filters.</div>}
              {!optionsLoading && optionsError && !options.templates.length && (
                <div className="bc-template-empty is-error" role="alert">
                  <span className="bc-template-empty-icon"><Icon name="alertCircle" size={22} /></span>
                  <strong>Templates could not be loaded</strong>
                  <p>{optionsError}</p>
                  <button type="button" className="button button-secondary button-sm" onClick={() => loadOptions({ refresh: true })}>Retry loading templates</button>
                </div>
              )}
              {!optionsLoading && !optionsError && !options.templates.length && (
                <div className="bc-template-empty" role="status">
                  <span className="bc-template-empty-icon"><Icon name="template" size={22} /></span>
                  <strong>No approved templates yet</strong>
                  <p>Approve a WhatsApp template in Meta, then sync it here to start your broadcast.</p>
                  <a className="button button-secondary button-sm" href="/templates">Manage templates <Icon name="arrowRight" size={14} /></a>
                </div>
              )}
            </div>
            {template && <div className="bc-template-preview"><TemplatePreview template={template} compact /></div>}
            {optionsRefreshing && <span className="bc-template-refresh-status" role="status"><span className="bc-inline-loader" aria-hidden="true" /> Refreshing approved templates…</span>}
            {mediaType && !template.header_media_configured && (
              <p className="field-hint">If the Meta sample is unavailable, save reusable header media for {template.name} in <a href="/templates" target="_blank" rel="noopener noreferrer">Templates</a> before sending.</p>
            )}
          </div>
        ) : null}

        {step === 1 ? (
          <div className="bc-step bc-audience-step">
            <h2>Select audience</h2>
            <div className="bc-audience-layout">
              <div className="bc-audience-filters">
                <div className="field">
                  <label className="field-label" htmlFor="bc-audience-type">Audience source</label>
                  <select id="bc-audience-type" className="input" value={form.audience.type} onChange={(event) => setAudience({ type: event.target.value })}>
                    <option value="all">Workspace contacts</option>
                    <option value="csv">CSV / pasted numbers</option>
                  </select>
              </div>
                <p className="field-hint">Only message contacts who have opted in to WhatsApp. The CRM does not track individual consent.</p>

                {form.audience.type !== 'csv' && <AudienceTagGroup
                  title="Include tags" help="Use all workspace contacts, or select tags to match any of them."
                  tags={options.tags} selected={form.audience.tag_ids} loading={optionsLoading} onToggle={(id) => toggleTag('tag_ids', id)}
                />}

                {form.audience.type === 'csv' ? (
                  <div className="form-grid">
                    <div className="field field-full">
                      <label className="field-label" htmlFor="bc-phones">Phone numbers</label>
                      <textarea id="bc-phones" className="input" rows="5" placeholder="One number per line" value={form.audience.phones} onChange={(event) => setAudience({ phones: event.target.value })} />
                      <span className="field-hint">Separate numbers with a new line, comma, or semicolon. Include the country code, for example +91 98765 43210.</span>
                    </div>
                    <div className="field field-full">
                      <div className="bc-csv-template-row">
                        <div className="bc-csv-template-copy">
                          <label className="field-label" htmlFor="bc-csv">Or upload CSV</label>
                          <span className="field-hint">Use a phone_number column with country codes. Preview checks formatting. Saving creates or reuses workspace contacts.</span>
                        </div>
                        <a
                          className="button button-secondary button-sm bc-csv-template-download"
                          href={`data:text/csv;charset=utf-8,${encodeURIComponent('phone_number\r\n')}`}
                          download="broadcast-recipients-template.csv"
                        >
                          <Icon name="download" size={14} /> Download CSV template
                        </a>
                      </div>
                      <input id="bc-csv" type="file" accept=".csv,.txt" onChange={onCsvFileChange} onClick={(event) => { event.currentTarget.value = '' }} />
                      <span className="field-hint">CSV or TXT, up to 10 MB.</span>
                      {form.audience.csv_file ? (
                        <div className="bc-import-file">
                          <span>{form.audience.csv_file.name} ({formatFileSize(form.audience.csv_file.size)})</span>
                          <button type="button" className="button button-sm button-secondary" onClick={() => setAudience({ csv_file: null })}>Remove file</button>
                        </div>
                      ) : null}
                      {importProgress ? (
                        <div className="bc-import-progress" role="status" aria-live="polite">
                          <span className="bc-import-spinner" aria-hidden="true" />
                          <div className="bc-import-progress-copy">
                            <strong>{importProgress.phase === 'uploading' ? 'Uploading recipient file…' : 'Validating recipients…'}</strong>
                            {importProgress.phase === 'uploading' && importProgress.percent !== null
                              ? <span>{importProgress.percent}%</span>
                              : <span>Checking rows and removing duplicates</span>}
                            {importProgress.phase === 'uploading' && importProgress.percent !== null ? (
                              <span className="bc-import-progress-track">
                                <span style={{ width: `${importProgress.percent}%` }} />
                              </span>
                            ) : null}
                          </div>
                        </div>
                      ) : null}
                    </div>
                  </div>
                ) : null}

                <AudienceTagGroup
                  title="Exclude tags" help="Contacts with any selected exclusion are removed, even if they match an include tag."
                  tags={options.tags} selected={form.audience.exclude_tag_ids} loading={optionsLoading}
                  onToggle={(id) => toggleTag('exclude_tag_ids', id)} excluded
                />
              </div>

              <section className="bc-preview" aria-labelledby="bc-preview-heading" aria-busy={busy}>
                <h3 id="bc-preview-heading">Audience preview</h3>
                {busy && <div className="bc-audience-status" role="status"><span className="bc-inline-loader" aria-hidden="true" /> Calculating recipients…</div>}
                {pagePreview?.error && <div className="bc-audience-status" role="alert">
                  <span>{pagePreview.error}</span>
                  <button type="button" className="button button-sm button-secondary" onClick={() => setPreviewAttempt((attempt) => attempt + 1)}>Retry</button>
                </div>}
                {!canPreview && <p className="field-hint">Paste phone numbers or upload a CSV to see the audience.</p>}
                {preview && <>
                  <dl className="bc-audience-counts" aria-live="polite">
                    <div><dt>{type === 'csv' ? 'Unique valid numbers' : 'Total contacts'}</dt><dd>{preview.total_contacts.toLocaleString()}</dd></div>
                    {type !== 'csv' && <div><dt>Matched by include filters</dt><dd>{preview.matched_contacts.toLocaleString()}</dd></div>}
                    <div><dt>Excluded</dt><dd>{preview.excluded_contacts.toLocaleString()}</dd></div>
                    <div><dt>Ineligible</dt><dd>{preview.ineligible_contacts.toLocaleString()}</dd></div>
                    <div className="bc-audience-final"><dt>Eligible recipients</dt><dd>{preview.count.toLocaleString()}</dd></div>
                  </dl>
                  {preview.import_summary ? (
                    <div className="bc-import-summary" aria-label="Import validation summary">
                      <strong>Import validation</strong>
                      <div className="bc-import-summary-counts">
                        <span>Uploaded rows <b>{preview.import_summary.total_rows}</b></span>
                        <span>Valid <b>{preview.import_summary.valid}</b></span>
                        <span>Invalid <b>{preview.import_summary.invalid}</b></span>
                        <span>Duplicates <b>{preview.import_summary.duplicates}</b></span>
                        <span>Empty <b>{preview.import_summary.empty}</b></span>
                        <span>Existing contacts <b>{preview.existing_contacts}</b></span>
                        <span>New contacts <b>{preview.new_contacts}</b></span>
                      </div>
                      {preview.import_summary.invalid_examples?.length ? (
                        <ul className="bc-import-invalid-list">
                          {preview.import_summary.invalid_examples.map((item, index) => (
                            <li key={`${item.source}-${item.row}-${index}`}>
                              {item.source}, row {item.row}: {item.reason}
                            </li>
                          ))}
                        </ul>
                      ) : null}
                      {preview.import_summary.rejected_count > 0 ? (
                        <button
                          type="button"
                          className="button button-sm button-secondary"
                          onClick={downloadRejectedRows}
                          disabled={downloadingRejected}
                        >
                          {downloadingRejected ? 'Preparing rejected rows…' : `Download rejected rows (${preview.import_summary.rejected_count})`}
                        </button>
                      ) : null}
                    </div>
                  ) : null}
                  {form.audience.type === 'csv' && preview.count > 0 && (
                    <label className="bc-opt-in-confirm">
                      <input
                        type="checkbox"
                        checked={form.audience.opt_in_confirmed}
                        onChange={(event) => setForm((current) => ({
                          ...current,
                          audience: { ...current.audience, opt_in_confirmed: event.target.checked },
                        }))}
                      />
                      <span>
                        I confirm all {preview.count} imported recipient{preview.count === 1 ? '' : 's'} have explicitly opted in to WhatsApp messages. Importing or saving this draft does not mark contacts as opted in.
                      </span>
                    </label>
                  )}
                  {preview.count === 0 && <p className="field-hint">No eligible recipients. Adjust the filters or check the phone numbers.</p>}
                  {pagePreview?.result?.sample?.length > 0 && <ul className="bc-recipient-preview" aria-label="Recipients on this page">
                    {preview.sample.map((item) => (
                      <li key={item.id ?? item.phone}>
                        <strong>{item.name || 'Unnamed contact'}</strong>
                        <span>{item.phone}</span>
                      </li>
                    ))}
                  </ul>}
                  {preview.last_page > 1 && (
                    <div className="bc-audience-pagination page-controls">
                      <button type="button" className="button button-secondary button-sm" disabled={busy || audiencePage <= 1} onClick={() => setAudiencePage((page) => page - 1)}>Previous</button>
                      <span>Page {audiencePage} of {preview.last_page}</span>
                      <button type="button" className="button button-secondary button-sm" disabled={busy || audiencePage >= preview.last_page} onClick={() => setAudiencePage((page) => page + 1)}>Next</button>
                    </div>
                  )}
                </>}
              </section>
            </div>
          </div>
        ) : null}

        {step === 2 ? (
          <div className="bc-step">
            <h2>Personalize variables</h2>
            <p className="field-hint">Map each template placeholder to a contact field or a fixed value.</p>
            <div className="bc-personalize-layout">
              <div className="bc-personalize-fields">
                {placeholders.map((key) => {
                  const config = form.personalization[key] || { source: 'static', value: '' }
                  return (
                    <div className="bc-variable" key={key}>
                      <strong>{`{{${key}}}`}</strong>
                      <select className="input" value={config.source} onChange={(event) => setPersonalization(key, { source: event.target.value, value: '' })}>
                        <option value="static">Fixed value</option>
                        <option value="field">Contact field</option>
                      </select>
                      {config.source === 'field' ? (
                        <select className="input" value={config.value} onChange={(event) => setPersonalization(key, { value: event.target.value })}>
                          <option value="">Select…</option>
                          {FIELDS.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                        </select>
                      ) : (
                        <input className="input" value={config.value} onChange={(event) => setPersonalization(key, { value: event.target.value })} placeholder="Value" />
                      )}
                    </div>
                  )
                })}
                {hasHeaderVariable && (
                  <div className="field">
                    <label className="field-label" htmlFor="bc-header-text">Header variable</label>
                    <input id="bc-header-text" className="input" value={form.header_text} onChange={(event) => setForm({ ...form, header_text: event.target.value })} />
                  </div>
                )}
                {buttonParams.map(({ label, index }) => (
                  <div className="field" key={index}>
                    <label className="field-label" htmlFor={`bc-button-${index}`}>{label}</label>
                    <input id={`bc-button-${index}`} className="input" value={form.button_params[index] || ''} onChange={(event) => setForm({
                      ...form, button_params: { ...form.button_params, [index]: event.target.value },
                    })} />
                  </div>
                ))}
                {placeholders.length === 0 && !hasHeaderVariable && buttonParams.length === 0 && <div className="dash-empty">This template has no variables.</div>}
              </div>
              {template && <TemplatePreview template={template} compact values={previewValues} headerText={hasHeaderVariable ? form.header_text : undefined} />}
            </div>
          </div>
        ) : null}

        {step === 3 ? (
          <div className="bc-step">
            <h2>{canSend ? 'Review, schedule & send' : 'Review & save draft'}</h2>
            <div className="bc-review-grid">
              <dl className="bc-review-details">
                <div><dt>Broadcast name</dt><dd>{form.name || 'Not set'}</dd></div>
                <div><dt>Template</dt><dd>{template?.name || 'Not selected'}{template?.language ? ` · ${template.language}` : ''}</dd></div>
                <div><dt>Audience</dt><dd>{type === 'csv' ? 'CSV / pasted numbers' : tag_ids.length ? 'Tagged contacts' : 'Workspace contacts'}</dd></div>
                <div><dt>Recipients</dt><dd>{preview?.count ?? 'Audience unavailable'}</dd></div>
                {preview?.new_contacts > 0 && <div><dt>New contacts on save</dt><dd>{preview.new_contacts}</dd></div>}
                {form.scheduled_at && <div><dt>Scheduled time</dt><dd>{new Date(form.scheduled_at).toLocaleString()}</dd></div>}
              </dl>
              {template && <TemplatePreview template={template} compact values={previewValues} headerText={hasHeaderVariable ? form.header_text : undefined} />}
            </div>
            <div className="form-grid">
              <div className="field field-full">
                <label className="field-label" htmlFor="bc-name">Campaign name</label>
                <input id="bc-name" className="input" value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} placeholder="e.g. Diwali offer" />
              </div>
              {canSend && <div className="field field-full">
                <label className="field-label" htmlFor="bc-schedule">Send later (optional)</label>
                <input id="bc-schedule" className="input" type="datetime-local" value={form.scheduled_at} onChange={(event) => setForm({ ...form, scheduled_at: event.target.value })} />
              </div>}
            </div>
            {canSend && <div className="bc-send-note">
              <Icon name="alertCircle" size={16} />
              <span>Sending queues real WhatsApp template messages. If you set a time, a queue worker and scheduler must be running.</span>
            </div>}
            <div className="settings-actions">
              <button type="button" className="button button-secondary" onClick={() => submit('draft')} disabled={saving || !audienceReady}>Save draft</button>
              {canSend && <button type="button" className="button button-primary" onClick={() => submit('schedule')} disabled={saving || !audienceReady}>{saving ? 'Saving…' : 'Schedule'}</button>}
              {canSend && <button type="button" className="button button-primary" onClick={() => submit('send')} disabled={saving || !audienceReady}><Icon name="send" size={14} /> Send now</button>}
            </div>
          </div>
        ) : null}

        <div className="bc-wizard-footer">
          <button type="button" className="button button-secondary" disabled={step === 0 || saving} onClick={() => setStep(step - 1)}><Icon name="back" size={14} /> Back</button>
          {step < STEPS.length - 1 && <button type="button" className="button button-primary" disabled={(step === 0 && !template) || (step === 1 && !audienceReady)} onClick={continueStep}>Continue <Icon name="arrowRight" size={14} /></button>}
        </div>
      </section>
    </div>
  )
}
