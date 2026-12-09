// Ye guide external API ka sample code aur workspace enquiry test dikhati hai.
import { useId, useRef, useState } from 'react'
import api from '../../api/client.js'
import Icon from '../common/Icon.jsx'

const BASE_FIELDS = {
  enquiry_id: 'A unique ID for this enquiry. Reuse the ID when retrying the same enquiry to prevent a duplicate send.',
  enquiry_type: 'The configured type that selects the WhatsApp template.',
  phone: 'The recipient’s WhatsApp number with country code. A leading plus is optional.',
}
const STANDARD_FIELDS = {
  name: 'The customer’s name. The CRM can use this to name the contact.',
  branch: 'The customer’s branch.',
  course: 'The course the customer enquired about.',
}
const SAMPLE_VALUES = {
  name: 'Sample Customer',
  branch: 'North Campus',
  course: 'Computer Science',
}

function requiredFields(mapping) {
  const fields = Array.isArray(mapping?.api_fields)
    ? mapping.api_fields
    : Object.values(mapping?.variable_map ?? {}).filter((field) => typeof field === 'string').map((field) => {
      if (field === 'parent_name') return 'name'
      if (Object.hasOwn(BASE_FIELDS, field) || Object.hasOwn(STANDARD_FIELDS, field) || field.startsWith('variables.')) return field
      return `variables.${field}`
    })
  return [...new Set(fields)].filter((field) => !Object.hasOwn(BASE_FIELDS, field))
}

function examplePayload(mappings) {
  const mapping = mappings.find((item) => item.is_active) || mappings[0]
  const payload = {
    enquiry_id: 'ENQ1001',
    enquiry_type: mapping?.enquiry_type || 'your_enquiry_type',
    phone: '919876543210',
  }
  const variables = []
  for (const field of requiredFields(mapping)) {
    if (field.startsWith('variables.')) {
      const name = field.slice('variables.'.length)
      variables.push([name, Object.hasOwn(SAMPLE_VALUES, name) ? SAMPLE_VALUES[name] : `Sample ${name.replaceAll('_', ' ')}`])
    } else {
      payload[field] = SAMPLE_VALUES[field]
    }
  }
  if (variables.length) payload.variables = Object.fromEntries(variables)
  return payload
}

function apiBaseUrl() {
  return (import.meta.env.VITE_API_BASE_URL || window.location.origin).replace(/\/+$/, '')
}

const MEDIA_MESSAGE_SAMPLES = {
  image: {
    media_url: 'https://your-server.example.com/media/sample-image.jpg',
    text: 'Sample image caption',
  },
  video: {
    media_url: 'https://your-server.example.com/media/sample-video.mp4',
    text: 'Sample video caption',
  },
  document: {
    media_url: 'https://your-server.example.com/files/sample-document.pdf',
    filename: 'sample-document.pdf',
    text: 'Here is the document',
  },
  audio: {
    media_url: 'https://your-server.example.com/media/sample-audio.mp3',
  },
}

function requestExample(path, payload, extraHeaders = {}) {
  const hasBody = payload !== undefined
  const headerLines = Object.entries(extraHeaders).map(([name, value]) =>
    `    ${JSON.stringify(name)}: ${JSON.stringify(value)},\n`).join('')
  const body = hasBody ? JSON.stringify(payload, null, 2).replaceAll('\n', '\n  ') : ''

  return `const apiKey = process.env.PING_API_KEY
if (!apiKey) throw new Error('Set PING_API_KEY in your environment')

const response = await fetch(${JSON.stringify(apiBaseUrl() + path)}, {
${hasBody ? "  method: 'POST',\n" : ''}  headers: {
    Authorization: 'Bearer ' + apiKey,
    Accept: 'application/json',
${hasBody ? "    'Content-Type': 'application/json',\n" : ''}${headerLines}  },
${hasBody ? `  body: JSON.stringify(${body}),\n` : ''}})
const result = await response.json()
if (!response.ok) {
  throw new Error(result.error?.message || result.message || \`HTTP \${response.status}\`)
}
console.log(result)`
}

export function buildSendMessageExample() {
  return requestExample('/api/v1/messages', {
    to: '+919876543210',
    name: 'Sample Customer',
    type: 'text',
    text: 'Hello from Aayojan AI Ping',
  }, { 'Idempotency-Key': 'order-1001' })
}

export function buildTemplateMessageExample() {
  return requestExample('/api/v1/messages', {
    to: '+919876543210',
    type: 'template',
    template: {
      name: 'approved_template_name',
      language: 'en_US',
      params: ['Sample Customer'],
    },
  })
}

export function buildMediaMessageExample(type) {
  const sample = MEDIA_MESSAGE_SAMPLES[type]
  return requestExample('/api/v1/messages', {
    to: '+919876543210',
    type,
    ...sample,
  })
}

