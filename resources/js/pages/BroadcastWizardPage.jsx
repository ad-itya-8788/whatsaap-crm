import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { router } from '@inertiajs/react'
import api, { csrf, getCachedApiResponse, invalidateApiCache } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import TemplatePreview from '../components/templates/TemplatePreview.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { errorMessage } from '../lib/utils.js'
import { extractTemplateVariables, templateButtonParameterLabel, templateButtons, templateMediaType } from '../lib/whatsappPayloads.js'

const STEPS = ['Template', 'Audience', 'Personalize', 'Schedule & send']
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
  const [preview, setPreview] = useState(null)
  const [busy, setBusy] = useState(false)
  const [downloadingRejected, setDownloadingRejected] = useState(false)
  const [importProgress, setImportProgress] = useState(null)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [templateSearch, setTemplateSearch] = useState('')
  const [templateCategory, setTemplateCategory] = useState('')
  const [templateLanguage, setTemplateLanguage] = useState('')

  const loadOptions = useCallback(async ({ background = false, signal, refresh = false } = {}) => {
    if (background) setOptionsRefreshing(true)
    else setOptionsLoading(true)
    setOptionsError('')
    try {
      if (refresh) invalidateApiCache('/api/app/broadcasts/options')
      const { data } = await api.get('/api/app/broadcasts/options', { signal })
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

  const placeholders = useMemo(() => {
    const found = []
    for (const match of String(template?.body_text || '').matchAll(/\{\{(\d+)\}\}/g)) {
      if (!found.includes(match[1])) found.push(match[1])
    }
    return found
  }, [template])
  const hasHeaderVariable = String(template?.header_type).toUpperCase() === 'TEXT' && extractTemplateVariables(template?.header_content).length > 0
  const buttonParams = templateButtons(template)
    .map((button, index) => ({ label: templateButtonParameterLabel(button, index), index }))
    .filter(({ label }) => label)
  const previewValues = useMemo(() => Object.fromEntries(placeholders.map((key) => {
    const config = form.personalization[key] || { source: 'static', value: '' }
    const value = config.source === 'field'
      ? preview?.sample?.[0]?.[config.value] ?? ''
      : config.value
    return [key, String(value)]
  })), [placeholders, form.personalization, preview])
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
    setPreview(null)
    const recipientFieldsChanged = ['type', 'tag_ids', 'exclude_tag_ids', 'phones', 'csv_file']
      .some((key) => Object.prototype.hasOwnProperty.call(patch, key))
    setForm((current) => ({
      ...current,
      audience: {
        ...current.audience,
        ...patch,
        opt_in_confirmed: recipientFieldsChanged ? false : current.audience.opt_in_confirmed,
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

  const buildData = (mode) => {
    const data = new FormData()
    data.append('name', form.name)
    data.append('template_id', form.template_id)
    data.append('send_now', mode === 'send' ? '1' : '0')
    if (mode === 'schedule' && form.scheduled_at) data.append('scheduled_at', new Date(form.scheduled_at).toISOString())

    data.append('audience[type]', form.audience.type)
    form.audience.tag_ids.forEach((id, index) => data.append(`audience[tag_ids][${index}]`, id))
    form.audience.exclude_tag_ids.forEach((id, index) => data.append(`audience[exclude_tag_ids][${index}]`, id))
    data.append('audience[phones]', form.audience.phones)
    if (form.audience.csv_file) data.append('audience[csv_file]', form.audience.csv_file)
    if (form.audience.opt_in_confirmed) data.append('audience[opt_in_confirmed]', '1')

    Object.entries(form.personalization).forEach(([key, config]) => {
      data.append(`personalization[${key}][source]`, config.source)
      data.append(`personalization[${key}][value]`, config.value)
    })
    if (form.header_text.trim()) data.append('personalization[header_text]', form.header_text)
    Object.entries(form.button_params).forEach(([index, value]) => {
      if (value.trim()) data.append(`personalization[button_params][${index}]`, value)
    })

    return data
  }

  const checkAudience = async () => {
    setBusy(true)
    setError('')
    setImportProgress(form.audience.type === 'csv'
      ? { phase: form.audience.csv_file ? 'uploading' : 'processing', percent: 0 }
      : null)
    try {
      const data = new FormData()
      data.append('audience[type]', form.audience.type)
      form.audience.tag_ids.forEach((id, index) => data.append(`audience[tag_ids][${index}]`, id))
      form.audience.exclude_tag_ids.forEach((id, index) => data.append(`audience[exclude_tag_ids][${index}]`, id))
      data.append('audience[phones]', form.audience.phones)
      if (form.audience.csv_file) data.append('audience[csv_file]', form.audience.csv_file)
      const { data: result } = await api.post('/api/app/broadcasts/preview', data, {
        onUploadProgress: (event) => {
          if (form.audience.type !== 'csv' || !form.audience.csv_file) return
          const percent = event.total ? Math.min(100, Math.round((event.loaded / event.total) * 100)) : null
          setImportProgress({
            phase: percent === 100 ? 'processing' : 'uploading',
            percent,
          })
        },
      })
      setPreview(result)
    } catch (requestError) {
      setError(errorMessage(requestError, 'Unable to preview this audience.'))
    } finally {
      setBusy(false)
      setImportProgress(null)
    }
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
    if (!form.name.trim() || !form.template_id) {
      toast.error('Add a name and choose a template first.')
      setStep(mode === 'send' ? 3 : 0)
      return
    }
    if (mode === 'schedule' && !form.scheduled_at) {
      toast.error('Choose a send time first.')
      return
    }
    if (mode !== 'draft' && (!preview || !preview.count)) {
      toast.error('Check the audience and confirm there are eligible contacts before scheduling or sending.')
      setStep(1)
      return
    }
    if (mode !== 'draft' && form.audience.type === 'csv' && !form.audience.opt_in_confirmed) {
      toast.error('Confirm WhatsApp opt-in for every imported recipient before scheduling or sending.')
      setStep(1)
      return
    }
    if (mode === 'send' && !window.confirm(`Send "${form.name}" to ${preview.count} selected recipients now? This will deliver real WhatsApp messages.`)) return

    setSaving(true)
    setError('')
    try {
      await csrf()
      const { data } = await api.post('/api/app/broadcasts', buildData(mode))
      toast.success(mode === 'send' ? 'Broadcast queued for delivery.' : mode === 'schedule' ? 'Broadcast scheduled.' : 'Broadcast saved as a draft.')
      router.visit(`/broadcasts/${data.id}`)
    } catch (requestError) {
      setError(errorMessage(requestError, 'Unable to save this broadcast.'))
    } finally {
      setSaving(false)
    }
  }

  const continueStep = () => {
    if (step === 0 && !template) {
      toast.error('Choose an approved template to continue.')
      return
    }
    if (step === 1 && (!preview || !preview.count)) {
      toast.error('Check the audience and confirm there are eligible contacts before continuing.')
      return
    }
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
    <div className="dash-page">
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
          <li key={label} className={index === step ? 'is-active' : index < step ? 'is-done' : ''} aria-label={`${index + 1}. ${label}`}>
            <span className="bc-step-number">{index < step ? <Icon name="check" size={12} /> : index + 1}</span>
            <span className="bc-step-label">{label}</span>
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
          <div className="bc-step">
            <h2>Select audience</h2>
            <div className="field">
              <label className="field-label" htmlFor="bc-audience-type">Audience source</label>
              <select id="bc-audience-type" className="input" value={form.audience.type} onChange={(event) => setAudience({ type: event.target.value })}>
                <option value="all">All contacts</option>
                <option value="tags">Contacts with tags</option>
                <option value="csv">CSV / pasted numbers</option>
              </select>
            </div>
            <p className="field-hint">Only include contacts whose WhatsApp opt-in has been verified. This workspace does not currently store consent status.</p>

            {form.audience.type === 'tags' ? (
              <div className="field">
                <label className="field-label">Include tags</label>
                <div className="bc-chip-grid">
                  {options.tags.map((tag) => (
                    <label key={tag.id} className={`bc-chip${form.audience.tag_ids.includes(tag.id) ? ' is-active' : ''}`}>
                      <input type="checkbox" checked={form.audience.tag_ids.includes(tag.id)} onChange={() => toggleTag('tag_ids', tag.id)} /> {tag.name}
                    </label>
                  ))}
                </div>
              </div>
            ) : null}

            {form.audience.type === 'csv' ? (
              <div className="form-grid">
                <div className="field field-full">
                  <label className="field-label" htmlFor="bc-phones">Phone numbers</label>
                  <textarea id="bc-phones" className="input" rows="5" placeholder="One number per line" value={form.audience.phones} onChange={(event) => setAudience({ phones: event.target.value })} />
                  <span className="field-hint">Separate numbers with a new line, comma, or semicolon. Include the country calling code for WhatsApp delivery; a leading + is optional. The parser checks 7-15 digits starting with 1-9, so a missing or incorrect country code can pass format validation and still fail delivery.</span>
                </div>
                <div className="field field-full">
                  <div className="bc-csv-template-row">
                    <div className="bc-csv-template-copy">
                      <label className="field-label" htmlFor="bc-csv">Or upload CSV</label>
                      <span className="field-hint">Required header: phone_number (also accepts phone, mobile, whatsapp, number, and common variants). Other columns are optional. Include the country calling code for WhatsApp delivery; + is optional. Format examples: +91 98765 43210 or 919876543210. Invalid examples: 0123456789, 12345, or +91 98765 ABC10. Validation checks 7-15 digits starting with 1-9; it does not verify country codes or delivery eligibility. Preview does not create contacts; saving the draft creates or reuses workspace contacts and recipient mappings, but does not send messages.</span>
                    </div>
                    <a
                      className="button button-secondary button-sm bc-csv-template-download"
                      href={`data:text/csv;charset=utf-8,${encodeURIComponent('phone_number\r\n')}`}
                      download="broadcast-recipients-template.csv"
                    >
                      <Icon name="download" size={14} /> Download CSV template
                    </a>
                  </div>
                  <input id="bc-csv" type="file" accept=".csv,.txt" onChange={onCsvFileChange} />
                  <span className="field-hint">CSV/TXT up to 10 MB. A 10,000-row file is processed on the server in a single streamed pass; the original upload is temporary.</span>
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

            <div className="field">
              <label className="field-label">Exclude tags</label>
              <div className="bc-chip-grid">
                {options.tags.map((tag) => (
                  <label key={tag.id} className={`bc-chip${form.audience.exclude_tag_ids.includes(tag.id) ? ' is-active' : ''}`}>
                    <input type="checkbox" checked={form.audience.exclude_tag_ids.includes(tag.id)} onChange={() => toggleTag('exclude_tag_ids', tag.id)} /> {tag.name}
                  </label>
                ))}
              </div>
            </div>

            <button type="button" className="button button-secondary" onClick={checkAudience} disabled={busy}>{busy ? 'Checking…' : 'Check audience'}</button>
            {preview ? (
              <div className="bc-preview">
                <strong>{preview.count} {preview.count === 1 ? 'recipient' : 'recipients'} ready</strong>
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
                      <span>Excluded <b>{preview.excluded_contacts || 0}</b></span>
                      <span>Final recipients <b>{preview.count}</b></span>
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
                {preview.sample.length ? <span>{preview.sample.map((item) => item.name || item.phone).join(', ')}</span> : null}
              </div>
            ) : null}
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
                <div><dt>Audience</dt><dd>{form.audience.type === 'all' ? 'All contacts' : form.audience.type === 'tags' ? 'Tagged contacts' : 'CSV / pasted numbers'}</dd></div>
                <div><dt>Recipients</dt><dd>{preview?.count ?? 'Check audience first'}</dd></div>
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
              <button type="button" className="button button-secondary" onClick={() => submit('draft')} disabled={saving}>Save draft</button>
              {canSend && <button type="button" className="button button-primary" onClick={() => submit('schedule')} disabled={saving}>{saving ? 'Saving…' : 'Schedule'}</button>}
              {canSend && <button type="button" className="button button-primary" onClick={() => submit('send')} disabled={saving}><Icon name="send" size={14} /> Send now</button>}
            </div>
          </div>
        ) : null}

        <div className="bc-wizard-footer">
          <button type="button" className="button button-secondary" disabled={step === 0} onClick={() => setStep(step - 1)}><Icon name="back" size={14} /> Back</button>
          <button type="button" className="button button-primary" disabled={step === STEPS.length - 1} onClick={continueStep}>Continue <Icon name="arrowRight" size={14} /></button>
        </div>
      </section>
    </div>
  )
}
