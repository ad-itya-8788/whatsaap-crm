import { useId, useState } from 'react'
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

export function buildCurlExample(mappings) {
  const payload = JSON.stringify(examplePayload(mappings), null, 2)
  return `curl -X POST ${apiBaseUrl()}/api/v1/enquiries \\
  -H "Authorization: Bearer wacrm_live_REPLACE_WITH_YOUR_KEY" \\
  -H "Accept: application/json" \\
  -H "Content-Type: application/json" \\
  -d '${payload}'`
}

export function buildFetchExample(mappings) {
  const payload = JSON.stringify(examplePayload(mappings), null, 2)
  return `const response = await fetch('${apiBaseUrl()}/api/v1/enquiries', {
  method: 'POST',
  headers: {
    Authorization: 'Bearer wacrm_live_REPLACE_WITH_YOUR_KEY',
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  body: JSON.stringify(${payload}),
})

const result = await response.json()
if (!response.ok) {
  throw new Error(result.error?.message || result.message || 'Enquiry request failed')
}`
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

export default function ApiEnquiryGuide({ selectedKey, mappings, loading, error, toast }) {
  const fieldId = useId()
  const [selectedType, setSelectedType] = useState('')
  const activeMappings = mappings.filter((mapping) => mapping.is_active)
  const mapping = activeMappings.find((item) => item.enquiry_type === selectedType) || activeMappings[0]

  if (loading) return (
    <div className="loading-state loading-state--cyan loading-state--compact" role="status" aria-label="Loading integration guide">
      <span className="loading-state__ring"><Icon name="key" /></span>
      <span className="loading-state__title">Loading Integration Guide</span>
      <span className="loading-state__message">Preparing the setup instructions.</span>
    </div>
  )
  if (error) return <p className="alert alert-error" role="alert">{error}</p>
  if (!mapping) return <p className="muted">Add an active template mapping to generate integration examples.</p>

  const required = requiredFields(mapping)
  const missing = mapping.missing_requirements ?? []
  const fields = [
    ...Object.entries(BASE_FIELDS).map(([name, description]) => ({ name, description, required: true })),
    ...required.map((name) => ({ name, description: STANDARD_FIELDS[name] || 'Text value mapped to this WhatsApp template.', required: true })),
    ...Object.entries(STANDARD_FIELDS).filter(([name]) => !required.includes(name)).map(([name, description]) => ({ name, description, required: false })),
  ]
  const examples = [
    { title: 'cURL', code: buildCurlExample([mapping]) },
    { title: 'JavaScript', code: buildFetchExample([mapping]) },
  ]

  return (
    <div className="settings-panel-stack">
      <div className="field">
        <label className="field-label" htmlFor={fieldId}>Enquiry type</label>
        <select className="select" id={fieldId} value={mapping.enquiry_type} onChange={(event) => setSelectedType(event.target.value)}>
          {activeMappings.map((item) => (
            <option key={item.enquiry_type} value={item.enquiry_type}>{item.enquiry_type}</option>
          ))}
        </select>
        <p className="muted">{mapping.template_name} ({mapping.template_language})</p>
      </div>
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
      {examples.map(({ title, code }) => (
        <div key={title}>
          <div className="panel-header api-block-header">
            <h3>{title} example</h3>
            <CopyButton value={code} label={`Copy ${title}`} copiedLabel={`${title} example`} toast={toast} />
          </div>
          <pre className="api-code-block"><code>{code}</code></pre>
        </div>
      ))}
    </div>
  )
}
