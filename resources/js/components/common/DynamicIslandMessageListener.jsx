import { useCallback, useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useAuth } from '../../context/AuthContext.jsx'
import { hasModuleAccess } from '../../lib/moduleAccess.js'
import { incomingNotification } from '../../lib/incomingNotifications.js'
import { navigateWorkspaceRoute } from '../../lib/navigation.js'
import { subscribeToRealtime } from '../../lib/realtime.js'
import ChatAvatar from '../chat/ChatAvatar.jsx'
import Icon from './Icon.jsx'

const EXPAND_DELAY = 60
const COLLAPSE_DELAY = 4400
const EXIT_DELAY = 4800
const DISMISS_DELAY = 5000

function useReducedMotionPreference() {
  const [reduced, setReduced] = useState(() => (
    typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
  ))

  useEffect(() => {
    const media = window.matchMedia('(prefers-reduced-motion: reduce)')
    const onChange = () => setReduced(media.matches)
    media.addEventListener?.('change', onChange)
    return () => media.removeEventListener?.('change', onChange)
  }, [])

  return reduced
}

function formatTime(value) {
  const time = Date.parse(value || '')
  return Number.isNaN(time)
    ? ''
    : new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' }).format(new Date(time))
}

function formatFullTime(value) {
  const time = Date.parse(value || '')
  return Number.isNaN(time)
    ? ''
    : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(time))
}

function IslandContent({ notice, expanded, onOpen, onDismiss }) {
  const time = formatTime(notice.timestamp)
  const fullTime = formatFullTime(notice.timestamp)
  const label = `Open WhatsApp conversation with ${notice.sender}${notice.preview ? `: ${notice.preview.slice(0, 140)}` : ''}`

  return (
    <div className={`wa-island-card${expanded ? ' is-expanded' : ' is-compact'}`}>
      <button type="button" className="wa-island-open" onClick={onOpen} aria-label={label}>
        <span className="wa-island-avatar-wrap">
          <ChatAvatar contact={notice.contact} name={notice.sender} className="wa-island-avatar" />
          <span className="wa-island-channel" aria-hidden="true"><Icon name="whatsapp" size={10} /></span>
        </span>
        <span className="wa-island-copy">
          <span className="wa-island-head">
            <strong className="wa-island-name">{notice.sender}</strong>
            {time && <time className="wa-island-time" dateTime={notice.timestamp} title={fullTime}>{time}</time>}
          </span>
          <span className="wa-island-preview">{notice.preview}</span>
          {expanded && (
            <span className="wa-island-footer">
              <span className="wa-island-label"><Icon name="whatsapp" size={11} /> New WhatsApp message</span>
              {notice.phone && <span className="wa-island-phone">{notice.phone}</span>}
            </span>
          )}
        </span>
      </button>
      <button
        type="button"
        className="wa-island-dismiss"
        onClick={onDismiss}
        aria-label="Dismiss WhatsApp message notification"
        title="Dismiss notification"
      >
        <Icon name="close" size={14} />
      </button>
    </div>
  )
}

export default function DynamicIslandMessageListener() {
  const { user } = useAuth()
  const canOpenInbox = hasModuleAccess(user, 'inbox')
  const userId = user?.id
  const ownerId = user?.account_owner_id
  const [queue, setQueue] = useState([])
  const [phase, setPhase] = useState('compact')
  const seenRef = useRef(new Set())
  const reducedMotion = useReducedMotionPreference()
  const current = queue[0] || null

  useEffect(() => {
    seenRef.current.clear()
  }, [userId])

  useEffect(() => {
    if (!userId || !canOpenInbox) return undefined

    const unsubscribe = subscribeToRealtime({
      activityUserId: userId,
      activityOwnerId: ownerId,
      onMessageCreated: (payload) => {
        const notice = incomingNotification(payload, user)
        if (!notice || seenRef.current.has(notice.key)) return
        seenRef.current.add(notice.key)
        if (seenRef.current.size > 250) seenRef.current.delete(seenRef.current.values().next().value)
        setQueue((items) => (
          items.some((item) => item.key === notice.key) ? items : [...items, notice]
        ))
      },
      onConversationDeleted: (payload) => {
        const id = String(payload.conversation_id ?? payload.conversationId)
        setQueue((items) => items.filter((item) => item.conversationId !== id))
      },
    })

    return () => {
      unsubscribe()
    }
  }, [canOpenInbox, ownerId, user, userId])

  useEffect(() => {
    if (!current) return undefined

    setPhase('compact')
    const timers = [
      window.setTimeout(() => setPhase('expanded'), reducedMotion ? 0 : EXPAND_DELAY),
      ...(!reducedMotion ? [
        window.setTimeout(() => setPhase('compact'), COLLAPSE_DELAY),
        window.setTimeout(() => setPhase('exiting'), EXIT_DELAY),
      ] : []),
      window.setTimeout(() => setQueue((items) => items.filter((item) => item !== current)), DISMISS_DELAY),
    ]
    return () => timers.forEach((timer) => window.clearTimeout(timer))
  }, [current, reducedMotion])

  const dismiss = useCallback(() => {
    setPhase('compact')
    setQueue((items) => items.slice(1))
  }, [])

  const open = useCallback(() => {
    if (!current) return
    setPhase('compact')
    setQueue((items) => items.slice(1))
    navigateWorkspaceRoute(`/inbox?c=${encodeURIComponent(current.conversationId)}`)
  }, [current])

  useEffect(() => {
    if (!current) return undefined
    const onKey = (event) => {
      if (event.key === 'Escape') dismiss()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [current, dismiss])

  const expanded = phase === 'expanded'

  return createPortal(
    <div className="wa-island-layer" aria-live="polite" aria-label="WhatsApp message notifications">
      {current && (
        <div className={phase === 'exiting' ? 'wa-island-slot is-exiting' : 'wa-island-slot'} key={current.key}>
          <div className={expanded ? 'wa-island is-expanded' : 'wa-island'}>
            <div className="wa-island-content">
              <IslandContent notice={current} expanded={expanded} onOpen={open} onDismiss={dismiss} />
            </div>
          </div>
        </div>
      )}
    </div>,
    document.body,
  )
}
