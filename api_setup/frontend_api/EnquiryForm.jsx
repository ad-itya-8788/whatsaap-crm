
import { useEffect, useId, useRef, useState } from 'react'

const empty = {
  phone: '',
  enquiry_type: '',
  consent: false,
}

const noOptions = {}

const MAX_SUBMIT_ATTEMPTS = 3
const MAX_RETRY_AFTER_SECONDS = 120

export function retryDelayFor(response, attempt) {
  const header = response?.headers?.get?.('Retry-After')
  if (header) {
    const seconds = Number(header)
    const parsed = Number.isFinite(seconds)
      ? seconds
      : (Date.parse(header) - Date.now()) / 1000

    if (Number.isFinite(parsed) && parsed > MAX_RETRY_AFTER_SECONDS) return null
    if (Number.isFinite(parsed) && parsed > 0) return Math.ceil(parsed) * 1000
  }

  return Math.min(1000 * 2 ** Math.max(0, attempt - 1), 8000)
}

export function shouldRetrySubmit(response, body) {
  const code = body?.error?.code
  if (['delivery_restriction', 'pending', 'duplicate_enquiry'].includes(code)) return false
  if ([429, 500, 502, 503, 504].includes(response?.status)) return true
  return code === 'temporary_unavailable'
}

export function resultForResponse(response, body) {
  const data = body?.data
  const error = body?.error
  const code = error?.code
  const status = response?.status
  const retryAfter = response?.headers?.get?.('Retry-After')

  if (response?.ok && data?.message_id && ['queued', 'processing', 'accepted', 'sent', 'delivered', 'read'].includes(data.status)) {
    const messages = {
      queued: 'Your message has been queued for delivery.',
      processing: 'The message is being processed.',
      accepted: 'WhatsApp has accepted the message request.',
      sent: 'The WhatsApp message has been sent.',
      delivered: 'The WhatsApp message has been delivered.',
      read: 'The WhatsApp message has been read.',
    }
    return {
      type: 'success',
      title: 'Enquiry submitted successfully!',
      message: messages[data.status],
      status: data.status,
    }
  }

  if (response?.ok && data?.status === 'pending') {
    return {
      type: 'neutral',
      title: 'Enquiry received',
      message: 'The message is pending. Delivery is not yet confirmed.',
      status: 'pending',
    }
  }

  if (code === 'pending' || data?.status === 'pending') {
    return {
      type: 'neutral',
      title: 'Enquiry received',
      message: 'The message is pending. Delivery is not yet confirmed.',
      status: 'pending',
    }
  }

  if (status === 429 || code === 'rate_limited') {
    const seconds = retryAfter ? Number(retryAfter) : null
    return {
      type: 'error',
      title: 'Rate limit reached',
      message: Number.isFinite(seconds) && seconds > 0
        ? `Too many requests. Please try again in ${Math.ceil(seconds)} second${Math.ceil(seconds) === 1 ? '' : 's'}.`
        : 'Too many requests. Please wait a moment and try again.',
      retryable: true,
    }
  }

  if (code === 'delivery_restriction') {
    return {
      type: 'error',
      title: 'Delivery restricted',
      message: 'WhatsApp cannot deliver messages to this number right now. Please contact the school.',
    }
  }

  if (['mapping_not_found', 'template_unavailable', 'sender_unavailable', 'missing_template_variables', 'template_media_unavailable', 'template_configuration'].includes(code)) {
    return {
      type: 'error',
      title: 'Enquiry service not configured',
      message: 'This enquiry type is not configured correctly. Please contact the school.',
    }
  }

  if (['unauthorized', 'forbidden'].includes(code) || status === 401 || status === 403) {
    return {
      type: 'error',
      title: 'Enquiry service unavailable',
      message: 'Online enquiries are not configured correctly. Please contact the school.',
    }
  }

  if (status === 503 || code === 'temporary_unavailable') {
    return {
      type: 'error',
      title: 'Temporary service issue',
      message: 'Online enquiries are temporarily unavailable. Please try again shortly.',
      retryable: true,
    }
  }

  if (status >= 500 || code === 'meta_error') {
    return {
      type: 'error',
      title: 'Message failed',
      message: 'The messaging service could not complete this request. Please try again shortly.',
      retryable: true,
    }
  }

  if (code === 'duplicate_enquiry' || status === 409) {
    return {
      type: 'error',
      title: 'Enquiry already received',
      message: 'This enquiry is already being processed. Please wait for the confirmation.',
    }
  }

  if (code === 'bad_request' || status === 400 || status === 422) {
    return {
      type: 'error',
      title: 'Invalid form details',
      message: typeof error?.message === 'string' && error.message.length <= 200
        ? error.message
        : 'Please check your details and try again.',
    }
  }

  return {
    type: 'error',
    title: 'Message failed',
    message: 'The enquiry could not be confirmed. Please contact the school or try again.',
  }
}

