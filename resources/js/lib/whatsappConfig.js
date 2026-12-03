import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import { usePoll } from './usePoll.js'

const initialSnapshot = (scope) => ({ scope: String(scope ?? 'guest'), data: null, error: null, loading: false })
let snapshot = initialSnapshot(null)
let inFlight = null
const listeners = new Set()

function notify() {
  listeners.forEach((listener) => listener(snapshot))
}

if (typeof window !== 'undefined') {
  window.addEventListener('wacrm:session-ended', () => {
    snapshot = initialSnapshot(null)
    inFlight = null
    notify()
  })
}

export function getWhatsappConfigSnapshot() {
  return snapshot
}

export function subscribeWhatsappConfig(listener) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export async function loadWhatsappConfig({ force = false } = {}) {
  const scope = snapshot.scope
  if (snapshot.data && !force) return snapshot.data
  if (inFlight?.scope === scope) return inFlight.promise

  snapshot = { ...snapshot, loading: true }
  notify()

  const request = { scope, promise: null }
  request.promise = api.get('/api/app/whatsapp/status', { timeout: 10000 })
    .then(({ data }) => {
      if (snapshot.scope !== scope) return snapshot.data
      snapshot = { scope, data, error: null, loading: false }
      notify()
      return data
    })
    .catch((error) => {
      if (snapshot.scope !== scope) return snapshot.data
      snapshot = { ...snapshot, error, loading: false }
      notify()
      return snapshot.data
    })
    .finally(() => {
      if (inFlight === request) inFlight = null
    })

  inFlight = request
  return request.promise
}

export function useWhatsappConfig({ enabled = true, interval = 120_000, scope } = {}) {
  const scopeKey = String(scope ?? 'guest')
  const [state, setState] = useState(() => snapshot.scope === scopeKey ? snapshot : initialSnapshot(scopeKey))
  const firstRefresh = useRef(true)

  useEffect(() => {
    if (snapshot.scope !== scopeKey) {
      snapshot = initialSnapshot(scopeKey)
      inFlight = null
      notify()
    }
    setState(snapshot)
    return subscribeWhatsappConfig(setState)
  }, [scopeKey])

  const refresh = useCallback(() => {
    const force = !firstRefresh.current
    firstRefresh.current = false
    return loadWhatsappConfig({ force })
  }, [])
  usePoll(refresh, interval, { enabled, event: 'wacrm:whatsapp-changed' })

  return state
}
