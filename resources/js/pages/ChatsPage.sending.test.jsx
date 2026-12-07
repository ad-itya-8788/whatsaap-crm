// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import api from '../api/client.js'
import { clearInboxCache } from '../lib/realtimeChat.js'
import ChatsPage from './ChatsPage.jsx'

const { owner, observeRealtime, toast } = vi.hoisted(() => ({
  owner: { id: 71, account_owner_id: 71, role: 'owner', is_owner: true, permissions: { inbox: ['view', 'send'] } },
  observeRealtime: vi.fn(),
  toast: { error: vi.fn(), info: vi.fn(), success: vi.fn() },
}))
vi.mock('../context/AuthContext.jsx', () => ({ useAuth: () => ({ user: owner }) }))
vi.mock('../components/common/ToastProvider.jsx', () => ({ useToast: () => toast }))
vi.mock('../lib/navigation.js', () => {
  const params = new URLSearchParams('c=17')
  return { useSearchParams: () => [params, vi.fn()] }
})
vi.mock('../lib/realtime.js', () => ({
  subscribeToRealtime: (handlers) => {
    observeRealtime(handlers)
    return () => {}
  },
}))
vi.mock('../components/common/MemberPresence.jsx', () => ({
  useMemberPresence: () => ({}), PresenceDot: () => null, presenceStatus: () => '',
}))
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn(), defaults: {} },
  apiCacheScopeForUser: () => 'outgoing-test',
  getCachedApiResponse: () => null,
}))

let requests

beforeEach(async () => {
  clearInboxCache()
  requests = []
  const conversations = ['First contact', 'Second contact'].map((name, index) => ({
    id: 17 + index, owner_id: 71, status: 'open', last_inbound_at: new Date().toISOString(),
    contact: { name, phone: '+14155552671' },
  }))
  api.get.mockImplementation(async (url) => {
    if (url === '/api/app/conversations') return { data: { data: conversations, current_page: 1, last_page: 1, total: 2 } }
    if (url.endsWith('/messages')) return { data: { data: [] } }
    return { data: conversations.find((row) => url.endsWith('/' + row.id)) || [] }
  })
  api.post.mockImplementation((url, body, config) => {
    if (!url.endsWith('/messages')) return Promise.resolve({ data: {} })
    return new Promise((resolve, reject) => {
      requests.push({ url, body, config, resolve, reject })
      config?.signal?.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
    })
  })
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }))
  vi.stubGlobal('URL', class extends URL {
    static createObjectURL = vi.fn(() => 'blob:test-preview')
    static revokeObjectURL = vi.fn()
  })
  render(<ChatsPage />)
  await within(screen.getByRole('region', { name: 'Conversation' })).findByText('First contact')
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

function thread() {
  return within(screen.getByRole('region', { name: 'Conversation' }))
}

function compose(text) {
  fireEvent.change(thread().getByRole('textbox', { name: 'Message' }), { target: { value: text } })
}

function send() {
  fireEvent.click(thread().getByRole('button', { name: 'Send message' }))
}

function saved(request, id, status, attributes = {}) {
  const data = request.body instanceof FormData ? Object.fromEntries(request.body) : request.body
  return {
    ...data, id, status, conversation_id: Number(request.url.split('/').at(-2)),
    message_id: 'wamid.' + id, sender_type: 'agent', created_at: new Date().toISOString(),
    ...attributes,
  }
}

test('clears and renders successive text and emoji sends while Meta is still pending', async () => {
  compose('Hello there')
  send()
  expect(thread().getByText('Hello there')).toBeTruthy()
  expect(thread().getByRole('textbox', { name: 'Message' }).value).toBe('')
  expect(screen.getAllByText('Hello there')).toHaveLength(2)

  compose('Hello 👋')
  fireEvent.keyDown(thread().getByRole('textbox', { name: 'Message' }), { key: 'Enter' })
  expect(thread().getByText('Hello 👋')).toBeTruthy()
  expect(requests).toHaveLength(2)
  expect(requests[0].body.idempotency_key).not.toBe(requests[1].body.idempotency_key)

  const handlers = observeRealtime.mock.lastCall[0]
  act(() => handlers.onMessageStatusChanged({ message: saved(requests[0], 21, 'read') }))
  await act(async () => {
    requests[1].resolve({ data: saved(requests[1], 22, 'sent') })
    requests[0].resolve({ data: saved(requests[0], 21, 'sent') })
  })
  expect(thread().getAllByText('Hello there')).toHaveLength(1)
  expect(thread().getByRole('img', { name: 'Read' })).toBeTruthy()
  expect(thread().getByRole('img', { name: 'Sent' })).toBeTruthy()
})

