import { useEffect } from 'react'
import api, { apiCacheScopeForUser } from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { hasModuleAccess, hasPermission } from '../../lib/moduleAccess.js'
import { notificationAppearance } from '../../lib/notificationAppearance.js'
import { subscribeToRealtime } from '../../lib/realtime.js'
import { applyInboxRealtimeEvent, getInboxMessages, getInboxSnapshot, setInboxMessages } from '../../lib/realtimeChat.js'
import { useToast } from './ToastProvider.jsx'

function popupFromEvent(event, canOpenInbox, canMarkRead) {
  const data = event.data || {}
  const conversationId = data.conversation_id
  const notificationId = Number(event.id)
  return {
    title: event.title || 'New notification',
    message: event.body || '',
    type: notificationAppearance(event.type).tone,
    href: conversationId && canOpenInbox ? `/inbox?c=${encodeURIComponent(conversationId)}` : '/notifications',
    actionId: notificationId ? `notification:${notificationId}` : '',
    onAction: notificationId && canMarkRead ? () => {
      void api.post(`/api/app/notifications/${notificationId}/read`).finally(() => {
        window.dispatchEvent(new Event('wacrm:notifications-changed'))
      })
    } : undefined,
  }
}

async function syncInboxCache(scope, user, signal) {
  const snapshot = getInboxSnapshot(scope)
  if (!snapshot || (!snapshot.conversationList && !snapshot.messages.size)) return

  const cachedAt = snapshot.conversationList?.updatedAt || Date.now()
  const since = snapshot.realtimeSince || new Date(cachedAt - 60_000).toISOString()
  const conversationId = snapshot.ui.selectedId
  const cached = conversationId ? getInboxMessages(scope, conversationId) : null
  const includeThread = Boolean(cached?.syncedThrough)
  const ids = includeThread ? cached.messages.map((row) => Number(row.id)).filter(Number.isFinite) : []
  let conversationCursor
  let messageCursor
  let serverTime
  let unreadChanged = false
  let threadAccessible = includeThread
  do {
    const { data } = await api.get('/api/app/realtime/sync', {
      signal,
      params: {
        since, through: serverTime, conversation_cursor: conversationCursor,
        conversation_id: includeThread ? conversationId : undefined,
        message_since: cached?.syncedThrough || undefined,
        oldest_id: ids.length ? Math.min(...ids) : undefined,
        after_id: ids.length ? Math.max(...ids) : undefined,
        message_cursor: messageCursor,
        skip_conversations: serverTime && !conversationCursor ? 1 : undefined,
        skip_messages: !includeThread || (serverTime && !messageCursor) ? 1 : undefined,
      },
    })
    if (signal.aborted) return
    serverTime ??= data.server_time
    conversationCursor = data.next_conversation_cursor
    messageCursor = data.next_message_cursor
    if (data.conversation_accessible === false) {
      threadAccessible = false
      applyInboxRealtimeEvent(scope, 'conversation.deleted', { conversation_id: conversationId }, user)
    }
    data.conversations?.forEach((conversation) => applyInboxRealtimeEvent(scope, 'conversation.updated', { conversation }, user))
    data.messages?.forEach((message) => applyInboxRealtimeEvent(scope, 'message.updated', { message }, user))
    unreadChanged ||= Boolean(data.conversations?.length || data.messages?.length)
  } while (conversationCursor || messageCursor)

  if (serverTime) {
    snapshot.realtimeSince = serverTime
    const thread = threadAccessible ? getInboxMessages(scope, conversationId) : null
    if (thread && thread.syncedThrough === cached.syncedThrough) {
      setInboxMessages(scope, conversationId, { messages: thread.messages, cursor: thread.cursor, syncedThrough: serverTime })
    }
  }
  if (unreadChanged) {
    window.dispatchEvent(new CustomEvent('wacrm:inbox-changed', {
      detail: { conversationId, messagesChanged: true },
    }))
  }
}

