export const REACTION_EMOJIS = ['👍', '❤️', '😂', '😮', '😢', '🙏']

const templateVariablePattern = /\{\{\s*([1-9]\d*|[a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/g

export function extractTemplateVariables(text) {
  const keys = [...new Set(Array.from(String(text || '').matchAll(templateVariablePattern), (match) => match[1]))]
  return keys.every((key) => /^\d+$/.test(key)) ? keys.map(Number).sort((left, right) => left - right) : keys
}

export function renderTemplateBody(text, values = []) {
  const keys = extractTemplateVariables(text)
  return String(text || '').replace(templateVariablePattern, (match, key) => {
    const index = /^\d+$/.test(key) ? Number(key) - 1 : keys.indexOf(key)
    const value = values[Array.isArray(values) ? index : key]
    return value == null || value === '' ? match : String(value)
  })
}

export function templateButtons(template) {
  return Array.isArray(template?.buttons) ? template.buttons : []
}

export function templateButtonParameterLabel(button, index, template) {
  if (template?.category === 'AUTHENTICATION' && button?.url?.startsWith('https://www.whatsapp.com/otp/code/')) return ''
  const type = String(button?.type || '').toUpperCase()
  if (type === 'URL' && extractTemplateVariables(button.url).length > 0) return `URL suffix ${index + 1}`
  if (type === 'COPY_CODE') return `Coupon code ${index + 1}`
  return ''
}

export function isApprovedTemplate(template) {
  const status = String(template?.approval_status || template?.status || '').toUpperCase()
  return status === 'APPROVED'
}

export const templateMediaAccept = {
  IMAGE: 'image/jpeg,image/png',
  VIDEO: 'video/mp4,video/3gpp',
  DOCUMENT: 'application/pdf,text/plain,text/csv,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation',
}

export function templateMediaType(template) {
  const type = String(template?.header_type || '').toUpperCase()
  return Object.hasOwn(templateMediaAccept, type) ? type : ''
}

export function templateMessagePayload(template, values, idempotencyKey, replyToId) {
  const payload = {
    content_type: 'template',
    template_name: template.name,
    template_language: template.language,
    template_params: values.body,
    header_text: values.headerText,
    button_params: values.buttonParams,
    reply_to_message_id: replyToId,
    idempotency_key: idempotencyKey,
  }
  if (!values.headerFile) return payload

  const form = new FormData()
  for (const [key, value] of Object.entries(payload)) {
    if (value == null) continue
    if (typeof value === 'object') {
      for (const [index, entry] of Object.entries(value)) form.append(key + '[' + index + ']', entry)
    } else {
      form.append(key, value)
    }
  }
  form.append('header_file', values.headerFile)
  return form
}

export function blankButtonsPayload() {
  return {
    kind: 'buttons',
    body: '',
    header: '',
    footer: '',
    buttons: [
      { id: 'option_1', title: '' },
      { id: 'option_2', title: '' },
    ],
  }
}

export function blankListPayload() {
  return {
    kind: 'list',
    body: '',
    header: '',
    footer: '',
    button_label: 'View options',
    sections: [{ title: '', rows: [{ id: 'row_1', title: '' }] }],
  }
}

export function interactiveText(payload) {
  return String(payload?.body || payload?.content_text || '')
}
