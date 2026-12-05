import { router } from '@inertiajs/react'
import { useCallback, useEffect, useRef, useState } from 'react'

function compact(values) {
  const next = {}
  for (const [key, value] of Object.entries(values)) {
    if (value === '' || value === null || value === undefined) continue
    next[key] = value
  }
  return next
}

/**
 * Server-driven filter state for Super Admin listing pages.
 * Keep values in local state for instant inputs, then visit the same URL with
 * the compacted query string so Laravel pagination/filters remain authoritative.
 */
export function useAdminFilters(initialFilters = {}) {
  const [filters, setFilters] = useState(() => compact(initialFilters))
  const filtersRef = useRef(filters)
  const timerRef = useRef(null)

  useEffect(() => {
    filtersRef.current = filters
  }, [filters])

  useEffect(() => () => {
    if (timerRef.current) window.clearTimeout(timerRef.current)
  }, [])

  const visit = useCallback((next) => {
    const params = compact(next)
    // Reset to page 1 whenever a filter changes unless a page is explicitly supplied.
    if (!Object.hasOwn(params, 'page')) delete params.page
    router.get(window.location.pathname, params, {
      preserveState: true,
      preserveScroll: true,
      replace: true,
    })
  }, [])

  const apply = useCallback((patch, { debounce = 0 } = {}) => {
    const next = { ...filtersRef.current, ...patch }
    filtersRef.current = next
    setFilters(next)

    if (timerRef.current) window.clearTimeout(timerRef.current)
    if (debounce > 0) {
      timerRef.current = window.setTimeout(() => visit(next), debounce)
      return
    }
    visit(next)
  }, [visit])

  const setFilter = useCallback((key, value, options) => {
    apply({ [key]: value, page: undefined }, options)
  }, [apply])

  const reset = useCallback(() => {
    const cleared = {}
    for (const key of Object.keys(filtersRef.current)) cleared[key] = undefined
    apply(cleared)
  }, [apply])

  return { filters, setFilter, apply, reset }
}