export function buildRegisterWebhookExample() {
  return requestExample('/api/v1/webhooks', {
    url: 'https://your-server.example.com/webhooks/ping',
    events: ['message.received', 'message.status_updated', 'conversation.created'],
    is_active: true,
  })
}

export function buildFetchExample(mappings) {
  return requestExample('/api/v1/enquiries', examplePayload(mappings))
}

export function CopyButton({ value, label = 'Copy', copiedLabel = label, toast }) {
  return (
    <button
      type="button"
      className="button button-sm button-secondary"
      onClick={async () => {
        try {
          if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(value)
          } else {
            const field = document.createElement('textarea')
            field.value = value
            field.setAttribute('readonly', '')
            field.style.position = 'fixed'
            field.style.opacity = 0
            document.body.append(field)
            try {
              field.select()
              if (!document.execCommand?.('copy')) throw new Error('Clipboard unavailable')
            } finally {
              field.remove()
            }
          }
          toast.success(`${copiedLabel} copied.`)
        } catch {
          toast.error('Select and copy the text manually.')
        }
      }}
    >
      <Icon name="copy" size={15} /> {label}
    </button>
  )
}

// Selected mapping ka payload test endpoint ko bhejkar HTTP result dikhata hai.
function EnquiryApiTest({ mapping, selectedKey, disabled }) {
  const id = useId()
  const pending = useRef(false)
  const [payload, setPayload] = useState(() => JSON.stringify({
    ...examplePayload([mapping]),
    enquiry_id: `TEST-${Date.now()}`,
    phone: '',
  }, null, 2))
  const [busy, setBusy] = useState(false)
  const [confirmed, setConfirmed] = useState(false)
  const [result, setResult] = useState(null)

  async function submit(event) {
    event.preventDefault()
    if (pending.current || !confirmed || disabled) return

    let data
    try {
      data = JSON.parse(payload)
      if (data?.enquiry_type !== mapping.enquiry_type || !/^\+[1-9]\d{6,14}$/.test(data?.phone ?? '')) {
        throw new Error('Keep the selected enquiry type and enter a WhatsApp test number with its country code, starting with +.')
      }
    } catch (error) {
      setResult({ error: error instanceof SyntaxError ? 'Enter valid request JSON.' : error.message })
      return
    }

    pending.current = true
    setBusy(true)
    setResult(null)
    try {
      const response = await api.post(`/api/app/api-keys/${selectedKey.id}/test`, data)
      setResult({ status: response.status, body: response.data })
      setConfirmed(false)
    } catch (error) {
      setResult(error.response
        ? { status: error.response.status, body: error.response.data }
        : { error: 'No response received. Check API Logs before retrying with the same enquiry ID.' })
    } finally {
      pending.current = false
      setBusy(false)
    }
  }

  return <section className="api-config-card">
    <div className="api-subheading"><h3>Test this enquiry mapping</h3></div>
    <p>This sends a real WhatsApp template using <strong>{selectedKey.name}</strong> and your workspace session. Use a number you control.</p>
    {disabled ? <p className="muted">Select an active key with <code>enquiries:send</code> and complete the template mapping to run a test.</p> :
      <form className="settings-panel-stack" onSubmit={submit}>
        <label className="field-label" htmlFor={id}>Request JSON</label>
        <textarea id={id} className="input" rows={10} spellCheck={false} value={payload} disabled={busy}
          onChange={(event) => { setPayload(event.target.value); setConfirmed(false) }} />
        <label className="checkbox-label">
          <input type="checkbox" checked={confirmed} disabled={busy} onChange={(event) => setConfirmed(event.target.checked)} />
          I confirm this number can receive my test message.
        </label>
        <div className="settings-actions">
          <button className="button button-primary" disabled={!confirmed || busy}>{busy ? 'Sending…' : 'Send test enquiry'}</button>
        </div>
      </form>}
    {result && <div role="status">
      {result.error ? <p>{result.error}</p> : <>
        <strong>HTTP {result.status}</strong>
        <pre className="api-code-block"><code>{JSON.stringify(result.body, null, 2)}</code></pre>
      </>}
    </div>}
  </section>
}

