import { useCallback, useEffect, useMemo, useState } from 'react'
import { Code2, ExternalLink } from 'lucide-react'
import { Link } from '@inertiajs/react'
import api, { getCachedApiResponse, invalidateApiCache } from '../../api/client.js'
import ApplicationKeys from './ApplicationKeys.jsx'
import Icon from '../common/Icon.jsx'
import ApiEnquiryGuide from './ApiEnquiryGuide.jsx'
import ApiReportsTab from './ApiReportsTab.jsx'
import EnquiryTemplateMappingTab from './EnquiryTemplateMappingTab.jsx'
import { useToast } from '../common/ToastProvider.jsx'
import { errorMessage, formatDate } from '../../lib/utils.js'

const TABS = [
  { id: 'keys', label: 'API Keys', icon: 'shield' },
  { id: 'mapping', label: 'Template Mapping', icon: 'template' },
  { id: 'guide', label: 'Integration Guide', icon: 'document' },
  { id: 'logs', label: 'API Logs', icon: 'clock' },
  { id: 'reports', label: 'API Reports', icon: 'chart' },
]

const emptyList = { keyId: null, items: [], loading: false, error: '' }

const scopeLabels = {
  'messages:send': 'Send messages',
  'messages:read': 'Read messages',
  'contacts:read': 'Read contacts',
  'contacts:write': 'Write contacts',
  'conversations:read': 'Read conversations',
  'broadcasts:send': 'Launch broadcasts',
  'webhooks:manage': 'Manage webhooks',
  'enquiries:send': 'Send enquiries',
  'template-mappings:read': 'Read template mappings',
  'templates:read': 'Read approved templates',
}

function apiError(error, fallback) {
  return error?.response?.data?.error?.message || errorMessage(error, fallback)
}

function statusHint(status) {
  if (status === 'accepted') return 'WhatsApp accepted the request; delivery is not confirmed.'
  if (status === 'queued') return 'Waiting for a queue worker.'
  if (status === 'processing') return 'The worker is processing this send.'
  if (status === 'cancelled') return 'Cancelled before processing.'
  if (status === 'pending') return 'Waiting for WhatsApp to confirm the send.'
  if (status === 'sent') return 'Sent to WhatsApp; waiting for delivery confirmation.'
  return null
}

function keyState(key) {
  if (key?.revoked_at) return 'Revoked'
  if (key?.is_active === false) return 'Disabled'
  if (key?.expires_at && new Date(key.expires_at) <= new Date()) return 'Expired'
  return 'Active'
}

function isUsable(key) {
  return keyState(key) === 'Active'
}

function KeySelector({ keys, value, onChange, disabled }) {
  return (
    <div className="field api-key-selector">
      <label className="field-label" htmlFor="integration-key">Application / API key</label>
      <select className="select" id="integration-key" value={value} disabled={disabled} onChange={(event) => onChange(event.target.value)}>
        {keys.map((key) => (
          <option key={key.id} value={key.id}>{key.name} — {keyState(key)}</option>
        ))}
      </select>
    </div>
  )
}

