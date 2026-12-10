import { useEffect, useId, useRef, useState } from 'react'
import { ChevronRight, CodeXml, Eye, EyeOff, Globe, LockKeyhole, Wrench } from 'lucide-react'
import api from '../../api/client.js'
import Icon from '../common/Icon.jsx'
import ConfirmDialog from '../common/ConfirmDialog.jsx'
import { apiBaseUrl, buildCode, buildEnquiryPayload, endpointErrors, endpointParameters, endpoints, errors } from './apiWorkbench.js'

const countryCodes = [['+91', 'India'], ['+1', 'US / Canada'], ['+44', 'UK'], ['+971', 'UAE'],
  ['+61', 'Australia'], ['+65', 'Singapore'], ['+49', 'Germany'], ['+33', 'France'], ['+27', 'South Africa']]
const authentication = 'Authorization: Bearer YOUR_API_KEY'
const mediaTypes = { image: 'image/*', video: 'video/*', document: 'application/pdf' }
const newEnquiryId = () => 'TEST-' + Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
const documentationTabs = [['code', 'Code'], ['parameters', 'Parameters'], ['sample', 'Sample response']]

// Copy action ka result toast mein dikhata hai.
export function CopyButton({ value, label = 'Copy', copiedLabel = 'Text', toast, iconOnly = false }) {
  return <button type="button" className="button button-sm button-secondary" aria-label={label} title={iconOnly ? label : undefined} onClick={async () => {
    try {
      if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(value)
      else {
        const field = document.createElement('textarea')
        field.value = value
        field.style.position = 'fixed'
        field.style.opacity = '0'
        document.body.append(field)
        try {
          field.select()
          if (!document.execCommand('copy')) throw new Error('Clipboard unavailable')
        } finally { field.remove() }
      }
      toast.success(copiedLabel + ' copied.')
    } catch { toast.error('Copy failed. Select the text and copy it manually.') }
  }}><Icon name="copy" size={14} /> {!iconOnly && label}</button>
}

