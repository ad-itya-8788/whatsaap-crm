import { expect, it } from 'vitest'
import {
  resultForResponse,
  retryDelayFor,
  shouldRetrySubmit,
} from '../../api_setup/frontend_api/EnquiryForm.jsx'

function response(status, retryAfter = null) {
  return {
    status,
    ok: status >= 200 && status < 300,
    headers: { get: () => retryAfter },
  }
}

it('maps successful WhatsApp statuses to specific success messages', () => {
  const result = resultForResponse(response(201), {
    data: { message_id: 1, status: 'accepted' },
  })

  expect(result.type).toBe('success')
  expect(result.title).toBe('Enquiry submitted successfully!')
  expect(result.message).toContain('accepted')
})

it('maps rate limits, validation, restrictions, and pending sends without a generic failure', () => {
  expect(resultForResponse(response(429, '5'), {}).title).toBe('Rate limit reached')
  expect(resultForResponse(response(429, '5'), {}).message).toContain('5 seconds')

  const restriction = resultForResponse(response(422), {
    error: { code: 'delivery_restriction', message: 'Technical Meta error 131049' },
  })
  expect(restriction.title).toBe('Delivery restricted')
  expect(restriction.message).not.toContain('131049')

  const validation = resultForResponse(response(422), {
    error: { code: 'bad_request', message: 'The phone field is invalid.' },
  })
  expect(validation.title).toBe('Invalid form details')
  expect(validation.message).toBe('The phone field is invalid.')

  expect(resultForResponse(response(409), {
    error: { code: 'pending', message: 'Awaiting confirmation.' },
  }).type).toBe('neutral')
})

it('only retries temporary failures', () => {
  expect(shouldRetrySubmit(response(429), {})).toBe(true)
  expect(shouldRetrySubmit(response(503), {})).toBe(true)
  expect(shouldRetrySubmit(response(502), { error: { code: 'temporary_unavailable' } })).toBe(true)
  expect(shouldRetrySubmit(response(422), { error: { code: 'bad_request' } })).toBe(false)
  expect(shouldRetrySubmit(response(409), { error: { code: 'pending' } })).toBe(false)
  expect(shouldRetrySubmit(response(422), { error: { code: 'delivery_restriction' } })).toBe(false)
})

it('respects Retry-After and uses bounded exponential backoff', () => {
  expect(retryDelayFor(response(429, '3'), 1)).toBe(3000)
  expect(retryDelayFor(response(429, '999'), 1)).toBeNull()
  expect(retryDelayFor(response(503), 1)).toBe(1000)
  expect(retryDelayFor(response(503), 2)).toBe(2000)
})
