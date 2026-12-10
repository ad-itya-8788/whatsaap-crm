export const endpoints = [
  { id: 'mappings', name: 'Template Mappings', method: 'GET', path: '/api/v1/template-mappings', scope: 'template-mappings:read', description: 'List workspace mapping names, WhatsApp template names, and message content.', success: { data: [{ id: 1, name: 'general_enquiry', template_name: 'enquiry_confirmation', template_content: 'Hello {{name}}', template_language: 'en_US', is_active: true }] } },
  { id: 'enquiry', name: 'Send Enquiry', method: 'POST', path: '/api/v1/enquiries', scope: 'enquiries:send', description: 'Send the approved WhatsApp template configured for this application and enquiry type.', success: { data: { message_id: 123, whatsapp_message_id: null, conversation_id: 45, contact_id: 67, enquiry_id: 'ENQ-123', enquiry_type: 'general_enquiry', template_name: 'enquiry_confirmation', status: 'queued' } } },
  { id: 'types', name: 'Enquiry Types', method: 'GET', path: '/api/v1/enquiry-types', scope: 'enquiries:send', description: 'List this application’s active enquiry types and the request fields mapped to each template.', success: { data: ['general_enquiry'], fields: { general_enquiry: ['name'] } } },
  { id: 'templates', name: 'Templates', method: 'GET', path: '/api/v1/templates', scope: 'templates:read', description: 'List all approved templates in this workspace with their content and parameters.', success: { data: [], meta: { page: 1, last_page: 1, total: 0 } } },
  { id: 'me', name: 'Verify API Key', method: 'GET', path: '/api/v1/me', description: 'Verify the bearer key and read its application ID, name, and permissions.', success: { data: { account: { id: 'default', name: 'CRM' }, key: { id: 1, name: 'Example application', scopes: [] } } } },
  { id: 'status', name: 'Message Status', method: 'GET', path: '/api/v1/message-status', scope: 'messages:read', description: 'Read the latest WhatsApp status for a message sent by this API application.', success: { data: { message_id: 123, whatsapp_message_id: 'wamid.example', status: 'sent', status_at: '2026-12-09T08:00:00.000000Z', error_code: null } } },
]

export const errors = [
  ['401', 'unauthorized', 'The API key is invalid, expired, revoked, or inactive.'],
  ['403', 'forbidden', 'The key is missing the required permission.'],
  ['429', 'rate_limited', 'The API key exceeded its request limit.'],
  ['500', 'temporary_unavailable', 'The request could not be confirmed. Check API Logs before retrying a send.'],
]

export const endpointErrors = {
  enquiry: [
    ['400', 'bad_request', 'Check the recipient number, enquiry ID, and request fields.'],
    ['409', 'duplicate_enquiry / pending', 'Reuse the same enquiry ID when checking or retrying a request.'],
    ['422', 'mapping_not_found / template_unavailable / sender_unavailable', 'Check the selected mapping, template approval, and WhatsApp sender.'],
    ['422', 'template_media_unavailable / missing_template_variables', 'Configure the required header media and fill all mapped request fields.'],
  ],
  status: [
    ['400', 'bad_request', 'Enter a valid CRM message ID.'],
    ['404', 'message_not_found', 'The message does not belong to this API application.'],
  ],
}

// CRM configuration se copyable public API base URL banata hai.
export function apiBaseUrl() {
  const currentUrl = new URL(window.location.href)
  const mountPath = currentUrl.pathname.replace(/\/settings(?:\/api-integration)?\/?$/, '').replace(/\/+$/, '')
  const currentBase = currentUrl.origin + mountPath
  const configured = import.meta.env.VITE_API_BASE_URL?.trim()
  if (!configured || ['localhost', '127.0.0.1', '[::1]'].includes(currentUrl.hostname)) return currentBase
  return configured.replace(/\/+$/, '')
}

// Selected mapping ke request fields ko enquiry payload mein rakhta hai.
export function buildEnquiryPayload(mapping, requestId, phone, values) {
  const payload = { enquiry_id: requestId, enquiry_type: mapping?.enquiry_type || '', phone }
  const variables = []
  for (const field of mapping?.api_fields ?? []) {
    if (Object.hasOwn(payload, field)) continue
    if (field.startsWith('variables.')) variables.push([field.slice('variables.'.length), values[field] ?? ''])
    else payload[field] = values[field] ?? ''
  }
  if (values.name) payload.name = values.name
  if (variables.length) payload.variables = Object.fromEntries(variables)
  return payload
}

export function endpointParameters(endpoint, mapping) {
  if (endpoint.id === 'types') return [['include', 'Query · optional', 'Send fields to include the request fields mapped to each enquiry type.']]
  if (endpoint.id === 'status') return [['message_id', 'Query · required', 'CRM message ID returned when the message was created.']]
  if (endpoint.id !== 'enquiry') return []

  return [
    ['enquiry_id', 'JSON · required', 'Unique request ID. Keep the same ID if you retry the same enquiry.'],
    ['name', 'JSON · conditional', 'Required when a template variable is mapped to name.'],
    ['enquiry_type', 'JSON · required', 'Name of an active mapping on the selected API application.'],
    ['phone', 'JSON · required', 'Recipient WhatsApp number, including the international country code.'],
    ...(mapping?.api_fields ?? []).filter((field) => !['enquiry_id', 'enquiry_type', 'phone', 'name'].includes(field))
      .map((field) => [field, 'JSON · required', 'Value configured in the selected template mapping.']),
  ]
}

// Current request se runnable JavaScript example banata hai.
export function buildCode(endpoint, base, payload) {
  const sending = endpoint.method === 'POST'
  const query = sending ? '' : new URLSearchParams(payload).toString()
  const url = base + endpoint.path + (query ? '?' + query : '')
  const body = sending ? `  body: JSON.stringify(${JSON.stringify(payload, null, 2).replaceAll('\n', '\n  ')}),\n` : ''
  return `const apiKey = process.env.PING_API_KEY
if (!apiKey) throw new Error('Set PING_API_KEY in your environment.')

const response = await fetch(${JSON.stringify(url)}, {
  method: '${endpoint.method}',
  headers: {
    Authorization: 'Bearer ' + apiKey,
    Accept: 'application/json',
${sending ? "    'Content-Type': 'application/json',\n" : ''}  },
${body}  signal: AbortSignal.timeout(60_000),
})

const result = await response.json()
if (!response.ok) {
  throw new Error(result.error?.message || result.message || 'HTTP ' + response.status)
}
console.log(result)`
}