const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds))

const css = `
  .enquiry-shell {
    color-scheme: light dark;
    --primary: #16a34a;
    --surface: light-dark(#ffffff, #151e19);
    --border: light-dark(#dce5df, #34463b);
    --muted: light-dark(#68776e, #a1b3a7);

    display: grid;
    place-items: center;
    min-height: 100dvh;
    padding: 24px;
    box-sizing: border-box;
    background: light-dark(#f0f6f2, #0d1510);
    color: light-dark(#17251c, #edf5ef);
    font: 14px/1.6 system-ui, sans-serif;
  }

  .enquiry-brand {
    display: block;
    width: min(190px, 100%);
    height: 44px;
    object-fit: contain;
    object-position: left center;
  }

  .enquiry-trap {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
  }

  .enquiry-card {
    width: min(100%, 480px);
    box-sizing: border-box;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 20px;
    overflow: hidden;
    box-shadow: 0 15px 50px rgba(0, 50, 20, .09);
  }

  .enquiry-header {
    padding: 28px 24px;
    text-align: center;
    background: linear-gradient(135deg, #064e3b, #15803d);
    color: white;
  }

  .enquiry-logo {
    width: 58px;
    height: 58px;
    margin: 0 auto 14px;
    display: grid;
    place-items: center;
    background: rgba(255,255,255,.14);
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 16px;
  }

  .enquiry-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border: 1px solid rgba(255,255,255,.25);
    background: rgba(255,255,255,.12);
    border-radius: 30px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 1px;
    text-transform: uppercase;
  }

  .enquiry-dot {
    width: 7px;
    height: 7px;
    background: #86efac;
    border-radius: 50%;
  }

  .enquiry-header h1 {
    font-size: 26px;
    line-height: 1.3;
    letter-spacing: -.6px;
    margin: 14px 0 8px;
  }

  .enquiry-header p {
    font-size: 13px;
    color: #dcfce7;
    margin: 0;
  }

  .enquiry-content {
    padding: 28px;
  }

  .enquiry-intro h2 {
    font-size: 19px;
    margin: 0 0 4px;
  }

  .enquiry-intro p {
    font-size: 13px;
    color: var(--muted);
    margin: 0 0 20px;
  }

  .enquiry-notice {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px;
    margin-bottom: 22px;
    border: 1px solid light-dark(#bfdbfe, #28476b);
    border-radius: 10px;
    background: light-dark(#eff6ff, #15283d);
    color: light-dark(#1d4ed8, #93c5fd);
    font-size: 12px;
  }

  .enquiry-notice svg {
    flex-shrink: 0;
    margin-top: 2px;
  }

  .enquiry-card form {
    display: grid;
    gap: 19px;
  }

  .enquiry-field {
    display: grid;
    gap: 7px;
    font-size: 13px;
    font-weight: 600;
  }

  .enquiry-required {
    color: #dc2626;
  }

  .enquiry-input {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 48px;
    padding: 0 13px;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: light-dark(#fafcfb, #101913);
    transition: border-color .2s, box-shadow .2s;
  }

  .enquiry-input:focus-within {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(22,163,74,.12);
  }

  .enquiry-input svg {
    flex-shrink: 0;
    color: var(--muted);
  }

  .enquiry-input input,
  .enquiry-input select {
    width: 100%;
    min-width: 0;
    min-height: 48px;
    box-sizing: border-box;
    background: transparent;
    border: 0;
    outline: none;
    color: inherit;
    font: inherit;
    font-weight: 400;
  }

  .enquiry-input input::placeholder {
    color: var(--muted);
  }

  .enquiry-input select {
    cursor: pointer;
  }

  .enquiry-input option {
    background: var(--surface);
    color: inherit;
  }

  .enquiry-help {
    color: var(--muted);
    font-size: 11px;
    font-weight: 400;
  }

  .enquiry-consent {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 14px;
    background: light-dark(#f0fdf4, #17291e);
    border: 1px solid light-dark(#bbf7d0, #284c35);
    border-radius: 10px;
    font-size: 12px;
    cursor: pointer;
  }

  .enquiry-consent input {
    width: 17px;
    height: 17px;
    margin: 2px 0 0;
    flex-shrink: 0;
    accent-color: var(--primary);
    cursor: pointer;
  }

  .enquiry-submit {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 10px;
    min-height: 50px;
    padding: 13px 18px;
    border: 0;
    border-radius: 10px;
    background: var(--primary);
    color: white;
    font: inherit;
    font-weight: 650;
    cursor: pointer;
    transition: background .2s, transform .2s;
  }

  .enquiry-submit:hover:not(:disabled) {
    background: #15803d;
    transform: translateY(-1px);
  }

  .enquiry-submit:disabled {
    opacity: .55;
    cursor: not-allowed;
  }

  .enquiry-submit:focus-visible {
    outline: 3px solid #86efac;
    outline-offset: 3px;
  }

  .enquiry-result {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 14px;
    border: 1px solid;
    border-radius: 10px;
    font-size: 13px;
  }

  .enquiry-result svg {
    flex-shrink: 0;
    margin-top: 2px;
  }

  .enquiry-success {
    background: light-dark(#f0fdf4, #142d1d);
    border-color: light-dark(#bbf7d0, #285c38);
    color: light-dark(#166534, #86efac);
  }

  .enquiry-error {
    background: light-dark(#fef2f2, #321a1a);
    border-color: light-dark(#fecaca, #713535);
    color: light-dark(#b91c1c, #fca5a5);
  }

  .enquiry-neutral {
    background: light-dark(#eff6ff, #15283d);
    border-color: light-dark(#bfdbfe, #28476b);
    color: light-dark(#1d4ed8, #93c5fd);
  }

  .enquiry-result strong {
    display: block;
    margin-bottom: 3px;
  }

  .enquiry-result p {
    margin: 0;
    overflow-wrap: anywhere;
  }

  .enquiry-footer {
    padding: 18px;
    border-top: 1px solid var(--border);
    text-align: center;
    font-size: 12px;
    color: var(--muted);
    background: light-dark(#fafcfb, #111b15);
  }

  .enquiry-retry {
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
    font-weight: 700;
    text-decoration: underline;
    cursor: pointer;
  }

  .enquiry-footer strong {
    color: var(--primary);
  }

  .enquiry-footer p {
    margin: 4px 0 0;
    font-size: 11px;
  }

  .enquiry-spinner {
    width: 17px;
    height: 17px;
    border: 2px solid rgba(255,255,255,.4);
    border-top-color: white;
    border-radius: 50%;
    animation: enquiry-spin .7s linear infinite;
  }

  @keyframes enquiry-spin {
    to { transform: rotate(360deg); }
  }

  @media (prefers-reduced-motion: reduce) {
    .enquiry-submit,
    .enquiry-input {
      transition: none;
    }

    .enquiry-spinner {
      animation-duration: 2s;
    }
  }

  @media (max-width: 480px) {
    .enquiry-shell {
      padding: 14px;
    }

    .enquiry-content {
      padding: 22px;
    }

    .enquiry-header {
      padding: 24px 18px;
    }

    .enquiry-header h1 {
      font-size: 23px;
    }

    .enquiry-input input,
    .enquiry-input select {
      font-size: 16px;
    }
  }

  .enquiry-shell--public {
    color-scheme: light;
    --primary: #087856;
    --border: #d9e7df;
    --muted: #496358;
    padding: clamp(14px, 4vw, 52px);
    background: radial-gradient(ellipse at 15% 0%, #d6f0e3, transparent 58%), #f3f8f5;
    color: #17362a;
  }

  .enquiry-shell--public .enquiry-card {
    width: min(100%, 880px);
    border-radius: 24px;
    box-shadow: 0 24px 72px #143f2921;
  }

  .enquiry-shell--public .enquiry-header {
    padding: clamp(24px, 4vw, 40px);
    background: radial-gradient(ellipse at 100% 92%, #196c52, transparent 75%), #103d31;
    color: #fff;
    text-align: left;
  }

  .enquiry-shell--public .enquiry-header h1 {
    margin: clamp(22px, 4vw, 44px) 0 12px;
    font-size: clamp(29px, 4vw, 45px);
    line-height: 1.05;
    letter-spacing: -.045em;
    text-wrap: balance;
  }

  .enquiry-shell--public .enquiry-header p {
    max-width: 29ch;
    color: #d6f2e7;
    font-size: 14px;
  }

  .enquiry-shell--public .enquiry-content {
    min-width: 0;
    padding: clamp(20px, 4vw, 40px);
  }

  .enquiry-shell--public .enquiry-field {
    min-width: 0;
    font-size: 14px;
  }

  .enquiry-shell--public .enquiry-input {
    background: #fbfdfb;
    border-radius: 12px;
  }

  .enquiry-shell--public .enquiry-input:focus-within {
    background: #fff;
    box-shadow: 0 0 0 3px #08785624;
  }

  .enquiry-shell--public .enquiry-help,
  .enquiry-shell--public .enquiry-consent {
    font-size: 12px;
    line-height: 1.5;
  }

  .enquiry-shell--public .enquiry-consent {
    background: #edf8f3;
    border-color: #c6e5d8;
  }

  .enquiry-shell--public .enquiry-submit {
    border-radius: 12px;
    box-shadow: 0 6px 16px #08785625;
  }

  .enquiry-shell--public :is(.enquiry-submit, .enquiry-consent input):focus-visible {
    outline: 2px solid #087856;
    outline-offset: 4px;
  }

  .enquiry-shell--public .enquiry-footer {
    background: #f8fbf9;
  }

  @media (min-width: 740px) {
    .enquiry-shell--public .enquiry-card {
      display: grid;
      grid-template-columns: minmax(230px, .72fr) minmax(0, 1fr);
    }

    .enquiry-shell--public .enquiry-header {
      grid-row: 1 / 3;
    }

    .enquiry-shell--public .enquiry-footer {
      grid-column: 2;
    }
  }

`

