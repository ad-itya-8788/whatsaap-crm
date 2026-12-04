// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest'
import api, {
  apiCacheScopeForUser,
  clearApiCache,
  createApiCacheAdapter,
  getCachedApiResponse,
  startPrivateSession,
  stopPrivateSession,
} from './client.js'
import { getInboxMessages, setInboxMessages } from '../lib/realtimeChat.js'

afterEach(() => {
  stopPrivateSession()
  clearApiCache()
})

function jsonResponse(config, data = { value: 1 }) {
  return Promise.resolve({ data: JSON.stringify(data), status: 200, headers: {}, config })
}

it('blocks private requests as a guest and cancels pending work during sign-out', async () => {
  const adapter = vi.fn((config) => new Promise((resolve, reject) => {
    config.signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
  }))

  await expect(api.get('/api/app/presence', { adapter })).rejects.toMatchObject({ code: 'ERR_CANCELED' })
  expect(adapter).not.toHaveBeenCalled()

  startPrivateSession()
  const request = api.get('/api/app/presence', { adapter })
  const canceled = expect(request).rejects.toMatchObject({ code: 'ERR_CANCELED' })
  await vi.waitFor(() => expect(adapter).toHaveBeenCalledTimes(1))
  stopPrivateSession()
  await canceled

  await expect(api.get('/api/app/conversations', { adapter })).rejects.toMatchObject({ code: 'ERR_CANCELED' })
  expect(adapter).toHaveBeenCalledTimes(1)
})

it('closes the session after a private 401 and leaves public requests available', async () => {
  startPrivateSession()
  const expired = vi.fn((config) => Promise.reject({ config, response: { status: 401 } }))
  const unauthorized = vi.fn()
  window.addEventListener('wacrm:unauthorized', unauthorized, { once: true })
  await expect(api.get('/session/user', { adapter: expired })).rejects.toMatchObject({ response: { status: 401 } })
  expect(unauthorized).toHaveBeenCalledTimes(1)
  await expect(api.get('/api/app/notifications/unread-count', { adapter: expired })).rejects.toMatchObject({ code: 'ERR_CANCELED' })
  expect(expired).toHaveBeenCalledTimes(1)

  const publicRequest = vi.fn(() => Promise.resolve({ data: {} }))
  await expect(api.post('/api/login', {}, { adapter: publicRequest })).resolves.toMatchObject({ data: {} })
})

it('keeps the browser signed in when a module returns 401 but the web session is valid', async () => {
  startPrivateSession()
  const original = api.defaults.adapter
  const adapter = vi.fn((config) => config.url === '/session/user'
    ? Promise.resolve({ data: { user: { id: 1 } } })
    : Promise.reject({ config, response: { status: 401 } }))
  api.defaults.adapter = adapter
  try {
    await expect(api.get('/api/app/inbox/unread-count')).rejects.toMatchObject({ response: { status: 401 } })
    expect(adapter.mock.calls.map(([config]) => config.url)).toEqual(['/api/app/inbox/unread-count', '/session/user'])
    await expect(api.get('/session/user')).resolves.toMatchObject({ data: { user: { id: 1 } } })
  } finally {
    api.defaults.adapter = original
  }
})

it('serves recent private GET responses from the user-scoped cache and invalidates them after a mutation', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(41)

  try {
    await api.get('/api/app/cache-test')
    await api.get('/api/app/cache-test')
    expect(transport).toHaveBeenCalledTimes(1)

    await api.post('/api/app/cache-test')
    await api.get('/api/app/cache-test')
    expect(transport).toHaveBeenCalledTimes(3)

    startPrivateSession(42)
    await api.get('/api/app/cache-test')
    expect(transport).toHaveBeenCalledTimes(4)
  } finally {
    api.defaults.adapter = original
  }
})

it('clears in-memory Inbox data when the authenticated cache scope changes', () => {
  const firstUserScope = apiCacheScopeForUser({ id: 401, workspace_id: 1 })
  startPrivateSession(401, firstUserScope)
  setInboxMessages(firstUserScope, 12, { messages: [{ id: 1 }], cursor: null })
  expect(getInboxMessages(firstUserScope, 12)).not.toBeNull()

  startPrivateSession(402, apiCacheScopeForUser({ id: 402, workspace_id: 2 }))
  expect(getInboxMessages(firstUserScope, 12)).toBeNull()
})