export default function NotificationPopupListener() {
  const { user } = useAuth()
  const toast = useToast()
  const userId = user?.id
  const canMarkRead = hasPermission(user, 'notifications', 'edit')
  const canOpenInbox = hasModuleAccess(user, 'inbox')
  const canOpenNotifications = hasModuleAccess(user, 'notifications')
  const inboxScope = apiCacheScopeForUser(user)

  useEffect(() => {
    if (!userId) return undefined

    const storageKey = `wacrm:notification-popup:v2:${userId}:${canOpenNotifications ? 'all' : 'inbox'}`
    const controller = new AbortController()
    let inFlight = false
    let latestId = 0
    let cursorReady = false
    let connected = false

    const check = async () => {
      if (inFlight || controller.signal.aborted) return
      inFlight = true
      try {
        const savedCursor = localStorage.getItem(storageKey)
        if (savedCursor !== null) {
          cursorReady = true
          latestId = Math.max(latestId, Number(savedCursor) || 0)
        }

        const { data } = await api.get('/api/app/notifications/popup-events', {
          signal: controller.signal,
          timeout: 10000,
          params: cursorReady ? { after: latestId } : {},
        })

        if (controller.signal.aborted) return

        const storedAfterRequest = localStorage.getItem(storageKey)
        latestId = Math.max(latestId, Number(storedAfterRequest) || 0)
        const previousId = latestId
        let receivedAssignment = false
        for (const event of data?.events || []) {
          const id = Number(event.id)
          if (id <= latestId) continue
          latestId = id
          toast.notify(popupFromEvent(event, canOpenInbox, canMarkRead))
          if (event.type === 'conversation_assigned') receivedAssignment = true
        }
        latestId = Math.max(latestId, Number(data?.latest_id) || 0)
        localStorage.setItem(storageKey, String(latestId))
        cursorReady = true
        if (latestId > previousId) window.dispatchEvent(new Event('wacrm:notifications-changed'))
        if (receivedAssignment) window.dispatchEvent(new Event('wacrm:chat-assigned'))
        if (data?.has_more) queueMicrotask(check)
      } catch {
        return undefined
      } finally {
        inFlight = false
      }
    }

    const updateInbox = (type, payload, messagesChanged = false) => {
      if (!canOpenInbox) return
      applyInboxRealtimeEvent(inboxScope, type, payload, user)
      const eventName = type === 'conversation.updated' || type === 'conversation.deleted'
        || type === 'message.deleted'
        || (type === 'message.created' && payload?.message?.sender_type === 'customer')
        ? 'wacrm:inbox-changed'
        : 'wacrm:inbox-cache-changed'
      window.dispatchEvent(new CustomEvent(eventName, {
        detail: {
          conversationId: payload?.conversation?.id ?? payload?.message?.conversation_id ?? payload?.conversation_id ?? payload?.conversationId,
          messagesChanged,
        },
      }))
    }

    check()
    let cacheRecovery = null
    const unsubscribe = subscribeToRealtime({
      activityUserId: userId,
      activityOwnerId: user?.account_owner_id,
      onConnectionChange: (ready) => { connected = ready },
      onReconnected: () => {
        void check()
        const inboxPageActive = /^\/(inbox|chats)(\/|$)/.test(window.location.pathname)
        if (canOpenInbox && !inboxPageActive && !cacheRecovery) {
          cacheRecovery = syncInboxCache(inboxScope, user, controller.signal).catch((error) => {
            if (!controller.signal.aborted && error?.code !== 'ERR_CANCELED') {
              toast.warning('Inbox updates could not be synchronized.')
            }
          }).finally(() => { cacheRecovery = null })
        }
      },
      onNotificationCreated: check,
      onMessageCreated: (payload) => updateInbox('message.created', payload, true),
      onMessageUpdated: (payload) => updateInbox('message.updated', payload, true),
      onMessageStatusChanged: (payload) => updateInbox('message.status', payload, true),
      onMessageDeleted: (payload) => updateInbox('message.deleted', payload, true),
      onConversationUpdated: (payload) => updateInbox('conversation.updated', payload),
      onConversationDeleted: (payload) => updateInbox('conversation.deleted', payload, true),
    })
    const timer = window.setInterval(() => {
      if (!connected && document.visibilityState === 'visible') check()
    }, 15000)
    const onFocus = () => { if (!connected) check() }
    window.addEventListener('focus', onFocus)
    window.addEventListener('wacrm:notifications-changed', check)

    return () => {
      unsubscribe()
      controller.abort()
      window.clearInterval(timer)
      window.removeEventListener('focus', onFocus)
      window.removeEventListener('wacrm:notifications-changed', check)
    }
  }, [user, userId, toast, canOpenInbox, canOpenNotifications, canMarkRead, inboxScope])

  return null
}