function LogsTab({ keyId }) {
  const [position, setPosition] = useState({ cursor: null, number: 1 })
  const [reload, setReload] = useState(0)
  const [result, setResult] = useState(null)
  const current = result?.position === position && result?.reload === reload ? result : null
  const { data: logs = [], next_cursor: next, previous_cursor: previous } = current?.data ?? {}
  const loading = !current
  const error = current?.error
  const onRefresh = () => setReload((value) => value + 1)

  useEffect(() => {
    const controller = new AbortController()
    api.get(`/api/app/api-keys/${keyId}/logs`, {
      params: position.cursor ? { cursor: position.cursor } : undefined,
      signal: controller.signal,
      cache: false,
    }).then(({ data }) => {
      if (!controller.signal.aborted) setResult({ position, reload, data })
    }).catch((err) => {
      if (!controller.signal.aborted) setResult({ position, reload, error: apiError(err, 'Unable to load API logs.') })
    })
    return () => controller.abort()
  }, [keyId, position, reload])

  return (
    <div className="settings-panel-stack">
      <div className="panel-header api-block-header">
        <p className="muted">Requests for this application, newest first. Delivery updates come from WhatsApp status callbacks.</p>
        <button type="button" className="button button-sm button-secondary" onClick={onRefresh} disabled={loading}><Icon name="refresh" size={15} /> Refresh</button>
      </div>
      {loading && (
        <div className="loading-state loading-state--cyan loading-state--compact" role="status" aria-label="Loading API logs">
          <span className="loading-state__ring"><Icon name="key" /></span>
          <span className="loading-state__title">Loading API Logs</span>
        </div>
      )}
      {!loading && error && (
        <div className="alert alert-error">
          <p>{error}</p>
          <button type="button" className="button button-sm button-secondary" onClick={onRefresh}>Try again</button>
        </div>
      )}
      {!loading && !error && !logs.length && <p className="muted">{position.number === 1 ? 'No API requests yet.' : 'No API requests on this page.'}</p>}
      {!loading && !error && logs.length > 0 && (
        <div className="table-wrap api-data-scroll api-log-table" role="region" aria-label="API log records" tabIndex={0}>
          <table className="data-table">
            <thead>
              <tr>
                <th scope="col">Created</th><th scope="col">Phone</th><th scope="col">Status</th>
                <th scope="col">Method</th><th scope="col">Endpoint</th><th scope="col">HTTP</th><th scope="col">Duration</th>
                <th scope="col">Request reference</th><th scope="col">Type</th><th scope="col">Template</th>
                <th scope="col">WhatsApp ID</th><th scope="col">Error</th>
              </tr>
            </thead>
            <tbody>
              {logs.map((log) => (
                <tr key={log.id}>
                  <td>{formatDate(log.created_at)}</td>
                  <td>{log.phone || '—'}</td>
                  <td>
                    <span className={`api-status api-status-${String(log.status).toLowerCase()}`}>{log.status}</span>
                    {statusHint(log.status) && <small className="api-table-secondary">{statusHint(log.status)}</small>}
                  </td>
                  <td>{log.request_method || '—'}</td>
                  <td className="wrap-cell"><code>{log.request_endpoint || '—'}</code></td>
                  <td>{log.http_status ?? '—'}</td>
                  <td>{log.duration_ms == null ? '—' : `${log.duration_ms} ms`}</td>
                  <td><code>{log.enquiry_id}</code></td>
                  <td><code>{log.enquiry_type || '—'}</code></td>
                  <td>{log.template_name || '—'}</td>
                  <td>{log.whatsapp_message_id ? <span title={log.whatsapp_message_id}>{log.whatsapp_message_id.slice(0, 18)}…</span> : '—'}</td>
                  <td className="wrap-cell">
                    <span>{log.error_reason || '—'}</span>
                    {log.error_code && <small className="api-table-secondary">Error code: {log.error_code}</small>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <nav className="api-pagination page-controls" aria-label="API log pages">
        <button type="button" className="button button-sm button-secondary" disabled={loading || position.number === 1}
          onClick={() => setPosition(previous ? { cursor: previous, number: position.number - 1 } : { cursor: null, number: 1 })}>Previous</button>
        <span aria-live="polite">Page {position.number}{!loading && !error && ` · ${logs.length} records`}</span>
        <button type="button" className="button button-sm button-secondary" disabled={loading || !next}
          onClick={() => setPosition({ cursor: next, number: position.number + 1 })}>Next</button>
      </nav>
    </div>
  )
}

export default function ApiKeysPanel({ canManage, canTest, canEditMedia, canRotateKey, guideOnly = false, initialKeyId = '' }) {
  const toast = useToast()
  const [activeTab, setActiveTab] = useState(guideOnly ? 'guide' : 'keys')
  const cachedKeys = getCachedApiResponse('/api/app/api-keys')
  const cachedOptions = getCachedApiResponse('/api/app/api-keys/options')
  const [keys, setKeys] = useState(() => cachedKeys?.data?.data ?? [])
  const [availableScopes, setAvailableScopes] = useState(() => cachedKeys?.data?.scopes ?? [])
  const [options, setOptions] = useState(() => cachedOptions?.data?.data ?? { templates: [], sender_available: false })
  const [mappingList, setMappingList] = useState(emptyList)
  const [mappingRevision, setMappingRevision] = useState(0)
  const [selectedKeyId, setSelectedKeyId] = useState(initialKeyId)
  const [issuedKey, setIssuedKey] = useState(null)
  const [busy, setBusy] = useState(false)
  const [loading, setLoading] = useState(() => canManage && !cachedKeys)
  const [optionsLoading, setOptionsLoading] = useState(false)
  const [error, setError] = useState('')
  const [optionsError, setOptionsError] = useState('')

  const loadKeys = useCallback(async (signal) => {
    const cached = getCachedApiResponse('/api/app/api-keys')
    if (cached) {
      setKeys(cached.data.data ?? [])
      setAvailableScopes(cached.data.scopes ?? [])
    }
    setLoading(!cached)
    setError('')
    try {
      const { data } = await api.get('/api/app/api-keys', { signal })
      if (signal?.aborted) return
      setKeys(data.data)
      setAvailableScopes(data.scopes ?? [])
    } catch (err) {
      if (!signal?.aborted) setError(apiError(err, 'Unable to load API keys.'))
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [])

  const loadOptions = useCallback(async (signal) => {
    const cached = getCachedApiResponse('/api/app/api-keys/options')
    if (cached) setOptions(cached.data.data ?? { templates: [], sender_available: false })
    setOptionsLoading(!cached)
    setOptionsError('')
    try {
      const { data } = await api.get('/api/app/api-keys/options', { signal })
      if (!signal?.aborted) setOptions(data.data)
    } catch (err) {
      if (!signal?.aborted) setOptionsError(apiError(err, 'Unable to load templates and sender numbers.'))
    } finally {
      if (!signal?.aborted) setOptionsLoading(false)
    }
  }, [])

  const loadMappings = useCallback(async (keyId, signal) => {
    const cached = getCachedApiResponse(`/api/app/api-keys/${keyId}/mappings`)
    if (cached) {
      setMappingList({ keyId, items: cached.data.data ?? [], loading: false, error: '' })
    } else {
      setMappingList((current) => ({ keyId, items: current.keyId === keyId ? current.items : [], loading: true, error: '' }))
    }
    try {
      const { data } = await api.get(`/api/app/api-keys/${keyId}/mappings`, { signal })
      if (!signal.aborted) setMappingList({ keyId, items: data.data, loading: false, error: '' })
    } catch (err) {
      if (!signal.aborted) {
        setMappingList((current) => ({ ...current, loading: false, error: apiError(err, 'Unable to load template mappings.') }))
      }
    }
  }, [])

  useEffect(() => {
    if (!canManage) return
    const controller = new AbortController()
    loadKeys(controller.signal)
    return () => controller.abort()
  }, [canManage, loadKeys])

  useEffect(() => {
    if (!canManage || activeTab !== 'mapping') return
    const controller = new AbortController()
    loadOptions(controller.signal)
    return () => controller.abort()
  }, [canManage, activeTab, loadOptions])

  const selectedKey = useMemo(() => {
    const chosen = keys.find((key) => String(key.id) === String(selectedKeyId))
    if (chosen) return chosen
    return keys.find(isUsable) || keys[0] || null
  }, [keys, selectedKeyId])
  const selectedMappings = mappingList.keyId === selectedKey?.id ? mappingList : emptyList
  const mappingsLoading = Boolean(selectedKey) && (selectedMappings === emptyList || selectedMappings.loading)

  useEffect(() => {
    if (!selectedKey) {
      return
    }
    if (!keys.some((key) => String(key.id) === String(selectedKeyId))) {
      setSelectedKeyId(String(selectedKey.id))
    }
  }, [keys, selectedKey, selectedKeyId])

  useEffect(() => {
    if (!canManage || !selectedKey || !['mapping', 'guide'].includes(activeTab)) return
    const controller = new AbortController()
    loadMappings(selectedKey.id, controller.signal)
    return () => controller.abort()
  }, [canManage, activeTab, selectedKey?.id, loadMappings, mappingRevision])

  const create = async (payload) => {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/api/app/api-keys', payload)
      setKeys((items) => [data.data, ...items])
      setIssuedKey({ id: data.data.id, token: data.token })
      setSelectedKeyId(String(data.data.id))
      toast.success('API key created.')
      return true
    } catch (err) {
      setError(apiError(err, 'Unable to create API key.'))
      return false
    } finally {
      setBusy(false)
    }
  }

  const updateKey = async (keyOrId, payload) => {
    const key = typeof keyOrId === 'object' ? keyOrId : keys.find((item) => String(item.id) === String(keyOrId))
    if (!key) return false
    setBusy(true)
    setError('')
    try {
      const { data } = await api.patch(`/api/app/api-keys/${key.id}`, payload)
      setKeys((items) => items.map((item) => item.id === key.id ? data.data : item))
      toast.success('API key updated.')
      return true
    } catch (err) {
      setError(apiError(err, 'Unable to update API key.'))
      return false
    } finally {
      setBusy(false)
    }
  }

  const revoke = async (key) => {
    if (!key) return false
    setBusy(true)
    setError('')
    try {
      const { data } = await api.delete(`/api/app/api-keys/${key.id}`)
      setKeys((items) => items.map((item) => item.id === key.id ? data.data : item))
      setIssuedKey((current) => current?.id === key.id ? null : current)
      toast.success('API key revoked.')
      return true
    } catch (err) {
      setError(apiError(err, 'Unable to revoke API key.'))
      return false
    } finally {
      setBusy(false)
    }
  }

  const rotateKey = async (key) => {
    const { data } = await api.post(`/api/app/api-keys/${key.id}/rotate`, {}, { timeout: 15_000 })
    invalidateApiCache(['/api/app/api-keys'])
    setKeys((items) => items.map((item) => item.id === key.id ? data.data : item))
    setIssuedKey({ id: key.id, token: data.token })
    return data.token
  }

  const saveMapping = async (payload, mappingId = null) => {
    if (!selectedKey) return false
    setBusy(true)
    setError('')
    try {
      const url = `/api/app/api-keys/${selectedKey.id}/mappings${mappingId ? `/${mappingId}` : ''}`
      const { data } = mappingId ? await api.patch(url, payload) : await api.post(url, payload)
      setMappingList((current) => current.keyId !== selectedKey.id ? current : {
        ...current,
        items: mappingId ? current.items.map((item) => item.id === mappingId ? data.data : item) : [data.data, ...current.items],
      })
      toast.success(mappingId ? 'Mapping updated.' : 'Mapping added.')
      return true
    } catch (err) {
      const message = apiError(err, 'Unable to save template mapping.')
      setError(message)
      toast.error(message)
      return false
    } finally {
      setBusy(false)
    }
  }

  const deleteMapping = async (mapping) => {
    if (!selectedKey || !mapping) return false
    setBusy(true)
    setError('')
    try {
      await api.delete(`/api/app/api-keys/${selectedKey.id}/mappings/${mapping.id}`)
      setMappingList((current) => current.keyId !== selectedKey.id ? current : {
        ...current,
        items: current.items.filter((item) => item.id !== mapping.id),
      })
      toast.success('Mapping deleted.')
      return true
    } catch (err) {
      const message = apiError(err, 'Unable to delete template mapping.')
      setError(message)
      toast.error(message)
      return false
    } finally {
      setBusy(false)
    }
  }

  const updateTemplateMedia = async (templateId, file) => {
    const payload = file ? new FormData() : { remove: true }
    if (file) payload.append('file', file)
    setBusy(true)
    try {
      const { data } = await api.post(`/api/app/whatsapp/templates/${templateId}/header-media`, payload)
      invalidateApiCache(['/api/app/api-keys'])
      setOptions((current) => ({
        ...current,
        templates: current.templates.map((template) => template.id === templateId ? {
          ...template,
          header_media_stored: data.header_media_stored,
          header_media_filename: data.header_media_filename,
          header_media_preview_url: data.header_media_preview_url,
        } : template),
      }))
      setMappingRevision((revision) => revision + 1)
      toast.success(file ? 'Header file saved.' : 'Header file removed.')
    } finally {
      setBusy(false)
    }
  }

  const selectTab = (tabId) => {
    setActiveTab(tabId)
    setError('')
  }

  const handleTabKey = (event) => {
    const index = TABS.findIndex((tab) => tab.id === activeTab)
    const destinations = { ArrowLeft: (index + TABS.length - 1) % TABS.length, ArrowRight: (index + 1) % TABS.length, Home: 0, End: TABS.length - 1 }
    if (busy || !Object.hasOwn(destinations, event.key)) return
    event.preventDefault()
    const target = TABS[destinations[event.key]].id
    selectTab(target)
    event.currentTarget.querySelector(`#api-tab-${target}`)?.focus()
  }

  const usesKeySelector = activeTab !== 'keys' && activeTab !== 'reports'
  const needsKey = usesKeySelector && !selectedKey
  const fullPageUrl = '/settings/api-integration' + (selectedKey ? '?key=' + encodeURIComponent(selectedKey.id) : '')

  return (
    <section className="card settings-panel api-keys-panel">
      <header className="panel-header api-panel-header">
        <h2><span className="api-control-icon"><Code2 size={24} aria-hidden="true" /></span> {guideOnly ? 'API Integration Guide' : 'API & Integrations'}</h2>
        {canManage && !guideOnly && (
          <Link className="button button-sm button-secondary api-enquiry-shortcut" href="/settings/admin-enquiry-form">
            <Icon name="inbox" size={15} /> Test Enquiry Form
          </Link>
        )}
        {canManage && !guideOnly && activeTab === 'guide' && (
          <a className="button button-sm button-secondary" href={fullPageUrl} target="_blank" rel="noopener noreferrer">
            <ExternalLink size={15} aria-hidden="true" /> Open full page
          </a>
        )}
        {canManage && !guideOnly && activeTab !== 'guide' && (
          <button type="button" className="button button-sm button-secondary" disabled={busy} onClick={() => selectTab('guide')}>
            <Icon name="send" size={15} /> Code &amp; API test
          </button>
        )}
      </header>
      {!guideOnly && <p className="ak-panel-intro">Manage API keys, template mapping, and integrations for your workspace.</p>}
      {!canManage ? <p className="muted">Only workspace owners can manage API keys.</p> : (
        <div className="settings-panel-stack">
          {!guideOnly && <div className="tabs api-tabs" role="tablist" aria-label="API key sections" onKeyDown={handleTabKey}>
            {TABS.map((tab) => (
              <button
                key={tab.id}
                type="button"
                role="tab"
                aria-selected={activeTab === tab.id}
                aria-controls="api-key-tab-panel"
                id={`api-tab-${tab.id}`}
                tabIndex={activeTab === tab.id ? 0 : -1}
                disabled={busy && activeTab !== tab.id}
                className={`tab ${activeTab === tab.id ? 'is-active' : ''}`}
                onClick={() => selectTab(tab.id)}
              >
                <Icon name={tab.icon} size={15} /> {tab.label}
              </button>
            ))}
          </div>}
          {usesKeySelector && selectedKey && !['guide', 'mapping'].includes(activeTab) && (
            <KeySelector
              keys={keys}
              value={String(selectedKey?.id || '')}
              disabled={busy}
              onChange={(value) => { setSelectedKeyId(value); setError('') }}
            />
          )}
          <div role={guideOnly ? undefined : 'tabpanel'} className="api-tab-panel" id="api-key-tab-panel" aria-labelledby={guideOnly ? undefined : `api-tab-${activeTab}`}>
            {activeTab === 'keys' && (
              <ApplicationKeys
                keys={keys}
                availableScopes={availableScopes}
                token={issuedKey?.token}
                loading={loading}
                busy={busy}
                error={error}
                labels={scopeLabels}
                keyState={keyState}
                onRetry={() => loadKeys()}
                onCreate={create}
                onRevoke={revoke}
                onUpdate={updateKey}
                onDismissToken={() => setIssuedKey(null)}
                toast={toast}
              />
            )}
            {needsKey && (loading
              ? <div className="loading-state loading-state--cyan loading-state--compact" role="status" aria-label="Loading API keys">
                <span className="loading-state__ring"><Icon name="key" /></span>
                <span className="loading-state__title">Loading API Keys</span>
              </div>
              : error
                ? <div className="alert alert-error" role="alert">{error} <button type="button" className="button button-sm button-secondary" onClick={() => loadKeys()}>Retry</button></div>
                : <p className="muted">Create an API key before using this section.</p>)}
            {!needsKey && activeTab === 'mapping' && (
              <EnquiryTemplateMappingTab
                key={selectedKey.id}
                applicationSelector={<KeySelector keys={keys} value={String(selectedKey.id)} disabled={busy}
                  onChange={(value) => { setSelectedKeyId(value); setError('') }} />}
                options={options}
                mappings={selectedMappings.items}
                loading={mappingsLoading || optionsLoading}
                busy={busy}
                error={error || optionsError || selectedMappings.error}
                onSave={saveMapping}
                onDelete={deleteMapping}
                onMediaChange={updateTemplateMedia}
              />
            )}
            {!needsKey && activeTab === 'guide' && (
              <ApiEnquiryGuide selectedKey={selectedKey} keys={keys} keyUsable={isUsable(selectedKey)}
                isUsable={isUsable} onKeyChange={setSelectedKeyId} mappings={selectedMappings.items} loading={mappingsLoading}
                error={selectedMappings.error} retry={() => setMappingRevision((revision) => revision + 1)} toast={toast}
                canTest={canTest} canEditMedia={canEditMedia} onMediaChange={updateTemplateMedia} mediaBusy={busy}
                issuedToken={issuedKey?.id === selectedKey.id ? issuedKey.token : ''}
                onRotateKey={canRotateKey ? rotateKey : undefined} />
            )}
            {!needsKey && activeTab === 'logs' && (
              <LogsTab key={selectedKey.id} keyId={selectedKey.id} />
            )}
            {activeTab === 'reports' && <ApiReportsTab />}
          </div>
        </div>
      )}
    </section>
  )
}
