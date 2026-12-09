import axios from 'axios'

const api = axios.create({
  withCredentials: true,
  withXSRFToken: true,
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
  headers: {
    'Accept': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
})

let csrfPromise = null
let privateSession = null
let privateSessionIdentity = null
let sessionCheck = null
let apiCacheScope = null
const apiResponseCache = new Map()
const pendingApiGets = new Map()
const API_CACHE_STALE_TIME = 300_000
const API_CACHE_GC_TIME = 1_800_000
const API_CACHE_LIMIT = 100

export function clearApiCache() {
  apiResponseCache.clear()
  for (const entry of pendingApiGets.values()) entry.invalidated = true
}

function resetApiCache() {
  apiResponseCache.clear()
  for (const [key, entry] of pendingApiGets) {
    pendingApiGets.delete(key)
    entry.controller.abort()
  }
}

export function getCachedApiResponse(url, config = {}) {
  if (!apiCacheScope) return null

  const requestConfig = { ...config, method: 'get', url }
  const key = responseCacheKey(requestConfig, apiCacheScope)
  const cached = apiResponseCache.get(key)
  if (!cached) return null
  const age = Date.now() - cached.cachedAt
  if (age >= cached.gcTime) {
    apiResponseCache.delete(key)
    return null
  }

  apiResponseCache.delete(key)
  apiResponseCache.set(key, cached)

  const transforms = requestConfig.transformResponse ?? api.defaults.transformResponse
  const data = (Array.isArray(transforms) ? transforms : [transforms])
    .filter((transform) => typeof transform === 'function')
    .reduce((value, transform) => transform.call(requestConfig, value, cached.response.headers), cached.response.data)

  return {
    data,
    cachedAt: cached.cachedAt,
    isFresh: age < cached.staleTime,
  }
}

function isResourcePath(path, root) {
  const resourcePath = String(path || '').split('?')[0]
  if (root.endsWith('/*')) {
    const prefix = root.slice(0, -2)
    return resourcePath === prefix || resourcePath.startsWith(`${prefix}/`)
  }
  return resourcePath === root
}

export function invalidateApiCache(resources) {
  const roots = resources ? (Array.isArray(resources) ? resources : [resources]) : null
  const matches = (url) => !roots || roots.some((root) => isResourcePath(url, root))

  for (const [key, entry] of apiResponseCache) {
    if (matches(entry.url)) apiResponseCache.delete(key)
  }
  for (const [key, entry] of pendingApiGets) {
    if (!matches(entry.url)) continue
    entry.invalidated = true
    pendingApiGets.delete(key)
  }
}

export function apiCacheScopeForUser(user) {
  if (!user?.id) return null
  const moduleAccess = Array.isArray(user.module_access) ? [...user.module_access].sort() : user.module_access ?? null
  return JSON.stringify([
    user.id,
    user.account_owner_id ?? user.workspace_id ?? user.current_workspace_id ?? user.workspace?.id ?? null,
    user.role_id ?? user.role ?? null,
    moduleAccess,
    user.permissions ?? null,
  ])
}

export function setApiCacheScope(scope) {
  const nextScope = scope == null ? null : typeof scope === 'string' ? scope : JSON.stringify(scope)
  if (nextScope === apiCacheScope) return
  apiCacheScope = nextScope
  resetApiCache()
  if (typeof window !== 'undefined') window.dispatchEvent(new Event('wacrm:session-scope-changed'))
}

if (typeof window !== 'undefined') {
  const invalidateInboxResponses = (event) => {
    const resources = ['/api/app/conversations', '/api/app/dashboard/*']
    if (event.detail?.messagesChanged) {
      resources.push(event.detail.conversationId != null
        ? `/api/app/conversations/${event.detail.conversationId}/messages`
        : '/api/app/conversations/*')
    }
    invalidateApiCache(resources)
  }
  window.addEventListener('wacrm:inbox-changed', invalidateInboxResponses)
  window.addEventListener('wacrm:inbox-cache-changed', invalidateInboxResponses)
  window.addEventListener('wacrm:chat-assigned', () => {
    invalidateApiCache(['/api/app/conversations', '/api/app/dashboard/*'])
  })
  window.addEventListener('wacrm:whatsapp-changed', () => {
    invalidateApiCache(['/api/app/whatsapp/*', '/api/app/dashboard/*'])
  })
  window.addEventListener('wacrm:notifications-changed', () => {
    invalidateApiCache('/api/app/notifications')
  })
}

function isCacheableApiGet(config) {
  const url = config.url || ''
  return config.method === 'get'
    && Boolean(apiCacheScope)
    && config.cache !== false
    && !config.responseType
    && url.startsWith('/api/app/')
    && !/\/(?:realtime|presence)(?:\/|$)|\/unread-count(?:\/|$)|\/notifications\/(?:popup-events|browser-events)(?:\/|$)|\/export(?:\/|$)|\/whatsapp\/(?:status|config\/verify-registration)(?:\/|$)/.test(url)
}

function cacheStaleTime(config) {
  const url = config.url || ''
  if (/\/whatsapp\/account-information(?:\/|$)/.test(url)) return 240_000
  if (/\/whatsapp\/health(?:\/|$)|\/api-keys\/[^/]+\/logs(?:\/|$)/.test(url)) return 10_000
  if (/\/dashboard(?:\/|$)/.test(url)) return 60_000
  if (/\/conversations(?:\/|$)/.test(url)) return 30_000
  if (/\/broadcasts(?:\/|$)/.test(url)) return 30_000
  if (/\/notifications(?:\/|$)/.test(url)) return 60_000
  return API_CACHE_STALE_TIME
}

function copyResponse(response, config) {
  return { ...response, config }
}

function responseCacheKey(config, scope) {
  return `${scope}:${api.getUri(config)}:${config.responseType || 'json'}`
}

function cacheResponse(key, response, config) {
  if (response.status < 200 || response.status >= 300) return
  if (apiResponseCache.size >= API_CACHE_LIMIT && !apiResponseCache.has(key)) {
    apiResponseCache.delete(apiResponseCache.keys().next().value)
  }
  apiResponseCache.set(key, {
    response,
    cachedAt: Date.now(),
    staleTime: cacheStaleTime(config),
    gcTime: API_CACHE_GC_TIME,
    url: config.url,
  })
}

function consumerSignals(config) {
  return [config.requestSignal, config.sessionSignal].filter(Boolean)
}

function combineRequestSignals(session, request, config) {
  if (!request || request === session) return session
  if (typeof AbortSignal.any === 'function') return AbortSignal.any([session, request])

  const controller = new AbortController()
  const dispose = () => {
    session.removeEventListener('abort', cancel)
    request.removeEventListener('abort', cancel)
  }
  const cancel = () => { dispose(); controller.abort() }
  if (session.aborted || request.aborted) cancel()
  else {
    session.addEventListener('abort', cancel, { once: true })
    request.addEventListener('abort', cancel, { once: true })
    config.disposeRequestSignal = dispose
  }
  return controller.signal
}

function subscribeToGet(entry, config) {
  entry.subscribers += 1
  let finished = false
  const signals = consumerSignals(config)
  let abort

  const complete = (callback, value) => {
    if (finished) return
    finished = true
    signals.forEach((signal) => signal.removeEventListener('abort', abort))
    config.disposeRequestSignal?.()
    entry.subscribers -= 1
    if (!entry.settled && entry.subscribers === 0) entry.controller.abort()
    callback(value)
  }

  return new Promise((resolve, reject) => {
    abort = () => complete(reject, new axios.CanceledError('Request canceled', config))
    if (signals.some((signal) => signal.aborted)) {
      abort()
      return
    }
    signals.forEach((signal) => signal.addEventListener('abort', abort, { once: true }))
    entry.promise.then(
      (response) => complete(resolve, copyResponse(response, config)),
      (error) => complete(reject, error),
    )
  })
}

export function createApiCacheAdapter(transport) {
  return (config) => {
    if (!isCacheableApiGet(config)) return transport(config)

    const scope = apiCacheScope
    const key = responseCacheKey(config, scope)
    const cached = apiResponseCache.get(key)
    if (cached && Date.now() - cached.cachedAt < cached.staleTime) {
      apiResponseCache.delete(key)
      apiResponseCache.set(key, cached)
      return Promise.resolve(copyResponse(cached.response, config))
    }
    if (cached && Date.now() - cached.cachedAt >= cached.gcTime) apiResponseCache.delete(key)

    let entry = pendingApiGets.get(key)
    if (entry?.controller.signal.aborted || entry?.invalidated) entry = null
    if (!entry) {
      const controller = new AbortController()
      const signals = [controller.signal, config.sessionSignal].filter(Boolean)
      const requestConfig = {
        ...config,
        signal: signals.length > 1 && typeof AbortSignal.any === 'function'
          ? AbortSignal.any(signals)
          : signals[0],
      }
      delete requestConfig.requestSignal
      delete requestConfig.cache

      entry = { controller, promise: null, subscribers: 0, settled: false, invalidated: false, url: config.url }
      entry.promise = Promise.resolve()
        .then(() => transport(requestConfig))
        .then((response) => {
          entry.settled = true
          if (scope === apiCacheScope && !controller.signal.aborted && !entry.invalidated) {
            cacheResponse(key, response, requestConfig)
          }
          return response
        }, (error) => {
          entry.settled = true
          throw error
        })
        .finally(() => {
          if (pendingApiGets.get(key) === entry) pendingApiGets.delete(key)
        })
      pendingApiGets.set(key, entry)
    }

    return subscribeToGet(entry, config)
  }
}

const transportAdapter = axios.getAdapter(api.defaults.adapter)
api.defaults.adapter = createApiCacheAdapter(transportAdapter)

export function startPrivateSession(userId, cacheScope = userId) {
  privateSession ??= new AbortController()
  if (userId != null) {
    const ownerId = typeof cacheScope === 'string' && cacheScope.startsWith('[') ? JSON.parse(cacheScope)[1] : null
    privateSessionIdentity = ownerId ? `${userId}:${ownerId}` : null
    setApiCacheScope(cacheScope)
  }
}

function mutationResources(url) {
  const path = String(url || '').split('?')[0]
  if (path === '/api/app/broadcasts/preview'
    || path === '/api/app/ai/test'
    || path === '/api/app/ai/playground'
    || path === '/api/app/ai/draft') return []

  const conversation = path.match(/^\/api\/app\/conversations\/([^/]+)\/(messages|notes)(?:\/|$)/)
  if (conversation) {
    const resources = ['/api/app/conversations', '/api/app/dashboard/*']
    resources.push(`/api/app/conversations/${conversation[1]}/${conversation[2]}`)
    return resources
  }
  if (/^\/api\/app\/messages(?:\/|$)/.test(path)) {
    return ['/api/app/conversations/*', '/api/app/dashboard/*']
  }
  if (/^\/api\/app\/conversations(?:\/|$)/.test(path)) return ['/api/app/conversations', '/api/app/dashboard/*']
  if (/^\/api\/app\/contacts(?:\/|$)/.test(path)) return ['/api/app/contacts/*', '/api/app/conversations', '/api/app/workspace/summary', '/api/app/dashboard/*']
  if (/^\/api\/app\/tags(?:\/|$)/.test(path)) return ['/api/app/tags/*', '/api/app/contacts/*', '/api/app/conversations', '/api/app/workspace/summary', '/api/app/dashboard/*']
  if (/^\/api\/app\/quick-replies(?:\/|$)/.test(path)) return ['/api/app/quick-replies/*', '/api/app/workspace/summary']
  if (/^\/api\/app\/inbox-settings(?:\/|$)/.test(path)) return ['/api/app/inbox-settings', '/api/app/dashboard/*']
  if (/^\/api\/app\/api-keys(?:\/|$)/.test(path)) return ['/api/app/api-keys/*']
  if (/^\/api\/app\/ai(?:\/|$)/.test(path)) return ['/api/app/ai/*']
  if (/^\/api\/app\/sessions(?:\/|$)/.test(path)) return ['/api/app/sessions']
  if (/^\/api\/app\/invitations(?:\/|$)/.test(path)) return ['/api/app/invitations']
  if (/^\/api\/app\/profile(?:\/|$)/.test(path) || /^\/api\/app\/password(?:\/|$)/.test(path)) return []
  if (/^\/api\/app\/presence(?:\/|$)/.test(path)) return []
  if (/^\/api\/app\/whatsapp\/templates\/[^/]+\/send$/.test(path)) {
    return ['/api/app/conversations/*', '/api/app/dashboard/*']
  }
  if (path === '/api/app/whatsapp/templates/media') return []
  if (/^\/api\/app\/whatsapp\/templates(?:\/|$)/.test(path)) return ['/api/app/whatsapp/templates/*', '/api/app/dashboard/*']
  if (/^\/api\/app\/templates(?:\/|$)/.test(path)) return ['/api/app/templates/*', '/api/app/dashboard/*']
  if (/^\/api\/app\/broadcasts(?:\/|$)/.test(path)) return ['/api/app/broadcasts/*', '/api/app/dashboard/*']
  if (/^\/api\/app\/(?:users|agents|roles)(?:\/|$)/.test(path)) return ['/api/app/users/*', '/api/app/agents/*', '/api/app/roles/*', '/api/app/dashboard/*']
  if (/^\/api\/app\/notifications(?:\/|$)/.test(path)) return ['/api/app/notifications/*']
  if (/^\/api\/app\/whatsapp(?:\/|$)/.test(path)) return ['/api/app/whatsapp/*', '/api/app/dashboard/*']
  return null
}

export function stopPrivateSession() {
  const hadSession = Boolean(privateSession)
  privateSession?.abort()
  privateSession = null
  privateSessionIdentity = null
  setApiCacheScope(null)
  if (hadSession && typeof window !== 'undefined') window.dispatchEvent(new Event('wacrm:session-ended'))
}

const isPrivate = (url) => url === '/session/user' || url === '/api/user' || url?.startsWith('/api/app/')

api.interceptors.request.use((config) => {
  if (!isPrivate(config.url)) return config
  if (!privateSession) throw new axios.CanceledError('No active session', config)

  if (privateSessionIdentity) config.headers.set('X-CRM-Session', privateSessionIdentity)
  const sessionSignal = privateSession.signal
  config.sessionSignal = sessionSignal
  config.requestSignal = config.signal
  config.signal = combineRequestSignals(sessionSignal, config.requestSignal, config)
  if (config.method === 'get') config.timeout ||= 30000
  return config
})

export async function csrf() {
  if (!csrfPromise) {
    csrfPromise = api.get('/sanctum/csrf-cookie', { timeout: 8000 }).finally(() => { csrfPromise = null })
  }
  return csrfPromise
}

api.interceptors.response.use(
  (response) => {
    response.config?.disposeRequestSignal?.()
    const method = response.config?.method
    if (method && method !== 'get' && !/\/typing(?:\?|$)/.test(response.config?.url || '')) {
      const resources = mutationResources(response.config?.url)
      if (resources) invalidateApiCache(resources)
      else clearApiCache()
    }
    return response
  },
  async (err) => {
    err.config?.disposeRequestSignal?.()
    if (err?.response?.status === 401
      && privateSession && err.config?.sessionSignal === privateSession.signal) {
      const signal = privateSession.signal
      if (err.config.url === '/session/user') {
        stopPrivateSession()
        window.dispatchEvent(new Event('wacrm:unauthorized'))
      } else {
        // The web guard is authoritative for the browser session.
        if (sessionCheck?.signal !== signal) {
          const check = { signal, promise: null }
          check.promise = api.get('/session/user', { timeout: 8000 }).catch(() => {}).finally(() => {
            if (sessionCheck === check) sessionCheck = null
          })
          sessionCheck = check
        }
        await sessionCheck.promise
      }
    }
    return Promise.reject(err)
  }
)

export default api
