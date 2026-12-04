import { router } from '@inertiajs/react'
import { createContext, useContext, useEffect, useState, useCallback } from 'react'
import api, { apiCacheScopeForUser, clearApiCache, csrf, setApiCacheScope, startPrivateSession, stopPrivateSession } from '../api/client'

const AuthContext = createContext(null)
const SESSION_CHANGE_KEY = 'wacrm:session-change'

function announceSessionChange(user) {
  try {
    localStorage.setItem(SESSION_CHANGE_KEY, JSON.stringify({ scope: apiCacheScopeForUser(user), nonce: Date.now() }))
  } catch {
    // Session validation still runs on the server when browser storage is unavailable.
  }
}

function normalizeUser(u) {
  if (!u) return null
  return { ...u, name: u.name || u.full_name || '' }
}

export function AuthProvider({ children, initialUser }) {
  const [user, setUser] = useState(() => normalizeUser(initialUser))
  const setAuthenticatedUser = useCallback((value) => {
    if (value) {
      startPrivateSession(value.id, apiCacheScopeForUser(value))
    }
    else stopPrivateSession()
    setUser(normalizeUser(value))
    announceSessionChange(value)
  }, [])

  useEffect(() => {
    const handleUnauthorized = () => {
      router.clearHistory()
      setApiCacheScope(null)
      setUser(null)
    }
    const handleSessionChange = (event) => {
      if (event.key !== SESSION_CHANGE_KEY || !event.newValue || !user) return
      let scope
      try {
        scope = JSON.parse(event.newValue).scope
      } catch {
        return
      }
      if (scope === apiCacheScopeForUser(user)) return
      stopPrivateSession()
      handleUnauthorized()
    }
    window.addEventListener('wacrm:unauthorized', handleUnauthorized)
    window.addEventListener('storage', handleSessionChange)
    return () => {
      window.removeEventListener('wacrm:unauthorized', handleUnauthorized)
      window.removeEventListener('storage', handleSessionChange)
    }
  }, [user])

  const memberId = user?.id
  const refresh = useCallback(async (signal) => {
    if (!memberId) return
    const { data } = await api.get('/session/user', { signal, timeout: 5000 })
    if (!signal?.aborted && data.user?.id === memberId) {
      const next = normalizeUser(data.user)
      setApiCacheScope(apiCacheScopeForUser(next))
      setUser((current) => {
        if (current?.id !== memberId || JSON.stringify(current) === JSON.stringify(next)) return current
        clearApiCache()
        return next
      })
    }
  }, [memberId])

  useEffect(() => {
    if (!memberId) return
    const controller = new AbortController()
    let lastSync = Date.now()
    const sync = async () => {
      if (document.hidden || Date.now() - lastSync < 60_000) return
      lastSync = Date.now()
      try {
        await refresh(controller.signal)
      } catch {
        // A later focus event will retry if the server is temporarily unavailable.
      }
    }
    window.addEventListener('focus', sync)
    return () => {
      controller.abort()
      window.removeEventListener('focus', sync)
    }
  }, [memberId, refresh])

  const login = async (payload) => {
    await csrf()
    const { data } = await api.post('/api/login', payload)
    if (!data?.user?.id) throw new Error('Sign-in succeeded, but the session could not be verified. Please try again.')
    setAuthenticatedUser(data.user)
    return data
  }

  const register = async (payload) => {
    await csrf()
    const { data } = await api.post('/api/register', payload)
    if (!data?.user?.id) throw new Error('Account created, but the session could not be verified. Please sign in.')
    setAuthenticatedUser(data.user)
    return data
  }

  const logout = async () => {
    stopPrivateSession()
    try {
      try {
        await api.post('/api/logout')
      } catch (error) {
        if (error.response?.status !== 419) throw error
        await csrf()
        await api.post('/api/logout')
      }
    } catch (error) {
      if (error.response?.status !== 401) {
        if (user) startPrivateSession(user.id, apiCacheScopeForUser(user))
        throw error
      }
    }
    announceSessionChange(null)
    router.clearHistory()
    setUser(null)
    setApiCacheScope(null)
  }

  return (
    <AuthContext.Provider value={{ user, setUser: setAuthenticatedUser, login, register, logout, refresh }}>
      {children}
    </AuthContext.Provider>
  )
}

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}