// Lightweight icons without external dependencies
function Icon({ name, size = 19 }) {
  const paths = {
    school: (
      <>
        <path d="m2 10 10-6 10 6-10 6-10-6Z" />
        <path d="M6 13v5c4 3 8 3 12 0v-5" />
        <path d="M22 10v6" />
      </>
    ),
    user: (
      <>
        <circle cx="12" cy="8" r="4" />
        <path d="M4 21v-2a8 8 0 0 1 16 0v2" />
      </>
    ),
    phone: (
      <path d="M22 16.9v3a2 2 0 0 1-2.2 2 18 18 0 0 1-7.9-2.8 18 18 0 0 1-5.5-5.5 18 18 0 0 1-2.8-7.9A2 2 0 0 1 5.6 3h3a2 2 0 0 1 2 1.7l.6 3a2 2 0 0 1-.6 2l-1.3 1.3a14 14 0 0 0 5.5 5.5l1.3-1.3a2 2 0 0 1 2-.6l2.2.3a2 2 0 0 1 1.7 2Z" />
    ),
    form: (
      <>
        <rect x="5" y="3" width="14" height="18" rx="2" />
        <path d="M9 8h6M9 12h6M9 16h4" />
      </>
    ),
    send: (
      <>
        <path d="m22 2-7 20-4-9-9-4 20-7Z" />
        <path d="M22 2 11 13" />
      </>
    ),
    info: (
      <>
        <circle cx="12" cy="12" r="9" />
        <path d="M12 11v5M12 7h.01" />
      </>
    ),
    check: (
      <>
        <circle cx="12" cy="12" r="9" />
        <path d="m8 12 3 3 5-6" />
      </>
    ),
    error: (
      <>
        <circle cx="12" cy="12" r="9" />
        <path d="m9 9 6 6m0-6-6 6" />
      </>
    ),
  }

  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      {paths[name]}
    </svg>
  )
}