// Code ko safe React spans mein highlight karta hai.
function CodeBlock({ value, label = 'Code example' }) {
  const pattern = /("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\b(?:const|await|throw|new|if|true|false|null)\b|\b\d+\b)/g
  return <pre className="api-code-block api-workbench-code" tabIndex={0} aria-label={label}><code>
    {value.split('\n').map((line, index) => <span className="api-code-line" key={index}>
      <span aria-hidden="true" className="api-code-number">{index + 1}</span>
      <span>{line.split(pattern).map((word, i) => i % 2
        ? <span className={/^['"]/.test(word) ? 'api-code-token' : 'api-code-keyword'} key={i}>{word}</span>
        : word)}</span>
    </span>)}
  </code></pre>
}

function ConsoleHeading({ icon, title, description }) {
  return <div className="api-console-heading">
    <span className="api-control-icon">{icon}</span>
    <div><h3>{title}</h3>{description && <p>{description}</p>}</div>
  </div>
}

function LiveResponse({ result, toast }) {
  return <section className="api-live-response" aria-live="polite" aria-label="Live API response">
    <div className="api-live-response-heading">
      <h4>Live response</h4>
      <CopyButton value={result.json} label="Copy response" copiedLabel="Response" toast={toast} iconOnly />
    </div>
    <div className="api-live-response-meta">
      <span className={'api-status ' + (result.ok ? 'api-status-active' : 'api-status-failed')}>
        {result.status === null ? 'Network error' : 'HTTP ' + result.status}
      </span>
      <span>{result.ms} ms</span>
    </div>
    <CodeBlock label="Live response JSON" value={result.json} />
  </section>
}

// Mapping ke header, body aur button parameters ko form fields mein dikhata hai.
function EnquiryFields({ mappings, mapping, loading, error, retry, onMapping, form, setForm, busy, onUpload, canEditMedia, payload }) {
  const id = useId()
  const media = mapping?.template?.header_type?.toLowerCase()
  const parameters = mapping?.template?.required_variables ?? []
  const fields = (mapping?.api_fields ?? []).filter((field) => !['enquiry_id', 'enquiry_type', 'phone', 'name'].includes(field))
  const render = (component, text) => String(text ?? '').replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (slot, name) => {
    const field = mapping?.mapped_fields?.[component + '.' + name]
    if (!field) return slot
    const value = field.startsWith('variables.') ? payload?.variables?.[field.slice(10)] : payload?.[field === 'parent_name' ? 'name' : field]
    return value || slot
  })
  const edit = (change) => setForm((current) => ({ ...current, ...change, confirmed: false }))

  return <>
    <label className="field-label" htmlFor={id}>Enquiry Type</label>
    <select className="input" id={id} value={mapping?.id ?? ''} onChange={(event) => onMapping(event.target.value)} disabled={busy || loading || !mappings.length}>
      {!mappings.length && <option value="">{loading ? 'Loading mappings…' : 'No active mappings'}</option>}
      {mappings.map((item) => <option key={item.id} value={item.id}>{item.enquiry_type} · {item.template_name}</option>)}
    </select>
    {error && <div className="alert alert-error" role="alert">{error} <button type="button" className="button button-sm button-secondary" onClick={retry}>Retry</button></div>}
    {!loading && !error && !mapping && <p className="muted">Create an active mapping for this application in Template Mapping.</p>}
    {mapping && <>
      <p className="muted">Template {mapping.template_name} ({mapping.template_language})</p>
      <label className="field-label">Enquiry ID
        <input className="input" required maxLength={100} pattern="[A-Za-z0-9._\-]+" disabled={busy}
          value={form.requestId} onChange={(event) => edit({ requestId: event.target.value })} />
      </label>
      <label className="field-label">Name
        <input className="input" required={mapping.api_fields?.includes('name')} maxLength={255} disabled={busy}
          value={form.values.name ?? ''} onChange={(event) => edit({ values: { ...form.values, name: event.target.value } })} />
      </label>
      <label className="field-label" htmlFor={id + '-phone'}>To (WhatsApp Number)</label>
      <div className="api-phone-row">
        <select className="input" aria-label="Country code" value={form.country} disabled={busy} onChange={(event) => edit({ country: event.target.value })}>
          {countryCodes.map(([code, name]) => <option key={code} value={code}>{name} {code}</option>)}
          <option value="">Full international number</option>
        </select>
        <input className="input" id={id + '-phone'} type="tel" inputMode="tel" autoComplete="off" maxLength={25} placeholder={form.country ? '9876543210' : '+919876543210'}
          value={form.phone} required disabled={busy} onChange={(event) => edit({ phone: event.target.value })} />
      </div>
      <fieldset className="api-variable-fields">
        <legend>Variables (Template Fields)</legend>
        {fields.length === 0 && <p className="muted">This mapping needs no additional fields.</p>}
        {fields.map((field) => {
          const slots = parameters.filter((param) => mapping.mapped_fields?.[param.key] === field)
          return <label className="api-guide-variable" key={field}>
            <span>{field.replace(/^variables\./, '')}{slots.length > 0 && <small>{slots.map((slot) => slot.component + ' ' + slot.name).join(' · ')}</small>}</span>
            <input className="input" required maxLength={field.startsWith('variables.') ? 1024 : 255} disabled={busy} value={form.values[field] ?? ''}
              onChange={(event) => edit({ values: { ...form.values, [field]: event.target.value } })} />
          </label>
        })}
      </fieldset>
      {Object.hasOwn(mediaTypes, media) && <div className="api-guide-media">
        <strong>{media} header</strong>
        <p>{mapping.template.header_media_stored ? mapping.template.header_media_filename || 'Header media is configured.' : 'Upload a header file before sending.'}</p>
        {mapping.template.header_media_preview_url && <a href={mapping.template.header_media_preview_url} target="_blank" rel="noreferrer">Preview header file</a>}
        {canEditMedia && <input type="file" className="input" aria-label="Upload template header file" accept={mediaTypes[media]} disabled={busy}
          onChange={(event) => {
            const file = event.target.files?.[0]
            if (file) onUpload(mapping.template.id, file)
            event.target.value = ''
          }} />}
        <small>Uploads update the reusable WhatsApp template in this workspace.</small>
      </div>}
      <section className="api-guide-media" aria-label="Live message preview">
        <strong>Message preview</strong>
        {media === 'text' && <p>{render('header', mapping.template?.header_content)}</p>}
        <p style={{ whiteSpace: 'pre-wrap' }}>{render('body', mapping.template?.body_text)}</p>
        {mapping.template?.footer_text && <small>{mapping.template.footer_text}</small>}
      </section>
      {mapping.missing_requirements?.length > 0 && <div className="alert alert-warning" role="status">
        <ul>{mapping.missing_requirements.map((requirement) => <li key={requirement}>{requirement}</li>)}</ul>
      </div>}
      <label className="checkbox-label">
        <input type="checkbox" checked={form.confirmed} disabled={busy} onChange={(event) => setForm((current) => ({ ...current, confirmed: event.target.checked }))} />
        I confirm this sends a real WhatsApp message to the number above.
      </label>
    </>}
  </>
}

function initialForm() {
  return { country: '+91', phone: '', values: {}, confirmed: false, requestId: newEnquiryId() }
}

// Endpoint, application aur test form ko ek hi request model se sync karta hai.
export default function ApiEnquiryGuide({
  selectedKey, keys, keyUsable, isUsable, onKeyChange, mappings, loading, error, retry, toast,
  canTest, canEditMedia, onMediaChange, mediaBusy, issuedToken, onRotateKey,
}) {
  const [endpointId, setEndpointId] = useState('mappings')
  const [search, setSearch] = useState('')
  const [view, setView] = useState('code')
  const [enteredSecret, setEnteredSecret] = useState(null)
  const [visible, setVisible] = useState(false)
  const [confirmRotation, setConfirmRotation] = useState(false)
  const [rotating, setRotating] = useState(false)
  const [mappingId, setMappingId] = useState('')
  const [form, setForm] = useState(initialForm)
  const [messageId, setMessageId] = useState('')
  const [includeFields, setIncludeFields] = useState(true)
  const [result, setResult] = useState(null)
  const [busy, setBusy] = useState(false)
  const [sent, setSent] = useState(false)
  const [sentMessageId, setSentMessageId] = useState('')
  const [delivery, setDelivery] = useState(null)
  useEffect(() => {
    if (!sentMessageId || !selectedKey.id) return
    const controller = new AbortController()
    let timer
    const load = async () => {
      try {
        if (document.hidden) return
        const response = await api.get('/api/app/api-keys/' + selectedKey.id + '/enquiries/' + sentMessageId, {
          signal: controller.signal, cache: false,
        })
        if (controller.signal.aborted) return
        const status = response.data.data
        setDelivery(status)
        if (['read', 'failed', 'cancelled'].includes(status.status)) window.clearInterval(timer)
      } catch {
        // Refreshes resume on the next interval.
      }
    }
    timer = window.setInterval(load, 12000)
    void load()
    return () => {
      controller.abort()
      window.clearInterval(timer)
    }
  }, [sentMessageId, selectedKey.id])
  const pending = useRef(false)
  const id = useId()
  const secret = enteredSecret ?? issuedToken ?? ''
  const token = secret.trim()
  const hasFullKey = /^wacrm_live_[a-f0-9]{64}$/.test(token)
  const matchesApplication = hasFullKey && token.startsWith(selectedKey.key_prefix)
  const keyError = !token ? '' : !hasFullKey
    ? 'Enter the complete key. The short identifier above cannot authorize API requests.'
    : !matchesApplication ? 'This key belongs to a different application. Check your selection or paste the matching key.' : ''

  const endpoint = endpoints.find((item) => item.id === endpointId)
  const filtered = endpoints.filter((item) => [item.name, item.path, item.method].some((value) => value.toLowerCase().includes(search.trim().toLowerCase())))
  const activeMappings = mappings.filter((item) => item.is_active)
  const mapping = activeMappings.find((item) => String(item.id) === mappingId) ?? activeMappings[0]
  const hasScope = !endpoint.scope || selectedKey.scopes?.includes(endpoint.scope)
  const isSend = endpoint.id === 'enquiry'
  const phoneInput = form.phone.trim().replace(/[ ()-]/g, '')
  const phone = phoneInput.startsWith('+') ? phoneInput : phoneInput ? form.country + phoneInput : ''
  const validPhone = /^\+[1-9][0-9]{6,14}$/.test(phone)
  const base = apiBaseUrl()
  const payload = {
    enquiry: buildEnquiryPayload(mapping, form.requestId, phone, form.values),
    types: includeFields ? { include: 'fields' } : {},
    status: { message_id: messageId },
  }[endpoint.id] ?? {}
  const exampleValues = Object.fromEntries((mapping?.api_fields ?? []).map((field) => [
    field, field === 'name' ? 'Example Contact' : 'Example ' + field.replace(/^variables\./, '').replaceAll('_', ' '),
  ]))
  const examplesPayload = isSend
    ? buildEnquiryPayload(mapping ?? { enquiry_type: 'general_enquiry', api_fields: ['name'] }, 'ENQ-123', '+15550100101',
        mapping ? exampleValues : { name: 'Example Contact' })
    : endpoint.id === 'status' && !messageId ? { message_id: '123' } : payload
  const code = buildCode(endpoint, base, examplesPayload)
  const parameters = endpointParameters(endpoint, mapping)
  const canRun = canTest && keyUsable && hasScope && matchesApplication
  const disabled = busy || rotating || mediaBusy || !canRun
    || (endpoint.id === 'status' && !/^[1-9]\d*$/.test(messageId))
    || (isSend && (!mapping?.ready || !form.confirmed || !validPhone || sent || loading || error))
  const successCode = isSend ? 202 : 200
  const exampleResponse = endpoint.id === 'types' && !includeFields ? { data: endpoint.success.data }
    : isSend && mapping ? { data: { ...endpoint.success.data, enquiry_type: mapping.enquiry_type, template_name: mapping.template_name } }
      : endpoint.success

  function selectEndpoint(value) {
    if (value === endpointId) return
    setEndpointId(value)
    setResult(null)
    setView('code')
  }

  function clear() {
    setForm(initialForm())
    setResult(null)
    setSent(false)
    setSentMessageId('')
    setDelivery(null)
    setMessageId('')
    setIncludeFields(true)
  }

  function changeApplication(value) {
    setEnteredSecret(null)
    setVisible(false)
    setMappingId('')
    clear()
    onKeyChange(value)
  }

  // Confirm hone par key replace karke naya value isi tab mein copy ke liye rakhta hai.
  async function rotate() {
    if (pending.current || !keyUsable || !onRotateKey) return
    pending.current = true
    setRotating(true)
    try {
      const token = await onRotateKey(selectedKey)
      setEnteredSecret(token)
      setVisible(false)
      setResult(null)
      toast.success('API key replaced. Copy the new key before leaving this page.')
    } catch (error) {
      toast.error(error.response?.data?.message || 'The key change could not be confirmed. Refresh the application details before retrying.')
    } finally {
      pending.current = false
      setRotating(false)
      setConfirmRotation(false)
    }
  }

  // Browser se sirf selected application aur allowlisted API operation request karta hai.
  async function run(event) {
    event.preventDefault()
    if (pending.current || disabled) return
    pending.current = true
    setBusy(true)
    setResult(null)
    const startedAt = performance.now()
    try {
      const response = await api.post('/api/app/api-keys/' + selectedKey.id + '/test', {
        endpoint: endpoint.id, payload, confirm_send: form.confirmed,
      }, {
        headers: { 'X-Integration-Key': token },
        timeout: 65_000,
        validateStatus: () => true,
      })
      const ok = response.status >= 200 && response.status < 300
      const serverTime = response.headers['x-execution-time-ms']
      setResult({
        status: response.status,
        ok,
        ms: /^\d+$/.test(serverTime ?? '') ? Number(serverTime) : Math.round(performance.now() - startedAt),
        json: JSON.stringify(response.data ?? null, null, 2),
      })
      if (isSend && (ok || response.status === 409 || response.data?.error?.code === 'sender_auth_failed')) {
        setSent(true)
        setForm((current) => ({ ...current, confirmed: false }))
      }
      if (isSend && ok && response.data?.data?.message_id) {
        setDelivery({ status: response.data.data.status })
        setSentMessageId(String(response.data.data.message_id))
      }
      if (ok) toast.success(isSend ? 'Enquiry queued for delivery.' : 'API test completed.')
      else toast.error(response.data?.error?.message || response.data?.message || 'API test failed.')
    } catch (failure) {
      const timeout = ['ECONNABORTED', 'ETIMEDOUT'].includes(failure.code)
      const message = (timeout ? 'The request timed out.' : 'Could not reach the API.') + (isSend ? ' Check API Logs before retrying with the same enquiry ID.' : '')
      setResult({
        status: null,
        ok: false,
        ms: Math.round(performance.now() - startedAt),
        json: JSON.stringify({ error: { code: timeout ? 'timeout' : 'network_error', message } }, null, 2),
      })
      toast.error(message)
    } finally {
      pending.current = false
      setBusy(false)
    }
  }

  return <div className="api-workbench">
    <section className="api-workbench-card api-workbench-setup" aria-label="Integration setup">
      <div className="api-setup-heading">
        <ConsoleHeading icon={<Wrench size={20} aria-hidden="true" />} title="Integration Setup"
          description="Connect your application to the WhatsApp CRM API." />
        <span className={'api-status ' + (keyUsable ? 'api-status-active' : 'api-status-disabled')}>
          <span className="api-status-dot" aria-hidden="true" />{keyUsable ? 'Active' : 'Inactive'}
        </span>
      </div>
      <div className="api-workbench-key">
        <label className="field-label">Application / API key
          <select className="input" value={selectedKey.id} onChange={(event) => changeApplication(event.target.value)} disabled={busy || rotating || mediaBusy}>
            {keys.map((key) => <option key={key.id} value={key.id}>{key.name} - {isUsable(key) ? 'Active' : 'Inactive'}</option>)}
          </select>
        </label>
        <div className="api-key-entry">
          <span className="field-label">Key identifier (prefix only)</span>
          <div className="api-copy-field">
            <code>{selectedKey.key_prefix}...</code>
            <CopyButton value={selectedKey.key_prefix} label="Copy key prefix" copiedLabel="Key prefix" toast={toast} iconOnly />
          </div>
        </div>
        <div className="api-key-entry">
          <label className="field-label" htmlFor={id + '-secret'}>Full API key</label>
          <div className="api-secret-controls">
            <div className="api-copy-field">
              <input className="input" id={id + '-secret'} type={visible && matchesApplication ? 'text' : 'password'} value={secret}
                onChange={(event) => { setEnteredSecret(event.target.value); setVisible(false) }}
                autoComplete="off" spellCheck={false} maxLength={256} placeholder="Paste the original key" disabled={busy || rotating || !keyUsable}
                aria-invalid={Boolean(keyError)} aria-describedby={keyError ? id + '-key-error' : undefined} />
              <button type="button" className="button button-sm button-secondary" disabled={!matchesApplication}
                aria-label={visible ? 'Hide full key' : 'Show full key'} title={visible ? 'Hide full key' : 'Show full key'}
                onClick={() => setVisible(!visible)}>
                {visible ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
              </button>
              {matchesApplication && <CopyButton value={token} label="Copy full key" copiedLabel="API key" toast={toast} iconOnly />}
            </div>
            {onRotateKey && keyUsable && <button type="button" className="button button-sm button-secondary api-replace-key"
              disabled={busy || rotating || mediaBusy} onClick={() => setConfirmRotation(true)}><Icon name="refresh" size={14} /> Replace key</button>}
          </div>
          {keyError ? <p className="api-key-input-error" id={id + '-key-error'} role="status">{keyError}</p>
            : issuedToken && <small>Copy the new key before leaving this page.</small>}
        </div>
      </div>
      <div className="api-workbench-meta">
        <section className="api-setup-reference">
          <span className="api-control-icon"><Globe size={18} aria-hidden="true" /></span>
          <div><h4>Base URL</h4><div className="api-copy-field"><code>{base}</code><CopyButton value={base} label="Copy base URL" copiedLabel="Base URL" toast={toast} iconOnly /></div></div>
        </section>
        <section className="api-setup-reference">
          <span className="api-control-icon"><LockKeyhole size={18} aria-hidden="true" /></span>
          <div><h4>Authentication</h4><div className="api-copy-field"><code>{authentication}</code><CopyButton value={authentication} label="Copy authorization header" copiedLabel="Authorization header" toast={toast} iconOnly /></div></div>
        </section>
      </div>
    </section>
    <div className="api-workbench-columns">
      <nav className="api-workbench-card api-endpoints" aria-label="API endpoints">
        <ConsoleHeading icon={<Icon name="layers" size={20} />} title="API Endpoints" />
        <label className="api-endpoint-search"><Icon name="search" size={16} /><input className="input" type="search" aria-label="Search API endpoints"
          placeholder="Search endpoint…" value={search} onChange={(event) => setSearch(event.target.value)} /></label>
        {filtered.map((item) => <button type="button" key={item.id} className="api-endpoint" aria-current={item.id === endpoint.id ? 'true' : undefined}
          disabled={busy || rotating || mediaBusy} onClick={() => selectEndpoint(item.id)}>
          <span className={'api-method api-method-' + item.method.toLowerCase()}>{item.method}</span>
          <span><strong>{item.name}</strong><small>{item.path}</small></span>
          <ChevronRight size={16} aria-hidden="true" />
        </button>)}
        {filtered.length === 0 && <p className="muted">No endpoints match your search.</p>}
      </nav>

      <section className="api-workbench-card api-endpoint-detail" aria-label="Endpoint documentation">
        <ConsoleHeading icon={<CodeXml size={20} aria-hidden="true" />} title={endpoint.name} description={endpoint.description} />
        <div className="api-endpoint-route">
          <span className={'api-method api-method-' + endpoint.method.toLowerCase()}>{endpoint.method}</span><code>{endpoint.path}</code>
        </div>
        <div className="api-workbench-tabs" aria-label="Endpoint documentation views">
          {documentationTabs.map(([value, label]) => (
            <button type="button" key={value} aria-pressed={view === value} onClick={() => setView(value)}>{label}</button>
          ))}
        </div>
        {view === 'code' && <>
          <div className="api-workbench-toolbar">
            <span className="api-code-language">JavaScript</span>
            <CopyButton value={code} label="Copy code" copiedLabel="JavaScript code" toast={toast} />
          </div>
          <CodeBlock value={code} />
          <small>Run as an <code>.mjs</code> file in Node.js with <code>PING_API_KEY</code> set in your environment.</small>
        </>}
        {view === 'parameters' && (
          parameters.length ? <dl className="api-parameter-list">
            {parameters.map(([name, requirement, description]) => (
              <div key={name}><dt><code>{name}</code><small>{requirement}</small></dt><dd>{description}</dd></div>
            ))}
          </dl> : <p className="muted">This endpoint takes no request parameters.</p>
        )}
        {view === 'sample' && <>
          <div className="api-workbench-toolbar">
            <span className="api-status">Sample HTTP {successCode}</span>
            <CopyButton value={JSON.stringify(exampleResponse, null, 2)} label="Copy sample" copiedLabel="Sample response" toast={toast} />
          </div>
          <CodeBlock label="Sample response JSON" value={JSON.stringify(exampleResponse, null, 2)} />
        </>}
        <div className="api-permissions">
          <Icon name="shield" size={17} />
          <div><strong>Permission</strong><p>{endpoint.scope ? <code>{endpoint.scope}</code> : 'Any active API key'}{!hasScope && ' (missing on this key)'}</p></div>
        </div>
        <details className="api-response-details"><summary>Error responses</summary><dl>
          {[...(endpointErrors[endpoint.id] ?? []), ...errors].map(([status, errorCode, message]) => <div key={status + errorCode}><dt>{status} <code>{errorCode}</code></dt><dd>{message}</dd></div>)}
        </dl></details>
      </section>

      <section className="api-workbench-card api-test-panel" aria-label="Test API">
        <ConsoleHeading icon={<Icon name="send" size={20} />} title="Test API" />
        <label className="field-label api-test-type">Test type
          <select className="input" value={endpoint.id} disabled={busy || rotating || mediaBusy} onChange={(event) => selectEndpoint(event.target.value)}>
            {endpoints.map((item) => <option key={item.id} value={item.id}>{item.id === 'mappings' ? 'Fetch Mappings' : item.name}</option>)}
          </select>
        </label>
        <form className="api-live-form" onSubmit={run} aria-busy={busy}>
          {isSend && <details><summary>API request</summary><pre>{JSON.stringify(payload, null, 2)}</pre></details>}
          {isSend && <EnquiryFields mappings={activeMappings} mapping={mapping} loading={loading} error={error} retry={retry}
            onMapping={(value) => { setMappingId(value); clear() }} form={form} setForm={setForm} busy={busy || mediaBusy} payload={payload}
            canEditMedia={canEditMedia} onUpload={async (templateId, file) => {
              try { await onMediaChange(templateId, file) } catch (failure) {
                toast.error(failure.response?.data?.message || 'Header upload failed.')
              }
            }} />}
          {endpoint.id === 'types' && <label className="checkbox-label"><input type="checkbox" checked={includeFields} disabled={busy}
            onChange={(event) => setIncludeFields(event.target.checked)} /> Include mapped request fields</label>}
          {endpoint.id === 'status' && <label className="field-label">CRM message ID <input className="input" type="number" min="1" required value={messageId} disabled={busy}
            onChange={(event) => setMessageId(event.target.value)} /></label>}
          {!canTest ? <p className="muted">Settings manage permission is required to run live tests.</p> :
            !keyUsable ? <p className="muted">Select an active application to run this test.</p> :
              !hasScope ? <p className="muted">This key needs <code>{endpoint.scope}</code>.</p> :
                !secret && <p className="muted">Enter the original API key above to run this test.</p>}
          {sent && isSend && <p className="muted">Check API Logs or Message Status for this request. Use Clear to start a new request.</p>}
          {delivery && isSend && <p role="status">Message status <strong>{delivery.status}</strong>{delivery.error_reason && ' — ' + delivery.error_reason}</p>}
          {sentMessageId && isSend && selectedKey.scopes?.includes('messages:read') && <button type="button" className="button button-secondary" onClick={() => {
            setMessageId(sentMessageId)
            selectEndpoint('status')
          }}>Check message status</button>}
          <div className="api-test-actions">
            <button type="button" className="button button-secondary" disabled={busy || rotating || mediaBusy} onClick={clear}><Icon name="refresh" size={15} /> Clear</button>
            <button className="button button-primary" disabled={disabled}>
              <Icon name={busy ? 'refresh' : 'send'} size={15} className={busy ? 'api-test-spinner' : undefined} />
              {busy ? 'Running…' : mediaBusy ? 'Uploading header…' : isSend ? 'Send Enquiry' : 'Run Test'}
            </button>
          </div>
        </form>
        {busy && <p className="api-test-progress" role="status">Waiting for {endpoint.name} response…</p>}
        {result && <LiveResponse result={result} toast={toast} />}
      </section>
    </div>
    <ConfirmDialog open={confirmRotation} title="Replace API key?"
      message="The old key will stop working immediately. Update any integrations that use it. This application keeps its mappings and permissions."
      confirmLabel="Replace key" busy={rotating} onCancel={() => { if (!rotating) setConfirmRotation(false) }} onConfirm={rotate} />
  </div>
}