it('deduplicates concurrent private GET requests while preserving each caller response config', async () => {
  const original = api.defaults.adapter
  let resolveResponse
  const transport = vi.fn((config) => new Promise((resolve) => {
    resolveResponse = () => resolve({ data: JSON.stringify({ value: 2 }), status: 200, headers: {}, config })
  }))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(51)

  try {
    const first = api.get('/api/app/shared')
    const second = api.get('/api/app/shared')
    await vi.waitFor(() => expect(transport).toHaveBeenCalledTimes(1))
    resolveResponse()
    const [firstResult, secondResult] = await Promise.all([first, second])
    expect(firstResult.data).toEqual({ value: 2 })
    expect(secondResult.data).toEqual({ value: 2 })
    expect(firstResult.config).not.toBe(secondResult.config)
  } finally {
    api.defaults.adapter = original
  }
})

it('cancels a stale GET consumer without aborting another consumer of the same request', async () => {
  const original = api.defaults.adapter
  let resolveResponse
  const transport = vi.fn((config) => new Promise((resolve) => {
    resolveResponse = () => resolve({ data: JSON.stringify({ value: 3 }), status: 200, headers: {}, config })
  }))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(61)

  try {
    const controller = new AbortController()
    const stale = api.get('/api/app/shared-cancel', { signal: controller.signal })
    const active = api.get('/api/app/shared-cancel')
    await vi.waitFor(() => expect(transport).toHaveBeenCalledTimes(1))
    controller.abort()
    await expect(stale).rejects.toMatchObject({ code: 'ERR_CANCELED' })
    resolveResponse()
    await expect(active).resolves.toMatchObject({ data: { value: 3 } })
    expect(transport).toHaveBeenCalledTimes(1)
  } finally {
    api.defaults.adapter = original
  }
})

it('isolates cached responses by workspace and effective permissions', () => {
  const owner = { id: 8, workspace_id: 2, role_id: 1, module_access: ['contacts', 'inbox'] }
  expect(apiCacheScopeForUser(owner)).not.toBe(apiCacheScopeForUser({ ...owner, workspace_id: 3 }))
  expect(apiCacheScopeForUser(owner)).not.toBe(apiCacheScopeForUser({ ...owner, module_access: ['contacts'] }))
})

it('keeps stable GET responses longer while expiring live conversation data quickly', async () => {
  const original = api.defaults.adapter
  const initialTime = Date.now()
  let time = initialTime
  const now = vi.spyOn(Date, 'now').mockImplementation(() => time)
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(71)

  try {
    await api.get('/api/app/tags')
    expect(getCachedApiResponse('/api/app/tags')).toMatchObject({
      data: { value: 1 },
      isFresh: true,
    })
    time += 30_000
    await api.get('/api/app/tags')
    expect(transport).toHaveBeenCalledTimes(1)

    await api.get('/api/app/conversations')
    time += 31_000
    await api.get('/api/app/conversations')
    expect(transport).toHaveBeenCalledTimes(3)

    time += 300_000
    expect(getCachedApiResponse('/api/app/tags')).toMatchObject({ isFresh: false })
    time += 1_800_000
    expect(getCachedApiResponse('/api/app/tags')).toBeNull()
  } finally {
    api.defaults.adapter = original
    now.mockRestore()
  }
})

it('reuses dashboard responses for a minute before refreshing them', async () => {
  const original = api.defaults.adapter
  const initialTime = Date.now()
  let time = initialTime
  const now = vi.spyOn(Date, 'now').mockImplementation(() => time)
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(72)

  try {
    await api.get('/api/app/dashboard/overview', { params: { days: 7 } })
    time += 59_999
    await api.get('/api/app/dashboard/overview', { params: { days: 7 } })
    expect(transport).toHaveBeenCalledTimes(1)

    time += 1
    await api.get('/api/app/dashboard/overview', { params: { days: 7 } })
    expect(transport).toHaveBeenCalledTimes(2)
  } finally {
    api.defaults.adapter = original
    now.mockRestore()
  }
})

it('caches notification history but always refreshes unread counts', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(81)

  try {
    await api.get('/api/app/notifications', { params: { page: 1 } })
    await api.get('/api/app/notifications', { params: { page: 1 } })
    await api.get('/api/app/notifications/unread-count')
    await api.get('/api/app/notifications/unread-count')
    expect(transport).toHaveBeenCalledTimes(3)
  } finally {
    api.defaults.adapter = original
  }
})