// Convert API enquiry types into readable labels
function formatType(type) {
  return type
    .replace(/[-_]/g, ' ')
    .replace(/\b\w/g, (char) => char.toUpperCase())
}

export default function EnquiryForm({
  apiBaseUrl = '/api/v1',
  typesEndpoint = '/enquiry-types',
  submitEndpoint = '/enquiries',
  requestOptions = noOptions,
  variables,
  publicForm = false,
  logo,
}) {
  const id = useId()

  const [form, setForm] = useState(empty)
  const [types, setTypes] = useState([])
  const [fieldMap, setFieldMap] = useState(null)
  const [loading, setLoading] = useState(true)
  const [loadError, setLoadError] = useState('')
  const [typesAttempt, setTypesAttempt] = useState(0)
  const [sending, setSending] = useState(false)
  const [result, setResult] = useState(null)

  const pending = useRef(false)
  const attempt = useRef(null)

  const base = apiBaseUrl.replace(/\/$/, '')
  const configuredFields = fieldMap?.[form.enquiry_type]
  const mappedFields = !form.enquiry_type ? [] : Array.isArray(configuredFields)
    ? configuredFields.filter((field) => /^(?:name|branch|course|variables\.[a-zA-Z_][a-zA-Z0-9_]*)$/.test(field))
    : ['name']
  const requiredFields = [...new Set(mappedFields)]
  const fieldValue = (field) => {
    if (typeof form[field] === 'string') return form[field]
    const name = field.replace(/^variables\./, '')
    const initial = variables && Object.hasOwn(variables, name) ? variables[name] : null
    return typeof initial === 'string' ? initial : ''
  }

  function updateField(field, value) {
    setForm((previous) => ({
      ...previous,
      [field]: value,
    }))
  }

  // Load enquiry types from the existing API
  useEffect(() => {
    const controller = new AbortController()

    setLoading(true)
    setLoadError('')
    setTypes([])
    setFieldMap(null)
    const timeout = setTimeout(() => {
      controller.abort()
      setLoadError('Enquiry types took too long to load.')
      setLoading(false)
    }, 10000)

    const headers = new Headers(requestOptions.headers)
    headers.set('Accept', 'application/json')

    const querySeparator = typesEndpoint.includes('?') ? '&' : '?'
    fetch(base + typesEndpoint + querySeparator + 'include=fields', {
      ...requestOptions,
      headers,
      method: 'GET',
      signal: controller.signal,
    })
      .then(async (response) => {
        const body = await response.json()

        if (!response.ok) {
          throw new Error('Unable to load enquiry types.')
        }

        if (!Array.isArray(body.data)) {
          throw new Error('Invalid enquiry type response.')
        }
        if (controller.signal.aborted) return

        setTypes(
          [...new Set(
            body.data.filter(
              (type) => typeof type === 'string'
            )
          )]
        )
        setFieldMap(body.fields)
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setLoadError(
            'Unable to load enquiry types.'
          )
        }
      })
      .finally(() => {
        clearTimeout(timeout)
        if (!controller.signal.aborted) {
          setLoading(false)
        }
      })

    return () => {
      clearTimeout(timeout)
      controller.abort()
    }
  }, [base, typesEndpoint, requestOptions, typesAttempt])

  // Submit enquiry through the existing API
  async function submit(event) {
    event.preventDefault()

    if (pending.current) return

    if (!form.consent) {
      setResult({
        type: 'error',
        title: 'Consent required',
        message: 'Please confirm WhatsApp consent.',
      })
      return
    }

    if (!types.includes(form.enquiry_type)) {
      setResult({
        type: 'error',
        title: 'Select enquiry type',
        message: 'Please select a valid enquiry type.',
      })
      return
    }

    let phone = form.phone.replace(/[\s().-]/g, '')

    // Automatically add +91 for Indian mobile numbers
    if (/^[6-9]\d{9}$/.test(phone)) {
      phone = '+91' + phone
    }

    if (/^91[6-9]\d{9}$/.test(phone)) {
      phone = '+' + phone
    }

    if (!/^\+[1-9]\d{7,14}$/.test(phone)) {
      setResult({
        type: 'error',
        title: 'Invalid details',
        message: 'Enter a valid WhatsApp mobile number.',
      })
      return
    }

    const values = requiredFields.map((field) => [field, fieldValue(field).trim()])
    if (values.some(([, value]) => !value)) {
      setResult({
        type: 'error',
        title: 'Missing enquiry details',
        message: 'Complete the required fields for this enquiry type.',
      })
      return
    }

    const extraValues = Object.fromEntries(values
      .filter(([field]) => field.startsWith('variables.'))
      .map(([field, value]) => [field.slice('variables.'.length), value]))
    const templateValues = Object.fromEntries(values.filter(([field]) => !field.startsWith('variables.')))
    const payload = {
      consent: form.consent,
      enquiry_type: form.enquiry_type,
      phone,
      ...templateValues,
      ...(publicForm ? { website: form.website || '' } : {}),
      variables: Object.keys(extraValues).length ? { ...variables, ...extraValues } : variables,
    }

    const signature = JSON.stringify(payload)

    // Reuse enquiry ID when retrying the same request
    if (attempt.current?.signature !== signature) {
      if (!globalThis.crypto?.randomUUID) {
        setResult({
          type: 'error',
          title: 'Secure connection required',
          message: 'Please open this form using HTTPS.',
        })
        return
      }

      attempt.current = {
        signature,
        id: globalThis.crypto.randomUUID(),
      }
    }

    pending.current = true
    setSending(true)
    setResult(null)

    try {
      const headers = new Headers(requestOptions.headers)

      headers.set('Accept', 'application/json')
      headers.set('Content-Type', 'application/json')

      for (let tryNumber = 1; tryNumber <= MAX_SUBMIT_ATTEMPTS; tryNumber += 1) {
        let response
        let body

        try {
          response = await fetch(base + submitEndpoint, {
            ...requestOptions,
            method: 'POST',
            headers,
            body: JSON.stringify({
              ...payload,
              enquiry_id: attempt.current.id,
            }),
          })
          body = await response.json().catch(() => null)
        } catch {
          if (tryNumber < MAX_SUBMIT_ATTEMPTS) {
            await sleep(1000 * 2 ** (tryNumber - 1))
            continue
          }

          setResult({
            type: 'error',
            title: 'Temporary connection issue',
            message: 'Unable to connect to the enquiry service. Please try again shortly.',
          })
          return
        }

        const outcome = resultForResponse(response, body)

        if (outcome.type === 'success' || (publicForm && outcome.type === 'neutral')) {
          attempt.current = null
          setForm(empty)
          setResult(outcome)
          return
        }

        const canRetry = outcome.retryable && shouldRetrySubmit(response, body)
        if (canRetry && tryNumber < MAX_SUBMIT_ATTEMPTS) {
          const delay = retryDelayFor(response, tryNumber)
          if (delay !== null) {
            await sleep(delay)
            continue
          }
        }

        setResult(outcome)
        return
      }
    } finally {
      pending.current = false
      setSending(false)
    }
  }

  return (
    <main className={publicForm ? 'enquiry-shell enquiry-shell--public' : 'enquiry-shell'}>
      <style>{css}</style>

      <section
        className="enquiry-card"
        aria-labelledby={id}
      >
        {/* Header */}
        <header className="enquiry-header">
          {publicForm ? <>
            <img className="enquiry-brand" src={logo} alt="Aayojan AI Ping" />
            <h1 id={id}>Admin Enquiry Form</h1>
            <p>Share your details to receive WhatsApp updates about your enquiry.</p>
          </> : <>
          <div className="enquiry-logo">
            <Icon name="school" size={32} />
          </div>

          <span className="enquiry-badge">
            <span className="enquiry-dot" />
            API Testing Mode
          </span>

          <h1 id={id}>School Enquiry Form</h1>

          <p>
            WhatsApp API Integration & Template Testing
          </p>
          </>}
        </header>

        <div className="enquiry-content">
          {!publicForm && <>
          <div className="enquiry-intro">
            <h2>Parent Information</h2>
            <p>
              Enter parent details to test automated
              WhatsApp messaging.
            </p>
          </div>

          {/* Testing notice */}
          <div className="enquiry-notice">
            <Icon name="info" size={18} />

            <div>
              <strong>API Testing Environment</strong>
              <br />
              This form is for integration testing only.
              Submitting may send a real WhatsApp template
              message to the entered number.
            </div>
          </div>

          </>}
          <form onSubmit={submit}>
            {publicForm && <div className="enquiry-trap" aria-hidden="true">
              <label>Leave this field empty<input tabIndex={-1} autoComplete="off" value={form.website || ''}
                onChange={(event) => updateField('website', event.target.value)} /></label>
            </div>}
            {/* Mobile number */}
            <label className="enquiry-field">
              <span>
                {publicForm ? 'WhatsApp Mobile Number' : 'Parent Mobile Number'}
                <span className="enquiry-required"> *</span>
              </span>

              <div className="enquiry-input">
                <Icon name="phone" />

                <input
                  required
                  type="tel"
                  inputMode="tel"
                  maxLength={50}
                  autoComplete="tel"
                  placeholder="+91 98765 43210"
                  value={form.phone}
                  disabled={sending}
                  onChange={(e) =>
                    updateField('phone', e.target.value)
                  }
                />
              </div>

              <span className="enquiry-help">
                +91 is automatically added to valid Indian
                mobile numbers.
              </span>
            </label>

            {/* Enquiry type */}
            <label className="enquiry-field">
              <span>
                Enquiry Type
                <span className="enquiry-required"> *</span>
              </span>

              <div className="enquiry-input">
                <Icon name="form" />

                <select
                  required
                  value={form.enquiry_type}
                  disabled={
                    loading || sending || !types.length
                  }
                  onChange={(e) =>
                    updateField(
                      'enquiry_type',
                      e.target.value
                    )
                  }
                >
                  <option value="">
                    {loading
                      ? 'Loading enquiry types...'
                      : 'Select enquiry type'}
                  </option>

                  {types.map((type) => (
                    <option key={type} value={type}>
                      {formatType(type)}
                    </option>
                  ))}
                </select>
              </div>

              <span className="enquiry-help">
                The mapped WhatsApp template will be
                selected automatically.
              </span>
            </label>

            {requiredFields.map((field) => (
              <label className="enquiry-field" key={field}>
                <span>
                  {field === 'name' ? (publicForm ? 'Full Name' : 'Parent Name') : formatType(field.replace(/^variables\./, ''))}
                  <span className="enquiry-required" aria-hidden="true"> *</span>
                </span>
                <div className="enquiry-input">
                  <Icon name={field === 'name' ? 'user' : 'form'} />
                  <input
                    required
                    type={field === 'variables.email' ? 'email' : 'text'}
                    maxLength={field === 'variables.email' ? 255 : field.startsWith('variables.') ? 1024 : 255}
                    autoComplete={field === 'name' ? 'name' : undefined}
                    value={fieldValue(field)}
                    disabled={sending}
                    onChange={(event) => updateField(field, event.target.value)}
                  />
                </div>
              </label>
            ))}

            {/* Loading errors */}
            {loadError && (
              <div
                className="enquiry-result enquiry-error"
                role="alert"
              >
                <Icon name="error" />
                <div>
                  {loadError}{' '}
                  <button type="button" className="enquiry-retry" onClick={() => setTypesAttempt((attempt) => attempt + 1)}>
                    Try again
                  </button>
                </div>
              </div>
            )}

            {!loading && !loadError && !types.length && (
              <div
                className="enquiry-result enquiry-neutral"
                role="status"
              >
                <Icon name="info" />
                <div>
                  No enquiry types are currently configured.
                </div>
              </div>
            )}

            {/* WhatsApp consent */}
            <label className="enquiry-consent">
              <input
                required
                type="checkbox"
                checked={form.consent}
                disabled={sending}
                onChange={(e) =>
                  updateField('consent', e.target.checked)
                }
              />

              <span>
                {publicForm ? 'I agree to receive WhatsApp messages about this enquiry at the number I provided.'
                  : 'I confirm that the recipient has agreed to receive WhatsApp messages regarding this school enquiry.'}
              </span>
            </label>

            {/* Submit */}
            <button
              className="enquiry-submit"
              disabled={
                loading ||
                sending ||
                !types.length ||
                !form.consent
              }
              type="submit"
            >
              {sending ? (
                <>
                  <span className="enquiry-spinner" />
                  {publicForm ? 'Submitting…' : 'Sending API Request...'}
                </>
              ) : (
                <>
                  <Icon name="send" />
                  {publicForm ? 'Submit Enquiry' : 'Submit & Test API'}
                </>
              )}
            </button>

            {/* API result */}
            {result && (
              <div
                className={
                  'enquiry-result enquiry-' + result.type
                }
                role={
                  result.type === 'error' ? 'alert' : 'status'
                }
              >
                <Icon
                  name={
                    result.type === 'success'
                      ? 'check'
                      : result.type === 'error'
                      ? 'error'
                      : 'info'
                  }
                />

                <div>
                  <strong>{result.title}</strong>
                  <p>{result.message}</p>
                </div>
              </div>
            )}
          </form>
        </div>

        {/* Footer */}
        <footer className="enquiry-footer">
          Powered by <strong>Aayojan AI Ping</strong>

          {!publicForm && <p>WhatsApp Cloud API · Integration Testing</p>}
        </footer>
      </section>
    </main>
  )
}