export default function ApiEnquiryGuide({ selectedKey, keyUsable, mappings, loading, error, toast }) {
  const fieldId = useId()
  const [selectedType, setSelectedType] = useState('')
  const activeMappings = mappings.filter((mapping) => mapping.is_active)
  const mapping = activeMappings.find((item) => item.enquiry_type === selectedType) || activeMappings[0]

  const required = mapping ? requiredFields(mapping) : []
  const missing = mapping?.missing_requirements ?? []
  const fields = mapping ? [
    ...Object.entries(BASE_FIELDS).map(([name, description]) => ({ name, description, required: true })),
    ...required.map((name) => ({ name, description: STANDARD_FIELDS[name] || 'Text value mapped to this WhatsApp template.', required: true })),
    ...Object.entries(STANDARD_FIELDS).filter(([name]) => !required.includes(name)).map(([name, description]) => ({ name, description, required: false })),
  ] : []
  const enquiryExample = mapping ? buildFetchExample([mapping]) : ''
  const messageExample = buildSendMessageExample()
  const templateMessageExample = buildTemplateMessageExample()
  const conversationsExample = requestExample('/api/v1/conversations?limit=50')
  const messagesExample = requestExample('/api/v1/conversations/CONVERSATION_ID/messages?limit=50')
  const mappingsExample = requestExample('/api/v1/template-mappings')
  const webhookExample = buildRegisterWebhookExample()
  const mediaExamples = Object.keys(MEDIA_MESSAGE_SAMPLES).map((type) => ({
    type,
    code: buildMediaMessageExample(type),
  }))

  return (
    <div className="settings-panel-stack">
      {error && <p className="alert alert-error" role="alert">{error}</p>}
      <section className="api-config-card">
        <div className="api-subheading"><h3>Run the API from your server</h3></div>
        <p>Download the Node.js demo and set <code>PING_API_BASE_URL</code> to <code>{apiBaseUrl()}</code> and <code>PING_API_KEY</code> to the key you copied at creation. Keep the key in your server environment.</p>
        <pre className="api-code-block"><code>{'node ping-api-demo.mjs\nnode ping-api-demo.mjs --types\nnode ping-api-demo.mjs --send-enquiry enquiry.json'}</code></pre>
        <p>The first command checks authentication without sending a message. The second lists configured enquiry fields. The third sends a real WhatsApp template using the JSON file.</p>
        <a className="button button-sm button-secondary" href="/assets/ping-api-demo.mjs" download>Download Node.js demo</a>
      </section>
      <section className="api-config-card">
        <div className="api-subheading"><h3>Template mappings API</h3></div>
        <p>Use a key with <code>template-mappings:read</code> to get mapping names, template names, and message content as JSON.</p>
        <pre className="api-code-block"><code>{mappingsExample}</code></pre>
        <CopyButton value={mappingsExample} label="Copy JavaScript" toast={toast} />
      </section>
      {mapping && <>
        <div className="field">
          <label className="field-label" htmlFor={fieldId}>Send Enquiry</label>
          <select className="select" id={fieldId} value={mapping.enquiry_type} onChange={(event) => setSelectedType(event.target.value)}>
            {activeMappings.map((item) => (
              <option key={item.enquiry_type} value={item.enquiry_type}>{item.enquiry_type}</option>
            ))}
          </select>
          <p className="muted">{mapping.template_name} ({mapping.template_language})</p>
        </div>
        <div>
          <div className="panel-header api-block-header">
            <h3>JavaScript example</h3>
            <CopyButton value={enquiryExample} label="Copy JavaScript" toast={toast} />
          </div>
          <p>Save as an <code>.mjs</code> file and run with Node.js. Set <code>PING_API_KEY</code> in your environment and replace the sample values before sending.</p>
          <pre className="api-code-block"><code>{enquiryExample}</code></pre>
        </div>
        <EnquiryApiTest key={mapping.enquiry_type} mapping={mapping} selectedKey={selectedKey}
          disabled={!keyUsable || !selectedKey.scopes?.includes('enquiries:send') || missing.length > 0} />
      </>}
      <section className="api-config-card">
        <div className="api-subheading"><h3>Send WhatsApp messages</h3></div>
        <p>Send text, approved-template, or supported media messages from your server. Use an API key with the <code>messages:send</code> scope; keep the key out of browser code.</p>
        <p className="guidance">The recipient must be an international number beginning with <code>+</code>. Use a unique <code>Idempotency-Key</code> when retrying the same request.</p>
        <pre className="api-code-block"><code>{messageExample}</code></pre>
        <div className="settings-actions api-row-actions">
          <CopyButton value={messageExample} label="Copy send example" copiedLabel="Send example" toast={toast} />
        </div>
        <div className="api-subheading"><h3>Send an approved template</h3></div>
        <p className="guidance">Replace the template name, language, and sample parameters with values from an approved WhatsApp template. The template must be approved; arbitrary, unapproved templates cannot be sent.</p>
        <pre className="api-code-block"><code>{templateMessageExample}</code></pre>
        <div className="settings-actions api-row-actions">
          <CopyButton value={templateMessageExample} label="Copy template example" copiedLabel="Template example" toast={toast} />
        </div>
        <div className="api-subheading"><h3>Send image, video, document, or audio</h3></div>
        <p className="guidance">Replace each sample link with a publicly reachable HTTPS media URL. These direct media messages, like text messages, can only be sent within 24 hours of the customer’s last message. Outside that window, send an approved template instead. A template with a media header must use media that matches its approved header format.</p>
        {mediaExamples.map(({ type, code }) => (
          <div key={type}>
            <div className="panel-header api-block-header">
              <h4>{type[0].toUpperCase() + type.slice(1)} example</h4>
              <CopyButton value={code} label={`Copy ${type} example`} copiedLabel={`${type} example`} toast={toast} />
            </div>
            <pre className="api-code-block"><code>{code}</code></pre>
          </div>
        ))}
      </section>

      <section className="api-config-card">
        <div className="api-subheading"><h3>Receive messages and statuses</h3></div>
        <p>For live inbound messages, register a public HTTPS callback with the <code>webhooks:manage</code> scope and subscribe to <code>message.received</code>. Delivery-status changes are sent as <code>message.status_updated</code>.</p>
        <p className="guidance">The callback is queued for delivery. When your queue uses an asynchronous driver, keep a Laravel queue worker running. Save the signing secret returned when creating the endpoint. Verify <code>X-Wacrm-Signature</code> using the raw request body and <code>HMAC-SHA256(secret, timestamp + &quot;.&quot; + raw_body)</code>; compare signatures safely.</p>
        <pre className="api-code-block"><code>{webhookExample}</code></pre>
        <div className="settings-actions api-row-actions">
          <CopyButton value={webhookExample} label="Copy webhook setup" copiedLabel="Webhook setup" toast={toast} />
        </div>
        <p className="guidance">To fetch existing conversation history, use a key with <code>conversations:read</code> to list conversations and <code>messages:read</code> to read their messages:</p>
        <pre className="api-code-block"><code>{conversationsExample}</code></pre>
        <CopyButton value={conversationsExample} label="Copy conversations example" toast={toast} />
        <p>Replace <code>CONVERSATION_ID</code> with an ID from the conversations response.</p>
        <pre className="api-code-block"><code>{messagesExample}</code></pre>
        <CopyButton value={messagesExample} label="Copy messages example" toast={toast} />
        <p className="muted">Webhook events: <code>message.received</code> includes the conversation and message IDs, type, and text; <code>message.status_updated</code> includes the WhatsApp message ID and status. Webhook callbacks are separate from Meta’s incoming webhook configured for this CRM.</p>
      </section>

      {!mapping ? (
        <section className="api-config-card">
          <div className="api-subheading"><h3>Enquiry integration</h3></div>
          <p className="muted">
            {loading
              ? 'Loading template mappings for enquiry-specific examples.'
              : error
                ? 'Enquiry examples are unavailable because the template mappings could not be loaded.'
                : <>Add an active template mapping to generate enquiry-specific integration examples. This is only needed for <code>POST /api/v1/enquiries</code>; the send and receive guides above work independently.</>}
          </p>
        </section>
      ) : (
        <>
      <div className="api-guide-notes">
        <section>
          <strong>Server-side API request</strong>
          <p>Send requests from your application’s server using the bearer key for <strong>{selectedKey?.name || 'this application'}</strong>. Keep the key out of browser code. Examples use sample values and a placeholder key.</p>
        </section>
        <section>
          <strong>Media stays in the CRM</strong>
          <p>Upload template header media in the mapping configuration. Do not send media files, URLs, or media IDs with an enquiry.</p>
        </section>
      </div>
      <p className="guidance">
        Use <code>GET /api/v1/enquiry-types</code> with the same bearer authentication to list this key’s active enquiry types. Add <code>?include=fields</code> to see the request fields configured for each type.
      </p>
      {missing.length > 0 && (
        <div className="alert alert-warning" role="status">
          <strong>Complete this mapping before sending enquiries.</strong>
          <ul>{missing.map((requirement) => <li key={requirement}>{requirement}</li>)}</ul>
        </div>
      )}
      <div className="table-wrap">
        <table className="data-table">
          <thead><tr><th scope="col">Request field</th><th scope="col">Requirement</th><th scope="col">Description</th></tr></thead>
          <tbody>
            {fields.map((field) => (
              <tr key={field.name}>
                <th scope="row"><code>{field.name}</code></th>
                <td>{field.required ? 'Required' : 'Optional'}</td>
                <td className="wrap-cell">{field.description}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="api-guide-notes api-guide-response">
        <section>
          <strong>Responses and retries</strong>
          <p>A new send returns <code>201</code>. A request that is still awaiting WhatsApp confirmation or reuses an enquiry ID returns <code>409</code>. Use a unique <code>enquiry_id</code> per enquiry and do not retry a pending request with a new ID.</p>
        </section>
        <section>
          <strong>Custom template fields</strong>
          <p>Custom values appear under the <code>variables</code> object in the generated request. Include only the required fields shown above; standard fields not used by this template are optional.</p>
        </section>
      </div>
        </>
      )}
    </div>
  )
}