it('invalidates changed resources without evicting unrelated cached data', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(91)

  try {
    await api.get('/api/app/contacts')
    await api.get('/api/app/templates')
    await api.post('/api/app/contacts')
    await api.get('/api/app/contacts')
    await api.get('/api/app/templates')
    expect(transport.mock.calls.map(([config]) => [config.method, config.url])).toEqual([
      ['get', '/api/app/contacts'],
      ['get', '/api/app/templates'],
      ['post', '/api/app/contacts'],
      ['get', '/api/app/contacts'],
    ])
  } finally {
    api.defaults.adapter = original
  }
})

it('invalidates only affected cache groups for settings mutations', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(92)

  try {
    await api.get('/api/app/dashboard/overview')
    await api.get('/api/app/api-keys')
    await api.patch('/api/app/api-keys/4')
    await api.get('/api/app/dashboard/overview')
    await api.get('/api/app/api-keys')
    await api.patch('/api/app/inbox-settings')
    await api.get('/api/app/dashboard/overview')

    expect(transport.mock.calls.map(([config]) => [config.method, config.url])).toEqual([
      ['get', '/api/app/dashboard/overview'],
      ['get', '/api/app/api-keys'],
      ['patch', '/api/app/api-keys/4'],
      ['get', '/api/app/api-keys'],
      ['patch', '/api/app/inbox-settings'],
      ['get', '/api/app/dashboard/overview'],
    ])
  } finally {
    api.defaults.adapter = original
  }
})

it('keeps message history cached after marking a conversation read and expires it after a message change', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(101)
  const messages = '/api/app/conversations/9/messages'

  try {
    await api.get(messages, { params: { per_page: 50 } })
    await api.post('/api/app/conversations/9/read')
    await api.get(messages, { params: { per_page: 50 } })
    expect(transport).toHaveBeenCalledTimes(2)

    await api.post(messages)
    await api.get(messages, { params: { per_page: 50 } })
    expect(transport).toHaveBeenCalledTimes(4)
  } finally {
    api.defaults.adapter = original
  }
})

it('invalidates cached message history only for realtime message changes', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => jsonResponse(config))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(111)
  const messages = '/api/app/conversations/9/messages'

  try {
    await api.get(messages)
    window.dispatchEvent(new CustomEvent('wacrm:inbox-changed', {
      detail: { conversationId: 9, messagesChanged: false },
    }))
    await api.get(messages)
    expect(transport).toHaveBeenCalledTimes(1)

    window.dispatchEvent(new CustomEvent('wacrm:inbox-changed', {
      detail: { conversationId: 9, messagesChanged: true },
    }))
    await api.get(messages)
    expect(transport).toHaveBeenCalledTimes(2)
  } finally {
    api.defaults.adapter = original
  }
})

it('lets active GET requests complete when realtime invalidates their cache entry', async () => {
  const original = api.defaults.adapter
  let resolveResponse
  const transport = vi.fn((config) => {
    if (transport.mock.calls.length > 1) return jsonResponse(config, { value: 2 })
    return new Promise((resolve) => {
      resolveResponse = () => resolve({
        data: JSON.stringify({ value: 1 }),
        status: 200,
        headers: {},
        config,
      })
    })
  })
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(121)

  try {
    const request = api.get('/api/app/conversations')
    await vi.waitFor(() => expect(transport).toHaveBeenCalledTimes(1))
    window.dispatchEvent(new CustomEvent('wacrm:inbox-changed', {
      detail: { conversationId: 9, messagesChanged: false },
    }))

    await expect(api.get('/api/app/conversations')).resolves.toMatchObject({ data: { value: 2 } })
    resolveResponse()
    await expect(request).resolves.toMatchObject({ data: { value: 1 } })
    expect(getCachedApiResponse('/api/app/conversations')).toMatchObject({ data: { value: 2 } })

    await expect(api.get('/api/app/conversations')).resolves.toMatchObject({ data: { value: 2 } })
    expect(transport).toHaveBeenCalledTimes(2)
  } finally {
    api.defaults.adapter = original
  }
})

it('cancels pending GET requests when the authenticated cache scope changes', async () => {
  const original = api.defaults.adapter
  const transport = vi.fn((config) => new Promise((resolve, reject) => {
    config.signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
  }))
  api.defaults.adapter = createApiCacheAdapter(transport)
  startPrivateSession(131)

  try {
    const request = api.get('/api/app/workspace/summary')
    await vi.waitFor(() => expect(transport).toHaveBeenCalledTimes(1))
    startPrivateSession(132)
    await expect(request).rejects.toThrow('aborted')
  } finally {
    api.defaults.adapter = original
  }
})