test('shows a local media preview and real upload progress, then safely retries an interrupted request', async () => {
  const input = document.querySelector('input[type="file"]')
  const pdf = new File(['%PDF-1.7'], 'sample.pdf', { type: 'application/pdf' })
  fireEvent.change(input, { target: { files: [pdf] } })
  compose('See attached')
  send()
  expect(thread().getByText('sample.pdf')).toBeTruthy()
  expect(thread().getByText('See attached')).toBeTruthy()
  expect(thread().getByRole('link', { name: 'Download document' }).getAttribute('href')).toBe('blob:test-preview')
  expect(thread().getByRole('progressbar').getAttribute('aria-valuenow')).toBeNull()
  act(() => requests[0].config.onUploadProgress({ loaded: 20, total: 100 }))
  expect(thread().getByRole('progressbar').getAttribute('aria-valuenow')).toBe('20')

  await act(async () => fireEvent.click(thread().getByRole('button', { name: 'Stop upload' })))
  expect(requests[0].config.signal.aborted).toBe(true)
  expect(thread().queryByRole('progressbar')).toBeNull()
  fireEvent.click(thread().getByRole('button', { name: 'Retry safely' }))
  expect(requests[1].body.get('idempotency_key')).toBe(requests[0].body.get('idempotency_key'))
  act(() => requests[1].config.onUploadProgress({ loaded: 100, total: 100 }))
  expect(thread().getByRole('img', { name: 'Uploading attachment to WhatsApp' })).toBeTruthy()

  await act(async () => requests[1].resolve({ data: saved(requests[1], 31, 'sent', {
    media_url: 'meta-media-id', filename: 'sample.pdf', media_type: 'application/pdf', meta: { file_size: pdf.size },
  }) }))
  expect(thread().getAllByText('sample.pdf')).toHaveLength(1)
  expect(thread().getByRole('img', { name: 'Sent' })).toBeTruthy()
  expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:test-preview')
})

test('keeps parallel uploads in their original threads when selection changes', async () => {
  fireEvent.change(document.querySelector('input[type="file"]'), {
    target: { files: [new File(['png'], 'first.png', { type: 'image/png' })] },
  })
  send()
  expect(thread().getByRole('img', { name: 'first.png' })).toBeTruthy()
  fireEvent.click(screen.getByText('Second contact'))
  expect(thread().queryByRole('img', { name: 'first.png' })).toBeNull()
  fireEvent.change(document.querySelector('input[type="file"]'), {
    target: { files: [new File(['mp4'], 'second.mp4', { type: 'video/mp4' })] },
  })
  send()
  expect(thread().getByText(/second\.mp4/)).toBeTruthy()
  expect(requests.map(({ url }) => url)).toEqual([
    '/api/app/conversations/17/messages', '/api/app/conversations/18/messages',
  ])

  await act(async () => requests[0].resolve({ data: saved(requests[0], 41, 'sent', {
    media_url: 'first-media', filename: 'first.png', media_type: 'image/png',
  }) }))
  expect(thread().queryByRole('img', { name: 'first.png' })).toBeNull()
  fireEvent.click(screen.getByText('First contact'))
  expect(thread().getByRole('img', { name: 'first.png' }).getAttribute('src')).toBe('/api/app/messages/41/media')
  expect(thread().queryByText(/second\.mp4/)).toBeNull()
  expect(requests[1].config.signal.aborted).toBe(false)
})
