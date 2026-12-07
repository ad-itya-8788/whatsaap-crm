import { Fragment, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { Link } from '@inertiajs/react'
import { ArrowDown, UserRoundPlus } from 'lucide-react'
import { useSearchParams } from '../lib/navigation.js'
import { hasModuleAccess, hasPermission, hasReadOnlyInbox } from '../lib/moduleAccess.js'
import api, { apiCacheScopeForUser, getCachedApiResponse } from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { PresenceDot, presenceStatus, useMemberPresence } from '../components/common/MemberPresence.jsx'
import { createIdempotencyKey, errorMessage, extractList, extractPaginator, formatDate } from '../lib/utils.js'
import { interactiveText, templateMessagePayload } from '../lib/whatsappPayloads.js'
import ConversationList from '../components/chat/ConversationList.jsx'
import ChatAvatar from '../components/chat/ChatAvatar.jsx'
import MessageBubble from '../components/chat/MessageBubble.jsx'
import MediaViewer from '../components/chat/MediaViewer.jsx'
import ChatComposer from '../components/chat/ChatComposer.jsx'
import AiThreadBanner from '../components/chat/AiThreadBanner.jsx'
import ChatActivity from '../components/chat/ChatActivity.jsx'
import useConversationActivity from '../components/chat/useConversationActivity.js'
import { fileType, hasWhatsApp, isIncoming, mediaItem, messageText } from '../components/chat/chatUtils.js'
import { subscribeToRealtime } from '../lib/realtime.js'
import {
  applyInboxRealtimeEvent,
  conversationMatchesFilters,
  conversationVisibleToUser,
  getInboxMessages,
  getInboxSnapshot,
  isInboxCacheFresh,
  mergeConversations,
  mergeMessageList,
  messagePreview,
  reconcileConversationList,
  removeConversations,
  removeMessages,
  sortConversations,
  setInboxConversationList,
  setInboxMessages,
  setInboxOptions,
  updateInboxDraft,
  updateInboxUi,
} from '../lib/realtimeChat.js'

function messageDate(message) {
  const value = message?.provider_timestamp || message?.created_at
  const date = value ? new Date(value) : null
  return date && !Number.isNaN(date.getTime()) ? date.toDateString() : ''
}

function newestViewedInboundId(messages, conversationId) {
  let newest = 0
  for (const message of messages) {
    if (message.sender_type === 'customer' && String(message.conversation_id) === String(conversationId)) {
      newest = Math.max(newest, Number(message.id) || 0)
    }
  }
  return newest
}

function chronological(messages) {
  return [...messages].sort((left, right) => Number(left.id) - Number(right.id))
}

function formatInboxDate(value) {
  return value ? new Date(value).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : ''
}

function dispatchInboxChanged({ conversationId, messagesChanged = false } = {}) {
  window.dispatchEvent(new CustomEvent('wacrm:inbox-changed', {
    detail: { conversationId, messagesChanged },
  }))
}

const INBOX_FILTERS = ['all', 'waiting', 'unassigned', 'expiring', 'unread', 'open', 'pending', 'closed']
const CONVERSATION_CACHE_TTL = 30_000
const MESSAGE_CACHE_TTL = 5 * 60_000
const OPTIONS_CACHE_TTL = 10 * 60_000

function inboxListKey(query, status, assignee) {
  return JSON.stringify([query || '', status || 'all', assignee || 'all'])
}

export default function ChatsPage() {
  const [params, setParams] = useSearchParams()
  const { user } = useAuth()
  const showAssignees = user?.is_owner === true
  const pollWorkspaceInbox = !showAssignees && hasReadOnlyInbox(user)
  const presence = useMemberPresence()
  const toast = useToast()
  const inboxScope = apiCacheScopeForUser(user)
  const inboxSnapshot = getInboxSnapshot(inboxScope)
  const restoredUi = inboxSnapshot?.ui || {}
  const urlConversation = params.get('c') || params.get('conversation')
  const urlFilter = params.get('filter')
  const requestedStatusFilter = INBOX_FILTERS.includes(urlFilter)
    ? urlFilter
    : INBOX_FILTERS.includes(restoredUi.statusFilter) ? restoredUi.statusFilter : 'all'
  const initialSelectedId = urlConversation || ''
  const initialQuery = restoredUi.query || ''
  const initialStatusFilter = !showAssignees && requestedStatusFilter === 'unassigned' ? 'all' : requestedStatusFilter
  const initialAssigneeFilter = showAssignees ? restoredUi.assigneeFilter || 'all' : 'all'
  const initialListKey = inboxListKey(initialQuery, initialStatusFilter, initialAssigneeFilter)
  const cachedInboxList = inboxSnapshot?.conversationList?.key === initialListKey
    ? inboxSnapshot.conversationList
    : null
  const cachedInitialInboxMessages = initialSelectedId && !restoredUi.messageSearch
    ? getInboxMessages(inboxScope, initialSelectedId)
    : null
  const cachedInitialMessages = initialSelectedId
    ? getCachedApiResponse(`/api/app/conversations/${initialSelectedId}/messages`, {
      params: { cursor: undefined, per_page: 50, search: restoredUi.messageSearch || undefined },
    })
    : null
  const cachedConversations = getCachedApiResponse('/api/app/conversations', {
    params: { search: initialQuery || undefined, status: initialStatusFilter, assigned: initialAssigneeFilter, per_page: 30, page: 1 },
  })
  const cachedAgents = getCachedApiResponse('/api/app/agents', { params: { assignment_picker: 1 } })
  const cachedReplies = getCachedApiResponse('/api/app/quick-replies')
  const cachedTags = getCachedApiResponse('/api/app/tags')

  const hasCachedConversationList = Boolean(cachedInboxList || cachedConversations)
  const cachedMessageData = cachedInitialInboxMessages
    ? { rows: cachedInitialInboxMessages.messages, cursor: cachedInitialInboxMessages.cursor }
    : cachedInitialMessages
      ? {
        rows: chronological(extractList(cachedInitialMessages.data)),
        cursor: { next: cachedInitialMessages.data?.next_cursor || null, hasMore: Boolean(cachedInitialMessages.data?.next_cursor) },
      }
      : null
  const [conversations, setConversations] = useState(() => cachedInboxList?.rows || extractList(cachedConversations?.data))
  const [pagination, setPagination] = useState(() => cachedInboxList?.pagination || (cachedConversations
    ? extractPaginator(cachedConversations.data)
    : { currentPage: 1, lastPage: 1, total: 0 }))
  const [linkedConversation, setLinkedConversation] = useState(() => restoredUi.linkedConversation || null)
  const [messages, setMessages] = useState(() => cachedMessageData?.rows || [])
  const [messageCursor, setMessageCursor] = useState(() => cachedMessageData?.cursor || { next: null, hasMore: false })
  const [selectedId, setSelectedId] = useState(initialSelectedId)
  const [mobileView, setMobileView] = useState(() => urlConversation ? 'thread' : 'list')

  const [query, setQuery] = useState(initialQuery)
  const [debouncedQuery, setDebouncedQuery] = useState(initialQuery)
  const [statusFilter, setStatusFilter] = useState(initialStatusFilter)
  const [assigneeFilter, setAssigneeFilter] = useState(initialAssigneeFilter)
  const [messageSearch, setMessageSearch] = useState(restoredUi.messageSearch || '')
  const [debouncedMessageSearch, setDebouncedMessageSearch] = useState(restoredUi.messageSearch || '')
  const [listScrollTop, setListScrollTop] = useState(restoredUi.listScrollTop || 0)
  const [inboxStateScope, setInboxStateScope] = useState(inboxScope)

  const [agents, setAgents] = useState(() => inboxSnapshot?.options.agents || extractList(cachedAgents?.data))
  const [quickReplies, setQuickReplies] = useState(() => inboxSnapshot?.options.quickReplies || extractList(cachedReplies?.data))
  const [tags, setTags] = useState(() => inboxSnapshot?.options.tags || extractList(cachedTags?.data))
  const [notes, setNotes] = useState([])

  const [sidePanel, setSidePanel] = useState('')
  const [tagPickerOpen, setTagPickerOpen] = useState(false)
  const [noteEditorOpen, setNoteEditorOpen] = useState(false)
  const [notesLoading, setNotesLoading] = useState(false)
  const [savingNote, setSavingNote] = useState(false)
  const [noteDraft, setNoteDraft] = useState('')
  const [deleteNoteId, setDeleteNoteId] = useState(null)
  const [deletingNote, setDeletingNote] = useState(false)
  const [messageToDelete, setMessageToDelete] = useState(null)
  const [deletingMessage, setDeletingMessage] = useState(false)
  const [conversationToDelete, setConversationToDelete] = useState(null)
  const [deletingConversation, setDeletingConversation] = useState(false)
  const [moreOpen, setMoreOpen] = useState(false)
  const [threadSearchOpen, setThreadSearchOpen] = useState(false)

  const [draft, setDraft] = useState(() => restoredUi.drafts?.[String(initialSelectedId)] || '')
  const [selectedFile, setSelectedFile] = useState(null)
  const [replyTo, setReplyTo] = useState(null)
  const [outgoing, setOutgoing] = useState({})
  const [statusCheckAt, setStatusCheckAt] = useState(Date.now)

  const [loadingList, setLoadingList] = useState(() => !hasCachedConversationList)
  const [loadingMore, setLoadingMore] = useState(false)
  const [loadingMessages, setLoadingMessages] = useState(() => Boolean(initialSelectedId && !cachedMessageData))
  const [loadingOlder, setLoadingOlder] = useState(false)
  const [showScrollToBottom, setShowScrollToBottom] = useState(false)
  const [newMessagesAvailable, setNewMessagesAvailable] = useState(false)
  const [sending, setSending] = useState(false)
  const [reactingId, setReactingId] = useState(null)
  const [busyAction, setBusyAction] = useState('')
  const [listError, setListError] = useState('')
  const [threadError, setThreadError] = useState('')
  const [mediaViewer, setMediaViewer] = useState(null)
  const [realtimeConnected, setRealtimeConnected] = useState(false)
  const { receive: receiveActivity, notifyTyping, thinking, typists } = useConversationActivity(selectedId, realtimeConnected)

  const realtimeConnectedRef = useRef(false)
  const hasConnectedRef = useRef(false)
  const threadRef = useRef(null)
  const previousThreadScrollTopRef = useRef(0)
  const nearBottomRef = useRef(true)
  const loadingOlderRef = useRef(false)
  const forceLatestOnSelectionRef = useRef(false)
  const threadMoreRef = useRef(null)
  const listAbortRef = useRef(null)
  const listRequestSeqRef = useRef(0)
  const listRealtimeChangesRef = useRef(null)
  const threadAbortRef = useRef(null)
  const outgoingRef = useRef(new Map())
  const outgoingScopeRef = useRef(inboxScope)
  outgoingScopeRef.current = inboxScope

  useEffect(() => {
    const attempts = outgoingRef.current
    setOutgoing((current) => {
      if (Object.values(current).every((attempt) => attempt.scope === inboxScope)) return current
      return Object.fromEntries(Object.entries(current).filter(([, attempt]) => attempt.scope === inboxScope))
    })
    return () => {
      for (const [key, attempt] of attempts) {
        if (attempt.scope !== inboxScope) continue
        if (attempt.preview) URL.revokeObjectURL(attempt.preview)
        attempts.delete(key)
      }
    }
  }, [inboxScope])
  const forgetAttempt = useCallback((attempt) => {
    const key = attempt.message.idempotency_key
    if (outgoingRef.current.get(key) !== attempt) return
    outgoingRef.current.delete(key)
    if (attempt.preview) URL.revokeObjectURL(attempt.preview)
    setOutgoing((current) => {
      const next = { ...current }
      delete next[key]
      return next
    })
  }, [])
  const richSendAttemptRef = useRef(null)
  const selectedIdRef = useRef(selectedId)
  const messagesConversationRef = useRef(selectedId)
  const hasLoadedMessagesRef = useRef(Boolean(cachedMessageData))
  const messagesCacheTrustedRef = useRef(Boolean(cachedInitialInboxMessages || cachedInitialMessages?.isFresh))
  const conversationsRef = useRef(conversations)
  const loadedListKeyRef = useRef(cachedInboxList || cachedConversations?.isFresh ? initialListKey : null)
  const pendingThreadScrollRestoreRef = useRef(
    initialSelectedId ? restoredUi.threadScrollTops?.[String(initialSelectedId)] ?? null : null,
  )
  const scrollRestoreRef = useRef(null)
  const scrollToBottomRef = useRef(true)
  const smoothSendScrollRef = useRef(false)
  const statusFilterRef = useRef(statusFilter)
  const assigneeFilterRef = useRef(assigneeFilter)
  const debouncedQueryRef = useRef(debouncedQuery)
  const currentUserIdRef = useRef(user?.id)
  const messagesRef = useRef(messages)
  const realtimeSinceRef = useRef(new Date(Date.now() - 60_000).toISOString())
  const recoveryInFlightRef = useRef(false)
  const readRequestRef = useRef(null)
  const selectedUnreadRef = useRef(0)
  const messageSearchRef = useRef(debouncedMessageSearch)
  const loadedMessageSearchRef = useRef(debouncedMessageSearch)
  messageSearchRef.current = debouncedMessageSearch
  selectedIdRef.current = selectedId
  statusFilterRef.current = statusFilter
  assigneeFilterRef.current = assigneeFilter
  debouncedQueryRef.current = debouncedQuery
  currentUserIdRef.current = user?.id
  messagesRef.current = messages
  conversationsRef.current = conversations

  const changeDraft = useCallback((value) => {
    setDraft(value)
    if (selectedIdRef.current) updateInboxDraft(inboxScope, selectedIdRef.current, value)
  }, [inboxScope])

  const selectedConversation = conversations.find((item) => String(item.id) === String(selectedId))
    || (String(linkedConversation?.id) === selectedId ? linkedConversation : null)
  const selected = selectedConversation && {
    ...selectedConversation,
    assignedAgent: selectedConversation.assigned_agent ?? selectedConversation.assignedAgent,
  }
  const selectedUnreadCount = Number(selected?.unread_count || 0)
  selectedUnreadRef.current = selectedUnreadCount
  const canSend = hasPermission(user, 'inbox', 'send')
  const canUpdate = hasPermission(user, 'inbox', 'edit')
  const canAssign = showAssignees && hasPermission(user, 'inbox', 'assign')
  const canDelete = hasPermission(user, 'inbox', 'delete')
  const canAddNote = hasPermission(user, 'inbox', 'create')
  const canManageAi = hasPermission(user, 'inbox', 'manage')
  const canUseContacts = hasPermission(user, 'contacts', 'create')
  const canUseTemplates = canSend && hasModuleAccess(user, 'templates')
  const canUseBroadcasts = hasPermission(user, 'broadcasts', 'create')
  const windowOpen = Date.now() - Date.parse(selected?.last_inbound_at) < 24 * 60 * 60 * 1000
  const contactTags = selected?.contact?.tags || []

  const visibleMessages = useMemo(() => {
    const rows = Object.values(outgoing).filter(({ scope, message }) =>
      scope === inboxScope && String(message.conversation_id) === String(selectedId)
      && (!debouncedMessageSearch || [message.content_text, message.filename].some((value) =>
        String(value || '').toLowerCase().includes(debouncedMessageSearch.toLowerCase()))))
    const local = rows.map(({ message }) => message)
    const active = new Map(rows.map((entry) => [entry.message.idempotency_key, entry]))
    const persisted = messages.filter((message) => !message.conversation_id || String(message.conversation_id) === String(selectedId))
    const combined = local.length ? mergeMessageList(local, persisted) : persisted
    return combined.map((message) => {
      const attempt = active.get(message.idempotency_key)
      if (!attempt) {
        const stale = message.sender_type !== 'customer' && !message.message_id
          && ['sending', 'pending', 'queued'].includes(message.status)
          && (message.error_title || statusCheckAt - Date.parse(message.created_at) >= 120_000)
        return stale ? { ...message, status: 'unconfirmed', error_details: message.error_details || 'Waiting for WhatsApp confirmation.' } : message
      }
      return {
        ...message,
        ...(!message.media_url && attempt.preview ? { local_media_url: attempt.preview } : {}),
        ...(attempt.message.status === 'uploading' && String(message.id).startsWith('tmp-')
          && ['uploading', 'sending'].includes(message.status)
          ? { status: 'uploading', upload_progress: attempt.message.upload_progress } : {}),
        ...(attempt.message.status === 'unconfirmed' && ['sending', 'pending'].includes(message.status)
          ? { status: 'unconfirmed', error_details: attempt.message.error_details, can_resume: true } : {}),
        ...(message.status === 'unconfirmed' ? { can_resume: true } : {}),
      }
    })
  }, [outgoing, messages, selectedId, inboxScope, debouncedMessageSearch, statusCheckAt])
  useEffect(() => {
    for (const message of messages) {
      const attempt = outgoingRef.current.get(message.idempotency_key)
      if (attempt?.scope === inboxScope && !attempt.inFlight && ['sent', 'delivered', 'read'].includes(message.status)) {
        forgetAttempt(attempt)
      }
    }
  }, [forgetAttempt, inboxScope, messages, outgoing])
  useEffect(() => {
    const oldestDeadline = messages.reduce((deadline, message) => {
      const expiry = Date.parse(message.created_at) + 120_000
      return !message.message_id && ['sending', 'pending', 'queued'].includes(message.status) && expiry > statusCheckAt
        ? Math.min(deadline, expiry) : deadline
    }, Infinity)
    if (!Number.isFinite(oldestDeadline)) return
    const timer = window.setTimeout(() => setStatusCheckAt(Date.now()), Math.max(0, oldestDeadline - Date.now()))
    return () => window.clearTimeout(timer)
  }, [messages, statusCheckAt])
  const mediaItems = useMemo(() => visibleMessages.map(mediaItem).filter(Boolean), [visibleMessages])
  const inboxConversations = useMemo(() => {
    const recent = new Map(conversations.map((conversation) => [String(conversation.id), conversation]))
    for (const { scope, message } of Object.values(outgoing)) {
      const id = String(message.conversation_id)
      const conversation = recent.get(id)
      if (scope !== inboxScope || !conversation
        || Date.parse(message.created_at) < (Date.parse(conversation.last_message_at) || 0)) continue
      recent.set(id, { ...conversation, last_message_text: messagePreview(message), last_message_at: message.created_at })
    }
    return sortConversations([...recent.values()], statusFilter)
  }, [conversations, outgoing, inboxScope, statusFilter])

  const loadConversations = useCallback(async (page = 1, append = false, background = false) => {
    if (listAbortRef.current && background) return false
    listAbortRef.current?.abort()
    const controller = new AbortController()
    listAbortRef.current = controller
    const requestId = ++listRequestSeqRef.current
    const requestParams = {
      search: debouncedQuery || undefined,
      status: statusFilter,
      assigned: assigneeFilter,
      per_page: 30,
      page,
    }
    const listKey = inboxListKey(debouncedQuery, statusFilter, assigneeFilter)
    const sameKeyRefresh = loadedListKeyRef.current === listKey
    const cachedSnapshot = page === 1
      ? getInboxSnapshot(inboxScope)?.conversationList
      : null
    const matchingSnapshot = cachedSnapshot?.key === listKey ? cachedSnapshot : null
    const cached = page === 1
      ? getCachedApiResponse('/api/app/conversations', { params: requestParams })
      : null
    const hasCached = Boolean(matchingSnapshot || cached)
    const isFresh = matchingSnapshot
      ? isInboxCacheFresh(matchingSnapshot, CONVERSATION_CACHE_TTL)
      : Boolean(cached?.isFresh)

    if (!background && page === 1) {
      if (hasCached) {
        const rows = matchingSnapshot?.rows || extractList(cached.data)
        const visibleIds = new Set(rows.map((item) => String(item.id)))
        const merged = mergeConversations(conversationsRef.current, rows, statusFilter)
        const visible = sameKeyRefresh ? merged : merged.filter((item) => visibleIds.has(String(item.id)))
        conversationsRef.current = visible
        setConversations(visible)
        setPagination(matchingSnapshot?.pagination || extractPaginator(cached.data))
        if (matchingSnapshot || cached?.isFresh) loadedListKeyRef.current = listKey
      }
      setLoadingList(!hasCached)
    }
    if (append) setLoadingMore(true)
    if (hasCached && isFresh && !background) {
      if (listAbortRef.current === controller) listAbortRef.current = null
      return true
    }

    const realtimeChanges = new Map()
    listRealtimeChangesRef.current = realtimeChanges
    const refreshInBackground = background || hasCached
    try {
      const { data } = await api.get('/api/app/conversations', {
        signal: controller.signal,
        params: requestParams,
      })
      if (controller.signal.aborted || requestId !== listRequestSeqRef.current) return false
      const rows = extractList(data)
      const current = conversationsRef.current
      const nextPagination = extractPaginator(data)
      const fetchedWholeList = !nextPagination.lastPage || nextPagination.lastPage <= 1
      let nextRows
      if (append) {
        nextRows = mergeConversations(current, rows, statusFilterRef.current)
      } else if (background || sameKeyRefresh) {
        nextRows = fetchedWholeList
          ? sortConversations(rows, statusFilterRef.current)
          : mergeConversations(current, rows, statusFilterRef.current)
      } else {
        const visibleIds = new Set(rows.map((item) => String(item.id)))
        nextRows = mergeConversations(current, rows, statusFilterRef.current)
          .filter((item) => visibleIds.has(String(item.id)))
      }
      nextRows = reconcileConversationList(nextRows, realtimeChanges, {
        query: debouncedQuery, status: statusFilter, assignee: assigneeFilter, userId: user?.id,
      })
      conversationsRef.current = nextRows
      setConversations(nextRows)
      setPagination(nextPagination)
      if (!append) loadedListKeyRef.current = listKey
      setInboxConversationList(inboxScope, {
        key: listKey,
        rows: nextRows,
        pagination: nextPagination,
        filters: { query: debouncedQuery, status: statusFilter, assignee: assigneeFilter, userId: user?.id },
      })
      setListError('')
      return true
    } catch (requestError) {
      if (!refreshInBackground && !controller.signal.aborted && requestError.code !== 'ERR_CANCELED') setListError(errorMessage(requestError, 'Unable to load conversations.'))
      return false
    } finally {
      if (listRealtimeChangesRef.current === realtimeChanges) listRealtimeChangesRef.current = null
      if (listAbortRef.current === controller && requestId === listRequestSeqRef.current) {
        listAbortRef.current = null
        setLoadingList(false)
        setLoadingMore(false)
      }
    }
  }, [debouncedQuery, statusFilter, assigneeFilter, inboxScope, user?.id])

  const loadOptions = useCallback(async (signal) => {
    const cachedOptions = getInboxSnapshot(inboxScope)?.options
    if (cachedOptions?.agents && cachedOptions?.quickReplies && cachedOptions?.tags
      && isInboxCacheFresh(cachedOptions, OPTIONS_CACHE_TTL)) return

    try {
      const [agentResult, replyResult, tagResult] = await Promise.allSettled([
        showAssignees ? api.get('/api/app/agents', { signal, params: { assignment_picker: 1 } }) : Promise.resolve({ data: [] }),
        canSend ? api.get('/api/app/quick-replies', { signal }) : Promise.resolve({ data: [] }),
        api.get('/api/app/tags', { signal }),
      ])
      if (signal?.aborted) return
      const nextOptions = {}
      if (agentResult.status === 'fulfilled') {
        nextOptions.agents = extractList(agentResult.value.data)
        setAgents(nextOptions.agents)
      }
      if (replyResult.status === 'fulfilled') {
        nextOptions.quickReplies = extractList(replyResult.value.data)
        setQuickReplies(nextOptions.quickReplies)
      }
      if (tagResult.status === 'fulfilled') {
        nextOptions.tags = extractList(tagResult.value.data)
        setTags(nextOptions.tags)
      }
      setInboxOptions(inboxScope, nextOptions)
      const failure = [agentResult, replyResult, tagResult].find((result) => result.status === 'rejected')
      if (failure) throw failure.reason
    } catch (requestError) {
      if (requestError.code !== 'ERR_CANCELED') toast.error(errorMessage(requestError, 'Unable to load chat options.'))
    }
  }, [inboxScope, toast, canSend, showAssignees])

  const loadNotes = useCallback(async (id, signal) => {
    if (!id) return
    setNotesLoading(true)
    try {
      const { data } = await api.get(`/api/app/conversations/${id}/notes`, { signal })
      if (!signal?.aborted && selectedIdRef.current === id) setNotes(extractList(data))
    } catch (requestError) {
      if (requestError.code !== 'ERR_CANCELED') toast.error(errorMessage(requestError, 'Unable to load notes.'))
    } finally {
      if (!signal?.aborted && selectedIdRef.current === id) setNotesLoading(false)
    }
  }, [toast])

  const loadMessages = useCallback(async (id, options = {}) => {
    const { background = false, cursor = null, search = debouncedMessageSearch, markRead = false } = options
    if (!id) return false

    if (threadAbortRef.current && background) return false
    threadAbortRef.current?.abort()
    const controller = new AbortController()
    threadAbortRef.current = controller
    const requestParams = { cursor: cursor || undefined, per_page: 50, search: search || undefined }
    const cachedSnapshot = !cursor && !search ? getInboxMessages(inboxScope, id) : null
    const cached = cursor
      ? null
      : getCachedApiResponse(`/api/app/conversations/${id}/messages`, { params: requestParams })
    const hasCached = Boolean(cachedSnapshot || cached)

    if (!cursor && !background) {
      if (cachedSnapshot) {
        setMessages(chronological(cachedSnapshot.messages))
        setMessageCursor(cachedSnapshot.cursor || { next: null, hasMore: false })
        messagesConversationRef.current = id
        hasLoadedMessagesRef.current = true
        messagesCacheTrustedRef.current = true
        loadedMessageSearchRef.current = ''
      } else if (cached) {
        setMessages(chronological(extractList(cached.data)))
        setMessageCursor({ next: cached.data?.next_cursor || null, hasMore: Boolean(cached.data?.next_cursor) })
        messagesConversationRef.current = id
        hasLoadedMessagesRef.current = true
        messagesCacheTrustedRef.current = Boolean(cached.isFresh)
        loadedMessageSearchRef.current = search
      }
      setLoadingMessages(!hasCached)
      setThreadError('')
      if (!cachedSnapshot && !cached) scrollToBottomRef.current = true
    } else if (cursor) {
      setLoadingOlder(true)
      loadingOlderRef.current = true
    } else if (background) {
      const node = threadRef.current
      scrollToBottomRef.current = Boolean(node && node.scrollHeight - node.scrollTop - node.clientHeight < 120)
    }

    const markConversationRead = async (viewedMessages) => {
      if (!markRead || document.visibilityState !== 'visible' || selectedIdRef.current !== id) return
      const throughMessageId = newestViewedInboundId(viewedMessages, id)
      if (!throughMessageId) return
      try {
        const { data } = await api.post(`/api/app/conversations/${id}/read`, { through_message_id: throughMessageId }, { signal: controller.signal })
        dispatchInboxChanged({ conversationId: id })
        setConversations((items) => items.map((item) => String(item.id) === String(id) ? { ...item, unread_count: data.unread_count } : item))
      } catch (requestError) {
        if (requestError.code !== 'ERR_CANCELED') toast.error(errorMessage(requestError, 'Unable to mark the conversation as read.'))
      }
    }

    try {
      if (!cursor && !search && cachedSnapshot) {
        if (!background && isInboxCacheFresh(cachedSnapshot, MESSAGE_CACHE_TTL)) {
          await markConversationRead(cachedSnapshot.messages)
          return true
        }

        const ids = cachedSnapshot.messages.map((message) => Number(message.id)).filter(Number.isFinite)
        const since = new Date(cachedSnapshot.updatedAt).toISOString()
        const oldestId = ids.length ? Math.min(...ids) : 0
        const latestId = ids.length ? Math.max(...ids) : 0
        let nextMessages = mergeMessageList(
          getInboxMessages(inboxScope, id)?.messages || cachedSnapshot.messages,
          messagesRef.current.filter((message) => String(message.conversation_id) === String(id)),
        )
        let messageCursor
        do {
          const { data } = await api.get('/api/app/realtime/sync', {
            signal: controller.signal,
            params: {
              conversation_id: id,
              after_id: latestId,
              oldest_id: oldestId,
              since,
              message_cursor: messageCursor,
              skip_conversations: true,
            },
          })
          if (controller.signal.aborted || selectedIdRef.current !== id) return false
          nextMessages = mergeMessageList(nextMessages, data.messages || [])
          messageCursor = data.next_message_cursor || undefined
        } while (messageCursor)

        setMessages(nextMessages)
        setInboxMessages(inboxScope, id, { messages: nextMessages, cursor: cachedSnapshot.cursor })
        messagesConversationRef.current = id
        hasLoadedMessagesRef.current = true
        messagesCacheTrustedRef.current = true
        loadedMessageSearchRef.current = ''
        await markConversationRead(nextMessages)
        return true
      }

      if (!cursor && !search && cached && cached.isFresh && !background) {
        messagesCacheTrustedRef.current = true
        setInboxMessages(inboxScope, id, {
          messages: extractList(cached.data),
          cursor: { next: cached.data?.next_cursor || null, hasMore: Boolean(cached.data?.next_cursor) },
        })
        await markConversationRead(extractList(cached.data))
        return true
      }

      const { data } = await api.get(`/api/app/conversations/${id}/messages`, {
        params: requestParams,
        signal: controller.signal,
      })
      if (controller.signal.aborted || selectedIdRef.current !== id) return false

      const batch = chronological(extractList(data))
      let nextMessages
      if (cursor) {
        nextMessages = mergeMessageList(messagesRef.current, batch)
        setMessages(nextMessages)
      } else if (messagesConversationRef.current === id && loadedMessageSearchRef.current === search) {
        nextMessages = mergeMessageList(messagesRef.current, batch)
        setMessages(nextMessages)
      } else {
        nextMessages = batch
        setMessages(batch)
      }

      messagesConversationRef.current = id
      hasLoadedMessagesRef.current = true
      messagesCacheTrustedRef.current = true
      loadedMessageSearchRef.current = search
      const nextCursor = { next: data.next_cursor || null, hasMore: Boolean(data.next_cursor) }
      if (!background || cursor) {
        setMessageCursor(nextCursor)
      }
      if (!search) {
        setInboxMessages(inboxScope, id, {
          messages: cursor ? nextMessages : mergeMessageList(cachedSnapshot?.messages || [], batch),
          cursor: cursor || !background
            ? nextCursor
            : cachedSnapshot?.cursor || { next: null, hasMore: false },
        })
      }

      await markConversationRead(nextMessages)
      return true
    } catch (requestError) {
      if (requestError?.name === 'CanceledError' || requestError?.code === 'ERR_CANCELED') return false
      if (!background) setThreadError(errorMessage(requestError, 'Unable to load messages.'))
      return false
    } finally {
      if (threadAbortRef.current === controller) {
        threadAbortRef.current = null
        setLoadingMessages(false)
        setLoadingOlder(false)
        loadingOlderRef.current = false
      }
    }
  }, [debouncedMessageSearch, inboxScope, toast])

  const applyMessages = useCallback((incoming, existingOnly = false, forceScroll = false) => {
    const rows = Array.isArray(incoming) ? incoming : [incoming]
    const conversationId = rows[0]?.conversation_id
    if (!rows.length || (conversationId && String(conversationId) !== String(selectedIdRef.current))) return

    setMessages((current) => {
      if (conversationId && String(conversationId) !== String(selectedIdRef.current)) return current
      const matching = existingOnly || messageSearchRef.current
        ? rows.filter((row) => outgoingRef.current.has(row.idempotency_key)
          || current.some((message) => String(message.id) === String(row.id)
          || (row.idempotency_key && row.idempotency_key === message.idempotency_key))
          || (!existingOnly && [row.content_text, row.filename, row.template_name].some((value) => String(value || '').toLowerCase().includes(messageSearchRef.current.toLowerCase()))))
        : rows
      const next = mergeMessageList(current, matching)
      if (next === current) return current
      scrollToBottomRef.current = forceScroll || nearBottomRef.current
      return next
    })
  }, [])

  const applyConversations = useCallback((incoming, preserveLatest = false) => {
    const rows = Array.isArray(incoming) ? incoming : [incoming]
    if (!rows.length) return

    rows.forEach((row) => {
      if (!row?.id) return
      const id = String(row.id)
      const changes = listRealtimeChangesRef.current
      changes?.set(id, { ...changes.get(id), ...row })
    })
    setConversations((current) => {
      let next = current
      rows.forEach((row) => {
        if (!row?.id) return
        const id = String(row.id)
        const previous = next.find((item) => String(item.id) === id)
        const stalePreview = preserveLatest && Date.parse(row.last_message_at) < Date.parse(previous?.last_message_at)
        const update = stalePreview ? { ...row, last_message_at: previous.last_message_at, last_message_text: previous.last_message_text } : row
        const merged = previous ? mergeConversations([previous], [update])[0] : update
        const visible = conversationMatchesFilters(
          merged,
          statusFilterRef.current,
          assigneeFilterRef.current,
          debouncedQueryRef.current,
          currentUserIdRef.current,
        )
        next = visible ? mergeConversations(next, [merged], statusFilterRef.current) : removeConversations(next, [id])
      })
      return next
    })
    setLinkedConversation((current) => {
      if (!current) return current
      const match = rows.find((row) => String(row.id) === String(current.id))
      if (!match) return current
      return { ...current, ...match, contact: match.contact || current.contact }
    })
  }, [])

  const failOptimisticMessage = (id) => {
    setMessages((current) => current.map((message) => message.id === id ? { ...message, status: 'failed' } : message))
  }

  const removeMessageItems = useCallback((ids) => {
    setMessages((current) => removeMessages(current, ids))
  }, [])

  const removeConversationItems = useCallback((ids) => {
    const removed = Array.isArray(ids) ? ids : [ids]
    removed.forEach((id) => listRealtimeChangesRef.current?.set(String(id), null))
    setConversations((current) => removeConversations(current, removed))
    removed.forEach((id) => applyInboxRealtimeEvent(inboxScope, 'conversation.deleted', { conversation_id: id }, user))
    if (removed.some((id) => String(id) === String(selectedIdRef.current))) {
      setSelectedId('')
      setMessages([])
      setLinkedConversation(null)
      setParams((current) => {
        const next = new URLSearchParams(current)
        next.delete('conversation')
        next.delete('c')
        return next
      }, { replace: true })
    }
  }, [inboxScope, setParams, user])

  const markIncomingRead = useCallback((conversation) => {
    if (!conversation?.unread_count || String(conversation.id) !== selectedIdRef.current
      || document.visibilityState !== 'visible' || !canUpdate) return
    // Coalesce a burst and acknowledge only messages loaded in this thread.
    window.clearTimeout(readRequestRef.current)
    readRequestRef.current = window.setTimeout(() => {
      readRequestRef.current = null
      if (String(conversation.id) !== selectedIdRef.current || document.visibilityState !== 'visible') return
      const id = conversation.id
      const throughMessageId = newestViewedInboundId(messagesRef.current, id)
      if (!throughMessageId || messageSearchRef.current) return
      api.post(`/api/app/conversations/${id}/read`, { through_message_id: throughMessageId }).then(({ data }) => {
        setConversations((items) => items.map((item) => String(item.id) === String(id) ? { ...item, unread_count: data.unread_count } : item))
      }).catch(() => {})
    }, 150)
  }, [canUpdate])

  const recoverRealtime = useCallback(async () => {
    if (recoveryInFlightRef.current) return
    recoveryInFlightRef.current = true

    try {
      const conversationId = selectedIdRef.current || undefined
      const ids = conversationId && messagesConversationRef.current === conversationId
        ? messagesRef.current.map((message) => Number(message.id)).filter(Number.isFinite)
        : []
      const since = realtimeSinceRef.current
      let through
      let messageCursor
      let conversationCursor
      let messagesChanged = false
      let conversationsChanged = false
      do {
        const { data } = await api.get('/api/app/realtime/sync', {
          params: {
            conversation_id: conversationId,
            after_id: ids.length ? Math.max(...ids) : undefined,
            oldest_id: ids.length ? Math.min(...ids) : undefined,
            since,
            through,
            message_cursor: messageCursor,
            conversation_cursor: conversationCursor,
            skip_messages: Boolean(through && !messageCursor),
            skip_conversations: Boolean(through && !conversationCursor),
          },
        })
        through ??= data.server_time
        messageCursor = data.next_message_cursor
        conversationCursor = data.next_conversation_cursor
        if (data.messages?.length) {
          if (data.messages.some((message) => message.sender_type === 'customer') && !nearBottomRef.current) {
            setNewMessagesAvailable(true)
            setShowScrollToBottom(true)
          }
          data.messages.forEach((message) => applyInboxRealtimeEvent(inboxScope, 'message.updated', { message }, user))
          applyMessages(data.messages, false, nearBottomRef.current)
          messagesChanged = true
        }
        if (data.conversations?.length) {
          conversationsChanged = true
          data.conversations.forEach((conversation) => {
            applyInboxRealtimeEvent(inboxScope, 'conversation.updated', { conversation }, user)
          })
          applyConversations(data.conversations)
          markIncomingRead(data.conversations.find((row) => String(row.id) === selectedIdRef.current))
        }
      } while (messageCursor || conversationCursor)
      if (through) realtimeSinceRef.current = through
      if (messagesChanged || conversationsChanged) dispatchInboxChanged({ conversationId, messagesChanged })
    } catch {
      void 0
    } finally {
      recoveryInFlightRef.current = false
    }
  }, [applyConversations, applyMessages, inboxScope, markIncomingRead, user])

  useEffect(() => {
    const timer = setTimeout(() => setDebouncedQuery(query), 300)
    return () => clearTimeout(timer)
  }, [query])

  useEffect(() => {
    const timer = setTimeout(() => setDebouncedMessageSearch(messageSearch), 350)
    return () => clearTimeout(timer)
  }, [messageSearch])

  useEffect(() => {
    if (!moreOpen) return undefined
    const close = (event) => {
      if (!threadMoreRef.current?.contains(event.target)) setMoreOpen(false)
    }
    const onKey = (event) => { if (event.key === 'Escape') setMoreOpen(false) }
    window.addEventListener('mousedown', close)
    window.addEventListener('keydown', onKey)
    return () => {
      window.removeEventListener('mousedown', close)
      window.removeEventListener('keydown', onKey)
    }
  }, [moreOpen])

  useEffect(() => {
    const controller = new AbortController()
    const timer = window.setTimeout(() => loadOptions(controller.signal), 0)
    return () => {
      window.clearTimeout(timer)
      controller.abort()
    }
  }, [loadOptions])

  useEffect(() => {
    if (inboxStateScope === inboxScope) return
    setInboxStateScope(inboxScope)
    loadedListKeyRef.current = null
    setConversations([])
    conversationsRef.current = []
    setPagination({ currentPage: 1, lastPage: 1, total: 0 })
    setLinkedConversation(null)
    setMessages([])
    messagesConversationRef.current = ''
    hasLoadedMessagesRef.current = false
    messagesCacheTrustedRef.current = false
    setMessageCursor({ next: null, hasMore: false })
    setAgents([])
    setQuickReplies([])
    setTags([])
    setDraft('')
    setLoadingList(true)
    setListError('')
    setThreadError('')
  }, [inboxScope, inboxStateScope])

  useEffect(() => {
    const timer = window.setTimeout(() => loadConversations(), 0)
    return () => {
      window.clearTimeout(timer)
      listAbortRef.current?.abort()
      listAbortRef.current = null
    }
  }, [loadConversations])

  useEffect(() => {
    if (inboxStateScope !== inboxScope) return
    updateInboxUi(inboxScope, {
      selectedId,
      mobileView,
      query,
      statusFilter,
      assigneeFilter,
      messageSearch,
      linkedConversation,
    })
  }, [inboxScope, inboxStateScope, selectedId, mobileView, query, statusFilter, assigneeFilter, messageSearch, linkedConversation])

  useEffect(() => {
    if (inboxStateScope !== inboxScope) return
    const key = inboxListKey(debouncedQuery, statusFilter, assigneeFilter)
    if (loadedListKeyRef.current !== key) return
    const filters = { query: debouncedQuery, status: statusFilter, assignee: assigneeFilter, userId: user?.id }
    const cached = getInboxSnapshot(inboxScope)?.conversationList
    if (cached?.key === key
      && JSON.stringify(cached.rows) === JSON.stringify(conversations)
      && JSON.stringify(cached.pagination) === JSON.stringify(pagination)
      && JSON.stringify(cached.filters) === JSON.stringify(filters)) return
    setInboxConversationList(inboxScope, {
      key,
      rows: conversations,
      pagination,
      filters,
    })
  }, [inboxScope, inboxStateScope, conversations, pagination, debouncedQuery, statusFilter, assigneeFilter, user?.id])

  useEffect(() => {
    if (inboxStateScope !== inboxScope) return
    if (!selectedId || selectedId !== messagesConversationRef.current
      || !hasLoadedMessagesRef.current || !messagesCacheTrustedRef.current
      || loadedMessageSearchRef.current || debouncedMessageSearch) return
    const cached = getInboxMessages(inboxScope, selectedId)
    const cursorMatches = cached && JSON.stringify(cached.cursor) === JSON.stringify(messageCursor)
    if (cached && cursorMatches && JSON.stringify(cached.messages) === JSON.stringify(messages)) return
    setInboxMessages(inboxScope, selectedId, { messages, cursor: messageCursor })
  }, [inboxScope, inboxStateScope, selectedId, messages, messageCursor, debouncedMessageSearch])

  useEffect(() => {
    if (urlFilter) setStatusFilter(INBOX_FILTERS.includes(urlFilter) ? urlFilter : 'all')
  }, [urlFilter])

  useEffect(() => {
    if (!selectedId) return
    const match = conversations.find((item) => String(item.id) === String(selectedId))
    if (match) setLinkedConversation(match)
  }, [conversations, selectedId])

  const needsLinkedConversation = Boolean(urlConversation && selectedId === urlConversation
    && !conversations.some((item) => String(item.id) === urlConversation)
    && String(linkedConversation?.id) !== urlConversation)
  useEffect(() => {
    if (loadingList || !needsLinkedConversation) return
    const controller = new AbortController()
    api.get(`/api/app/conversations/${urlConversation}`, { signal: controller.signal })
      .then(({ data }) => { if (!controller.signal.aborted) setLinkedConversation(data) })
      .catch((error) => {
        if (error.code !== 'ERR_CANCELED') setThreadError(errorMessage(error, 'Unable to open the conversation.'))
      })
    return () => controller.abort()
  }, [loadingList, needsLinkedConversation, urlConversation])

  useEffect(() => {
    setSelectedId(urlConversation || '')
    setMobileView(urlConversation ? 'thread' : 'list')
  }, [urlConversation])

  useLayoutEffect(() => {
    const activeMessageSearch = messageSearchRef.current
    const cachedSnapshot = selectedId && !activeMessageSearch
      ? getInboxMessages(inboxScope, selectedId)
      : null
    const cachedApi = selectedId
      ? getCachedApiResponse(`/api/app/conversations/${selectedId}/messages`, {
        params: { cursor: undefined, per_page: 50, search: activeMessageSearch || undefined },
      })
      : null
    const hasCached = Boolean(cachedSnapshot || cachedApi)

    messagesConversationRef.current = selectedId
    hasLoadedMessagesRef.current = hasCached
    messagesCacheTrustedRef.current = Boolean(cachedSnapshot || cachedApi?.isFresh)
    loadedMessageSearchRef.current = cachedSnapshot ? '' : activeMessageSearch
    setMessages(cachedSnapshot
      ? chronological(cachedSnapshot.messages)
      : cachedApi ? chronological(extractList(cachedApi.data)) : [])
    setMessageCursor(cachedSnapshot?.cursor || (cachedApi
      ? { next: cachedApi.data?.next_cursor || null, hasMore: Boolean(cachedApi.data?.next_cursor) }
      : { next: null, hasMore: false }))
    setLoadingMessages(Boolean(selectedId && !hasCached))
    setDraft(restoredUi.drafts?.[String(selectedId)] || '')
    scrollRestoreRef.current = null
    const shouldOpenAtLatest = forceLatestOnSelectionRef.current
      || (urlConversation && String(urlConversation) !== String(restoredUi.selectedId))
    pendingThreadScrollRestoreRef.current = selectedId && !shouldOpenAtLatest
      ? getInboxSnapshot(inboxScope)?.ui.threadScrollTops?.[String(selectedId)] ?? null
      : null
    forceLatestOnSelectionRef.current = false
    scrollToBottomRef.current = shouldOpenAtLatest || pendingThreadScrollRestoreRef.current == null
    nearBottomRef.current = true
    previousThreadScrollTopRef.current = 0
    loadingOlderRef.current = false
    setLoadingOlder(false)
    setShowScrollToBottom(false)
    setNewMessagesAvailable(false)
    setSelectedFile(null)
    setReplyTo(null)
    setSidePanel('')
    setTagPickerOpen(false)
    setNoteEditorOpen(false)
    setNotes([])
    setNotesLoading(false)
    setNoteDraft('')
    setMediaViewer(null)
    setThreadSearchOpen(false)
  }, [selectedId, inboxScope])

  useEffect(() => {
    if (!selectedId) return
    const timer = window.setTimeout(() => {
      loadMessages(selectedId, {
        // Always confirm the read state when a thread is opened. The backend
        // deduplicates Meta read receipts by wamid, so repeated opens are safe.
        markRead: canUpdate && !debouncedMessageSearch,
      })
    }, 0)
    return () => {
      window.clearTimeout(timer)
      threadAbortRef.current?.abort()
      threadAbortRef.current = null
    }
  }, [debouncedMessageSearch, loadMessages, canUpdate, selectedId])

  useEffect(() => {
    // A conversation opened from a URL or a filtered list may arrive before
    // the thread load runs; mark it read as soon as its unread state is known.
    if (!selected || !selectedUnreadCount) return
    markIncomingRead(selected)
  }, [selected?.id, selectedUnreadCount, markIncomingRead])

  useEffect(() => {
    if (!selectedId || (sidePanel !== 'notes' && sidePanel !== 'info')) return
    const controller = new AbortController()
    loadNotes(selectedId, controller.signal)
    return () => controller.abort()
  }, [sidePanel, selectedId, selected?.notes_count, loadNotes])

  useEffect(() => subscribeToRealtime({
    activityUserId: user?.id,
    activityOwnerId: user?.account_owner_id,
    onConversationActivity: receiveActivity,
    onConnectionChange: (ready) => {
      if (ready) hasConnectedRef.current = true
      realtimeConnectedRef.current = ready
      setRealtimeConnected(ready)
    },
    onMessageCreated: (payload) => {
      if (!payload?.message) return void recoverRealtime()
      const isActiveConversation = String(payload.message.conversation_id) === String(selectedIdRef.current)
      const isNearBottom = nearBottomRef.current
      if (typeof payload.webhook_received_at === 'number' && typeof performance.mark === 'function') {
        const messageId = payload.message.id
        const socketReceivedAt = Date.now()
        window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
          performance.clearMarks('wacrm:inbox-message')
          performance.mark('wacrm:inbox-message', {
            detail: { messageId, webhookReceivedAt: payload.webhook_received_at * 1000, socketReceivedAt, frameAt: Date.now() },
          })
        }))
      }
      if (isActiveConversation && payload.message.sender_type === 'customer' && !isNearBottom) {
        setNewMessagesAvailable(true)
        setShowScrollToBottom(true)
      }
      if (payload?.message) applyMessages(payload.message, false, isActiveConversation && isNearBottom)
      if (payload?.conversation) {
        applyConversations(payload.conversation, true)
        if (payload.message.sender_type === 'customer') markIncomingRead(payload.conversation)
      } else {
        void recoverRealtime()
      }
    },
    onMessageUpdated: (payload) => {
      if (!payload?.message) return void recoverRealtime()
      if (payload?.message) applyMessages(payload.message, true)
    },
    onMessageStatusChanged: (payload) => {
      if (!payload?.message) return void recoverRealtime()
      if (payload?.message) applyMessages(payload.message, true)
    },
    onMessageDeleted: (payload) => {
      if (!payload?.message_id && !payload?.messageId) {
        if (selectedIdRef.current) void loadMessages(selectedIdRef.current)
        return
      }
      if (payload?.message_id || payload?.messageId) removeMessageItems(payload.message_id || payload.messageId)
      if (payload?.conversation) applyConversations(payload.conversation)
    },
    onConversationUpdated: (payload) => {
      if (!payload?.conversation) {
        void loadConversations(1, false, true)
        if (selectedIdRef.current) {
          const id = selectedIdRef.current
          api.get(`/api/app/conversations/${id}`).catch((error) => {
            if (error.response?.status === 404) removeConversationItems(id)
          })
        }
        return
      }
      const conversation = payload.conversation
      if (conversationVisibleToUser(conversation, user)) applyConversations(conversation)
      else removeConversationItems(conversation.id)
    },
    onConversationDeleted: (payload) => {
      if (!payload?.conversation_id && !payload?.conversationId) {
        void loadConversations(1, false, true)
        if (selectedIdRef.current) {
          const id = selectedIdRef.current
          api.get(`/api/app/conversations/${id}`).catch((error) => {
            if (error.response?.status === 404) removeConversationItems(id)
          })
        }
        return
      }
      if (payload?.conversation_id || payload?.conversationId) removeConversationItems(payload.conversation_id || payload.conversationId)
    },
    onReconnected: () => {
      void recoverRealtime()
    },
  }), [user?.id, user?.account_owner_id, user?.role, receiveActivity, applyConversations, applyMessages, recoverRealtime, removeConversationItems, removeMessageItems, markIncomingRead, loadConversations, loadMessages])

  useEffect(() => {
    if (realtimeConnected || !hasConnectedRef.current) return undefined
    const timer = window.setTimeout(() => toast.warning('Connection lost. Reconnecting…'), 2500)
    return () => window.clearTimeout(timer)
  }, [realtimeConnected, toast])

  useEffect(() => {
    const recoverVisible = () => {
      if (document.visibilityState === 'visible') void recoverRealtime()
    }
    const pollDelay = !realtimeConnected || pollWorkspaceInbox ? 5_000 : 15_000
    if (!realtimeConnected || pollWorkspaceInbox) recoverVisible()
    const timer = window.setInterval(recoverVisible, pollDelay)
    document.addEventListener('visibilitychange', recoverVisible)
    return () => {
      window.clearInterval(timer)
      document.removeEventListener('visibilitychange', recoverVisible)
    }
  }, [realtimeConnected, recoverRealtime, pollWorkspaceInbox])

  useEffect(() => () => window.clearTimeout(readRequestRef.current), [])

  useLayoutEffect(() => {
    const node = threadRef.current
    if (!node) return
    if (pendingThreadScrollRestoreRef.current != null) {
      if (loadingMessages) return
      node.scrollTop = pendingThreadScrollRestoreRef.current
      pendingThreadScrollRestoreRef.current = null
      scrollToBottomRef.current = false
    } else if (scrollRestoreRef.current) {
      const { height, top } = scrollRestoreRef.current
      node.scrollTop = top + node.scrollHeight - height
      scrollRestoreRef.current = null
    } else if (scrollToBottomRef.current) {
      if (smoothSendScrollRef.current && node.scrollTo
        && !window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
        node.scrollTo({ top: node.scrollHeight, behavior: 'smooth' })
      } else {
        node.scrollTop = node.scrollHeight
      }
      scrollToBottomRef.current = false
    }
    smoothSendScrollRef.current = false
    const nearBottom = node.scrollHeight - node.scrollTop - node.clientHeight < 120
    nearBottomRef.current = nearBottom
    if (nearBottom) setNewMessagesAvailable(false)
    setShowScrollToBottom(!nearBottom)
  }, [visibleMessages, loadingMessages, selectedId, selectedConversation])

  useEffect(() => {
    const node = threadRef.current
    if (!node || typeof ResizeObserver === 'undefined') return undefined

    const observer = new ResizeObserver(() => {
      if (nearBottomRef.current) node.scrollTop = node.scrollHeight
    })
    node.querySelectorAll('.message').forEach((message) => observer.observe(message))
    return () => observer.disconnect()
  }, [messages, selectedId])

  const changeFilter = (key, value) => {
    if (key === 'query') {
      setQuery(value)
      setListScrollTop(0)
      updateInboxUi(inboxScope, { listScrollTop: 0 })
    }
    if (key === 'status') {
      setStatusFilter(value)
      setListScrollTop(0)
      updateInboxUi(inboxScope, { listScrollTop: 0 })
      setMobileView('list')
      setParams((current) => {
        const next = new URLSearchParams(current)
        if (value === 'all') next.delete('filter')
        else next.set('filter', value)
        return next
      }, { replace: true })
    }
    if (key === 'assignee') {
      setAssigneeFilter(value)
      setListScrollTop(0)
      updateInboxUi(inboxScope, { listScrollTop: 0 })
    }
  }

  const openConversation = (id) => {
    const value = String(id)
    if (value !== String(selectedIdRef.current)) forceLatestOnSelectionRef.current = true
    else if (threadRef.current) {
      threadRef.current.scrollTo({ top: threadRef.current.scrollHeight, behavior: 'smooth' })
      setShowScrollToBottom(false)
      setNewMessagesAvailable(false)
    }
    setSelectedId(value)
    setMobileView('thread')
    setParams((current) => {
      const next = new URLSearchParams(current)
      next.delete('conversation')
      next.set('c', value)
      return next
    }, { replace: true })
  }

  const backToList = () => {
    setSelectedId('')
    setMobileView('list')
    setParams((current) => {
      const next = new URLSearchParams(current)
      next.delete('conversation')
      next.delete('c')
      return next
    }, { replace: true })
  }

  const loadOlderMessages = async () => {
    if (loadingOlderRef.current || !messageCursor.next || !selectedId) return
    loadingOlderRef.current = true
    const node = threadRef.current
    scrollRestoreRef.current = node ? { height: node.scrollHeight, top: node.scrollTop } : null
    const loaded = await loadMessages(selectedId, { cursor: messageCursor.next })
    if (!loaded) {
      scrollRestoreRef.current = null
      loadingOlderRef.current = false
    }
  }

  const scrollToLatest = () => {
    const node = threadRef.current
    if (!node) return
    node.scrollTo({ top: node.scrollHeight, behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
    nearBottomRef.current = true
    setShowScrollToBottom(false)
    setNewMessagesAvailable(false)
  }

  const patchConversation = async (path, payload, optimistic, key) => {
    if (!selectedId) return
    setBusyAction(key)
    setConversations((items) => items.map((item) => String(item.id) === String(selectedId) ? { ...item, ...optimistic } : item))
    try {
      const { data } = await api.patch(`/api/app/conversations/${selectedId}/${path}`, payload)
      setConversations((items) => items.map((item) => String(item.id) === String(selectedId) ? { ...item, ...data, contact: item.contact, assignedAgent: item.assignedAgent } : item))
    } catch (requestError) {
      setConversations((items) => items.map((item) => String(item.id) === String(selectedId) ? { ...item, ...optimistic, ...(key === 'status' ? { status: selected?.status } : { assignedAgent: selected?.assignedAgent }) } : item))
      toast.error(errorMessage(requestError, 'Unable to update the conversation.'))
      loadConversations(1, false, true)
    } finally {
      setBusyAction('')
    }
  }

  const changeStatus = (status) => patchConversation('status', { status }, { status }, 'status')

  const transferConversation = async (conversation, assigneeId) => {
    if (!conversation?.id || !canAssign) return
    const conversationId = conversation.id
    const agent = agents.find((item) => String(item.id) === String(assigneeId))
    setBusyAction('assignee')
    try {
      const { data } = await api.patch(`/api/app/conversations/${conversationId}/assign`, { assignee_id: assigneeId })
      const receiverId = data.assigned_agent_id ?? assigneeId
      applyInboxRealtimeEvent(inboxScope, 'conversation.updated', { conversation: data }, user)
      const canStillSee = user?.role === 'owner' || String(receiverId) === String(user?.id)
      if (!canStillSee) {
        setConversations((items) => items.filter((item) => String(item.id) !== String(conversationId)))
        if (String(conversationId) === String(selectedIdRef.current)) {
          setLinkedConversation(null)
          setSelectedId('')
          setMessages([])
          setMessageCursor({ next: null, hasMore: false })
          setReplyTo(null)
          setSidePanel('')
          setMobileView('list')
          setParams((current) => {
            const next = new URLSearchParams(current)
            next.delete('conversation')
            next.delete('c')
            return next
          }, { replace: true })
        }
      } else {
        setConversations((items) => items.map((item) => String(item.id) === String(conversationId)
          ? { ...item, ...data, contact: item.contact, notes_count: item.notes_count, assignedAgent: data.assignedAgent || agent || null }
          : item))
        if (String(conversationId) === String(linkedConversation?.id)) {
          setLinkedConversation((current) => current ? { ...current, ...data, assignedAgent: data.assignedAgent || agent || null } : current)
        }
      }
      toast.success(receiverId ? `Conversation assigned to ${data.assigned_agent?.name || data.assignedAgent?.name || agent?.name || 'a teammate'}.` : 'Conversation unassigned.')
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to transfer the conversation.'))
    } finally {
      setBusyAction('')
    }
  }

  const changeAssignee = (value) => {
    const assigneeId = value === 'unassigned' ? null : value === 'me' ? user?.id ?? null : value
    transferConversation(selected, assigneeId)
  }

  const addNote = async (event) => {
    event.preventDefault()
    const body = noteDraft.trim()
    if (!body || !selectedId) return
    setSavingNote(true)
    try {
      await api.post(`/api/app/conversations/${selectedId}/notes`, { body })
      setNoteDraft('')
      await loadNotes(selectedId)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to add the note.'))
    } finally {
      setSavingNote(false)
    }
  }

  const confirmDeleteNote = async () => {
    if (!deleteNoteId) return
    setDeletingNote(true)
    try {
      await api.delete(`/api/app/conversations/${selectedId}/notes/${deleteNoteId}`)
      await loadNotes(selectedId)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to delete the note.'))
    } finally {
      setDeletingNote(false)
      setDeleteNoteId(null)
    }
  }

  const confirmDeleteMessage = async () => {
    if (!messageToDelete?.id || !selectedId) return
    setDeletingMessage(true)
    try {
      await api.delete(`/api/app/messages/${messageToDelete.id}`)
      setMessages((items) => items.filter((item) => String(item.id) !== String(messageToDelete.id)))
      setReplyTo((item) => item?.id === messageToDelete.id ? null : item)
      setMessageToDelete(null)
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to delete the message.'))
    } finally {
      setDeletingMessage(false)
    }
  }

  const openDeleteConversation = (conversation = selected) => {
    if (!conversation?.id || !canDelete) return
    setMoreOpen(false)
    setConversationToDelete(conversation)
  }

  const confirmDeleteConversation = async () => {
    const conversationId = conversationToDelete?.id
    if (!conversationId) return
    const wasSelected = String(conversationId) === String(selectedIdRef.current)
    setDeletingConversation(true)
    try {
      await api.delete(`/api/app/conversations/${conversationId}`)
      applyInboxRealtimeEvent(inboxScope, 'conversation.deleted', { conversation_id: conversationId }, user)
      setConversations((items) => items.filter((item) => String(item.id) !== String(conversationId)))
      setConversationToDelete(null)
      if (wasSelected) {
        setLinkedConversation(null)
        setSelectedId('')
        setMessages([])
        setMessageCursor({ next: null, hasMore: false })
        setReplyTo(null)
        setSidePanel('')
        setMobileView('list')
        setParams((current) => {
          const next = new URLSearchParams(current)
          next.delete('conversation')
          next.delete('c')
          return next
        }, { replace: true })
      }
      dispatchInboxChanged({ conversationId })
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to delete the conversation.'))
    } finally {
      setDeletingConversation(false)
    }
  }

  const toggleTag = async (tagId) => {
    if (!selected?.contact?.id) return
    const currentIds = contactTags.map((tag) => Number(tag.id))
    const nextIds = currentIds.includes(Number(tagId))
      ? currentIds.filter((id) => id !== Number(tagId))
      : [...currentIds, Number(tagId)]
    try {
      const { data } = await api.put(`/api/app/conversations/${selected.id}/tags`, { tags: nextIds })
      setConversations((items) => items.map((item) => String(item.id) === String(selectedId)
        ? { ...item, contact: { ...item.contact, tags: data.tags || [] } }
        : item))
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to update contact labels.'))
    }
  }

  const copyPhone = async () => {
    if (!selected?.contact?.phone) return
    try {
      await navigator.clipboard.writeText(selected.contact.phone)
    } catch {
      toast.error('Copy failed. Your browser blocked clipboard access.')
    }
    setMoreOpen(false)
  }

  const refreshConversation = () => {
    setMoreOpen(false)
    loadMessages(selectedId, { background: true })
    loadConversations(1, false, true)
    toast.info('Conversation refreshed.')
  }

  const publishAttempt = (attempt, patch) => {
    const key = attempt.message.idempotency_key
    if (outgoingScopeRef.current !== attempt.scope || outgoingRef.current.get(key) !== attempt) return false
    attempt.message = { ...attempt.message, ...patch }
    const snapshot = { scope: attempt.scope, message: attempt.message, preview: attempt.preview }
    setOutgoing((current) => ({ ...current, [key]: snapshot }))
    return true
  }

  const submitAttempt = async (attempt) => {
    if (attempt.inFlight) return
    const { file, payload, scope } = attempt
    const { conversation_id: conversationId, idempotency_key: key } = attempt.message
    if (!publishAttempt(attempt, { status: file ? 'uploading' : 'sending', upload_progress: null, error_details: null })) return
    attempt.inFlight = true
    const controller = new AbortController()
    attempt.controller = controller

    const reconcile = (saved) => {
      if (!saved?.id || !publishAttempt(attempt, saved)) return
      applyInboxRealtimeEvent(scope, 'message.updated', { message: saved }, user)
      applyMessages(saved)
      const persisted = getInboxMessages(scope, conversationId)?.messages
      if (['sent', 'delivered', 'read'].includes(saved.status)
        && (String(selectedIdRef.current) === String(conversationId)
          || persisted?.some((row) => row.idempotency_key === key))) {
        forgetAttempt(attempt)
      } else if (['sent', 'delivered', 'read'].includes(saved.status) && saved.media_url && attempt.preview) {
        URL.revokeObjectURL(attempt.preview)
        attempt.preview = null
        attempt.file = null
        publishAttempt(attempt, {})
      }
    }

    try {
      let body = { ...payload, idempotency_key: key }
      if (file) {
        body = new FormData()
        Object.entries({ ...payload, idempotency_key: key, file }).forEach(([field, value]) => body.append(field, value))
      }
      const { data } = await api.post('/api/app/conversations/' + conversationId + '/messages', body, {
        signal: controller.signal,
        timeout: file ? 240_000 : 45_000,
        ...(file ? { onUploadProgress: ({ loaded, total }) => {
          if (!attempt.inFlight || attempt.message.status !== 'uploading' || !total) return
          publishAttempt(attempt, loaded >= total
            ? { status: 'sending', upload_progress: null }
            : { upload_progress: loaded / total })
        } } : {}),
      })
      reconcile(data)
      if (['sending', 'pending'].includes(data.status)) {
        publishAttempt(attempt, { status: 'unconfirmed', error_details: data.error_details || 'Waiting for WhatsApp confirmation.' })
      }
    } catch (requestError) {
      const saved = requestError.response?.data?.data
      if (saved?.id) reconcile(saved)
      const uncertain = saved ? ['pending', 'sending'].includes(saved.status)
        : !requestError.response || requestError.response.status >= 500 || requestError.response.status === 409
      const detail = controller.signal.aborted
        ? 'Upload stopped in this browser. WhatsApp delivery is unconfirmed.'
        : uncertain
        ? 'Delivery is unconfirmed. Check or resume the same send safely.'
        : errorMessage(requestError, 'Unable to send message. Please try again.')
      if (publishAttempt(attempt, { status: uncertain ? 'unconfirmed' : 'failed', error_details: detail })) {
        toast.error(detail)
        if (uncertain) void recoverRealtime()
      }
    } finally {
      attempt.inFlight = false
      attempt.controller = null
    }
  }

  const startSend = (conversationId, payload, file, quote) => {
    const key = createIdempotencyKey()
    const message = {
      id: 'tmp-' + key,
      conversation_id: Number(conversationId),
      sender_type: 'agent',
      sender_id: user?.id,
      content_type: payload.content_type,
      content_text: payload.content_text || null,
      filename: file?.name || null,
      media_type: file?.type || null,
      meta: file ? { file_size: file.size } : null,
      created_at: new Date().toISOString(),
      reactions: [],
      idempotency_key: key,
      reply_to_message_id: payload.reply_to_message_id || null,
      reply_to: quote,
    }
    const attempt = { scope: inboxScope, message, file, payload, preview: file ? URL.createObjectURL(file) : null }
    outgoingRef.current.set(key, attempt)
    smoothSendScrollRef.current = true
    scrollToBottomRef.current = true
    applyConversations([{
      id: Number(conversationId),
      last_message_text: messagePreview(message),
      last_message_at: message.created_at,
      last_reply_at: message.created_at,
    }])
    void submitAttempt(attempt)
  }

  const send = (event) => {
    event?.preventDefault()
    const text = draft.trim()
    if ((!text && !selectedFile) || !selectedId || !canSend || !windowOpen) return
    if (Array.from(text).length > (selectedFile ? 1024 : 4096)) {
      toast.error(selectedFile ? 'Attachment captions can contain up to 1024 characters.' : 'Messages can contain up to 4096 characters.')
      return
    }
    const file = selectedFile
    const quote = replyTo
    if (text && file && fileType(file) === 'audio') {
      toast.error('WhatsApp audio does not support captions. Send the text separately.')
      return
    }
    const payload = {
      content_type: file ? fileType(file) : 'text',
      ...(text ? { content_text: text } : {}),
      ...(quote?.id ? { reply_to_message_id: quote.id } : {}),
    }
    changeDraft('')
    setSelectedFile(null)
    setReplyTo(null)
    startSend(selectedId, payload, file, quote)
  }

  const retryMessage = async (message) => {
    const attempt = outgoingRef.current.get(message.idempotency_key)
    if (attempt?.scope === inboxScope) {
      if (attempt.inFlight) return
      if (message.status === 'unconfirmed') {
        await submitAttempt(attempt)
      } else {
        forgetAttempt(attempt)
        startSend(message.conversation_id, attempt.payload, attempt.file, message.reply_to || message.replyTo)
      }
      return
    }
    if (message.status === 'unconfirmed') {
      await recoverRealtime()
      return
    }
    if (message.content_type === 'template') {
      toast.info('Open the template picker to send this template again.')
      return
    }
    if (message.content_type === 'interactive' && message.interactive_payload) {
      await sendInteractive(message.interactive_payload)
      return
    }
    const text = messageText(message)
    const quote = message.reply_to || message.replyTo
    if (['image', 'video', 'audio', 'document'].includes(message.content_type)) {
      toast.info('Select the attachment again to retry this media message.')
      changeDraft(text)
      setReplyTo(quote || null)
      return
    }
    if (!text) return
    startSend(message.conversation_id, {
      content_type: 'text',
      content_text: text,
      ...(message.reply_to_message_id ? { reply_to_message_id: message.reply_to_message_id } : {}),
    }, null, quote)
  }

  const sendRichMessage = async (signature, buildPayload) => {
    if (!selectedId || sending || !canSend) return false
    const conversationId = selectedId
    const attemptSignature = JSON.stringify([conversationId, replyTo?.id, signature])
    if (richSendAttemptRef.current?.signature !== attemptSignature) {
      richSendAttemptRef.current = { signature: attemptSignature, key: createIdempotencyKey() }
    }
    const key = richSendAttemptRef.current.key
    const payload = buildPayload(key, replyTo?.id)
    const optimistic = {
      id: `tmp-${key}`,
      conversation_id: Number(conversationId),
      sender_type: 'agent',
      sender_id: user?.id,
      content_type: payload.content_type || 'interactive',
      content_text: payload.content_text || null,
      template_name: payload.template_name || null,
      interactive_payload: payload.interactive_payload || null,
      status: 'sending',
      created_at: new Date().toISOString(),
      reactions: [],
      idempotency_key: key,
      reply_to_message_id: replyTo?.id || null,
    }
    applyMessages([optimistic], false, true)
    applyConversations([{
      id: Number(conversationId),
      last_message_text: messagePreview(optimistic),
      last_message_at: optimistic.created_at,
      last_reply_at: optimistic.created_at,
    }])
    setSending(true)
    setThreadError('')
    try {
      const { data } = await api.post(`/api/app/conversations/${conversationId}/messages`, payload)
      richSendAttemptRef.current = null
      applyMessages([data], false, true)
      const activityAt = data?.created_at
      applyConversations([{ id: Number(conversationId), last_message_text: messagePreview(data), last_message_at: activityAt, last_reply_at: activityAt }])
      if (selectedIdRef.current === conversationId) setReplyTo(null)
      if (data?.status !== 'failed') toast.success('Message sent successfully.')
      return true
    } catch (requestError) {
      const failed = requestError.response?.data?.data
      if (failed?.id) applyMessages([failed])
      else failOptimisticMessage(optimistic.id)
      if (failed?.status === 'failed') richSendAttemptRef.current = null
      toast.error(errorMessage(requestError, 'Unable to send message. Please try again.'))
      return false
    } finally {
      setSending(false)
    }
  }

  const sendInteractive = (payload) => sendRichMessage(payload, (key, replyToId) => ({
    content_type: 'interactive',
    content_text: interactiveText(payload),
    interactive_payload: payload,
    reply_to_message_id: replyToId,
    idempotency_key: key,
  }))

  const sendTemplate = (template, values) => sendRichMessage([
    template.id, values.body, values.headerText, values.buttonParams, values.headerFile?.name, values.headerFile?.lastModified,
  ], (key, replyToId) => templateMessagePayload(template, values, key, replyToId))

  const reactToMessage = async (message, emoji) => {
    if (reactingId != null || !canSend) return
    const businessReaction = message.reactions?.find((reaction) => reaction.actor_type === 'agent')
    setReactingId(message.id)
    try {
      const { data } = await api.post('/api/app/messages/' + message.id + '/react', {
        emoji: businessReaction?.emoji === emoji ? '' : emoji,
      })
      if (String(message.conversation_id) === selectedIdRef.current) {
        setMessages((items) => items.map((item) => item.id === message.id ? { ...item, reactions: data.reactions } : item))
      }
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to save reaction.'))
    } finally {
      setReactingId(null)
    }
  }

  const openMediaViewer = (index) => setMediaViewer(mediaItems[index]?.id || null)
  const mediaViewerIndex = mediaViewer ? mediaItems.findIndex(({ id }) => id === mediaViewer) : -1

  const unreadSeparatorIndex = useMemo(() => {
    const unread = Number(selected?.unread_count || 0)
    if (!unread || messageCursor.hasMore || !visibleMessages.length) return -1
    let seen = 0
    for (let index = visibleMessages.length - 1; index >= 0; index -= 1) {
      if (isIncoming(visibleMessages[index])) {
        seen += 1
        if (seen === unread) return index
      }
    }
    return -1
  }, [selected?.unread_count, messageCursor.hasMore, visibleMessages])

  const selectedName = selected?.contact?.name || selected?.contact?.phone || 'Conversation'
  const selectedTagIds = contactTags.map((tag) => Number(tag.id))

  const activePanel = sidePanel || 'info'
  const assigneeSelect = selected && canAssign && (
    <select
      aria-label="Assigned to"
      className="select select-sm"
      value={selected.assignedAgent?.id ? String(selected.assignedAgent.id) : 'unassigned'}
      disabled={busyAction === 'assignee'}
      onChange={(event) => { changeAssignee(event.target.value); setMoreOpen(false) }}
    >
      <option value="unassigned">Unassigned</option>
      <option value="me">Me</option>
      {agents.map((agent) => <option key={agent.id} value={agent.id} disabled={Boolean(agent.unavailable_reason)}>{agent.name} · {agent.unavailable_reason || presenceStatus(presence[agent.id])}</option>)}
      {selected.assignedAgent && !agents.some((agent) => String(agent.id) === String(selected.assignedAgent.id)) && (
        <option value={selected.assignedAgent.id}>{selected.assignedAgent.name}</option>
      )}
    </select>
  )
  const activity = [
    { label: 'Conversation started', at: selected?.created_at },
    { label: 'Customer message received', at: selected?.last_inbound_at },
    { label: 'Last reply sent', at: selected?.last_reply_at },
  ].filter(({ at }) => at).sort((a, b) => new Date(b.at) - new Date(a.at))
  const noteCards = notesLoading ? (
    <div className="loading-state loading-state--emerald loading-state--compact" role="status" aria-label="Loading conversation notes">
      <span className="loading-state__ring"><Icon name="note" /></span>
      <span className="loading-state__title">Loading Notes</span>
    </div>
  ) : notes.slice(0, activePanel === 'info' ? 2 : notes.length).map((note) => (
    <article className="note-item" key={note.id}>
      <Icon name="note" size={16} />
      <div>
        <div className="note-body">{note.body ?? note.note ?? note.content ?? ''}</div>
        <div className="note-meta">{formatInboxDate(note.created_at)} · {note.user?.name || note.author?.name || 'Team'}</div>
      </div>
      {canDelete && (user?.id === note.user_id || user?.role === 'owner') && <button type="button" className="icon-button is-danger" onClick={() => setDeleteNoteId(note.id)} aria-label="Delete note" title="Delete note"><Icon name="trash" size={14} /></button>}
    </article>
  ))

  return (
    <div className={`chats-shell inbox-workspace${selected ? ' has-contact' : ''}${mobileView === 'thread' ? ' is-thread' : ''}`}>
      <ConversationList
        total={Math.max(pagination.total, conversations.length)}
        conversations={inboxConversations}
        agents={agents}
        selectedId={selectedId}
        listScrollTop={listScrollTop}
        onListScroll={(scrollTop) => updateInboxUi(inboxScope, { listScrollTop: scrollTop })}
        loading={loadingList}
        loadingMore={loadingMore}
        hasMore={pagination.currentPage < pagination.lastPage}
        error={listError}
        filters={{ query, status: statusFilter, assignee: assigneeFilter }}
        onFilterChange={changeFilter}
        onSelect={openConversation}
        onLoadMore={() => loadConversations(pagination.currentPage + 1, true)}
        onRetry={() => loadConversations()}
        showAssignees={showAssignees}
        canDeleteConversations={canDelete}
        onDeleteConversation={openDeleteConversation}
        onTransferConversation={canAssign ? transferConversation : undefined}
      />

      <section className="chat-thread" aria-label="Conversation">
        {selected ? (
          <>
            <header className={`thread-head${threadSearchOpen ? ' is-search-open' : ''}`}>
              <button type="button" className="icon-button thread-back" onClick={backToList} aria-label="Back to conversations" title="Back to conversations"><Icon name="back" size={20} /></button>
              <ChatAvatar contact={selected.contact} name={selectedName} channel={hasWhatsApp(selected)} />
              <div className="thread-head-info">
                <div className="thread-title">{selectedName}</div>
                <div className="thread-subtitle">
                  {selected.contact?.phone || 'No phone number'}
                  {showAssignees && selected.assignedAgent && presence[selected.assignedAgent.id] && <span className="inbox-presence" title={selected.assignedAgent.name}><PresenceDot member={presence[selected.assignedAgent.id]} />Agent {presenceStatus(presence[selected.assignedAgent.id])}</span>}
                </div>
              </div>
              <div className="inbox-thread-actions">
                {canUpdate && <button type="button" className="icon-button" aria-label="Manage tags" title="Manage tags" onClick={() => { setSidePanel('info'); setTagPickerOpen(true) }}><Icon name="tag" size={17} /></button>}
                {canAssign && <button type="button" className="icon-button" aria-label="Assign conversation" title="Assign conversation" onClick={() => { setMoreOpen(true); requestAnimationFrame(() => threadMoreRef.current?.querySelector('[aria-label="Assigned to"]')?.focus()) }}><UserRoundPlus size={17} strokeWidth={1.8} aria-hidden="true" /></button>}
                {canUpdate && <button type="button" className="icon-button" aria-label="Change conversation status" title="Change conversation status" onClick={() => { setMoreOpen(true); requestAnimationFrame(() => threadMoreRef.current?.querySelector('[aria-label="Conversation status"]')?.focus()) }}><Icon name="checkCircle" size={17} /></button>}
              </div>
              <div className="thread-search search-wrap">
                <Icon name="search" size={14} />
                <input
                  className="input search-input"
                  type="search"
                  aria-label="Search in conversation"
                  placeholder="Search messages"
                  value={messageSearch}
                  onChange={(event) => setMessageSearch(event.target.value)}
                />
              </div>
              <div className="thread-more" ref={threadMoreRef}>
                <button type="button" className="icon-button" onClick={() => setMoreOpen((value) => !value)} aria-label="More actions" title="More actions" aria-expanded={moreOpen}><Icon name="moreVertical" size={20} /></button>
                {moreOpen && (
                  <div className="thread-more-menu">
                    <button type="button" onClick={() => { setThreadSearchOpen((value) => !value); setMoreOpen(false) }}><Icon name="search" size={14} /> Search in chat</button>
                    <button type="button" onClick={() => { setSidePanel('info'); setMoreOpen(false) }}><Icon name="contacts" size={14} /> Contact info</button>
                    <button type="button" onClick={() => { setSidePanel('notes'); setMoreOpen(false) }}><Icon name="note" size={14} /> Notes{Number(selected.notes_count || 0) > 0 ? ` (${selected.notes_count})` : ''}</button>
                    {canUpdate && <label className="thread-menu-field">
                      <span>Status</span>
                      <select
                        className="select select-sm"
                        aria-label="Conversation status"
                        value={selected.status || 'open'}
                        disabled={busyAction === 'status'}
                        onChange={(event) => { changeStatus(event.target.value); setMoreOpen(false) }}
                      >
                        <option value="open">Open</option>
                        <option value="pending">Pending</option>
                        <option value="closed">Closed</option>
                      </select>
                    </label>}
                    {canAssign && <label className="thread-menu-field">
                      <span>Transfer to</span>
                      {assigneeSelect}
                    </label>}
                    <button type="button" onClick={copyPhone}><Icon name="copy" size={14} /> Copy phone number</button>
                    <button type="button" onClick={refreshConversation}><Icon name="sync" size={14} /> Refresh conversation</button>
                    {canDelete && <button type="button" onClick={() => openDeleteConversation(selected)}><Icon name="trash" size={14} /> Delete chat from CRM</button>}
                  </div>
                )}
              </div>
            </header>

            <AiThreadBanner conversation={selected} readOnly={!canManageAi} onChange={(data) => {
              setConversations((items) => items.map((item) => item.id === data.id ? { ...item, ...data } : item))
            }} />

            <div
              className="thread-scroll"
              ref={threadRef}
              onScroll={(event) => {
                if (!selectedId) return
                const node = event.currentTarget
                const movingUp = node.scrollTop < previousThreadScrollTopRef.current
                previousThreadScrollTopRef.current = node.scrollTop
                const nearBottom = node.scrollHeight - node.scrollTop - node.clientHeight < 120
                nearBottomRef.current = nearBottom
                setShowScrollToBottom(!nearBottom)
                if (nearBottom) setNewMessagesAvailable(false)
                updateInboxUi(inboxScope, {
                  threadScrollTops: {
                    ...getInboxSnapshot(inboxScope)?.ui.threadScrollTops,
                    [String(selectedId)]: node.scrollTop,
                  },
                })
                if (movingUp && node.scrollTop < 80 && messageCursor.hasMore && !loadingOlderRef.current) {
                  void loadOlderMessages()
                }
              }}
            >
              {messageCursor.hasMore && (
                <button type="button" className="button button-sm button-secondary message-load-older" onClick={loadOlderMessages} disabled={loadingOlder}>
                  {loadingOlder ? 'Loading older messages...' : 'Load older messages'}
                </button>
              )}
              {loadingMessages && (
                <div className="thread-loading" role="status" aria-label="Loading messages">
                  <span className="loading-state__ring" aria-hidden="true" />
                  <span className="loading-state__title">Loading messages</span>
                </div>
              )}
              {threadError && <div className="alert alert-error alert-inline thread-error"><span>{threadError}</span><button type="button" className="button button-sm button-secondary" onClick={() => loadMessages(selectedId)}>Retry</button></div>}
              {!loadingMessages && !threadError && !visibleMessages.length && <div className="thread-empty"><Icon name="chat" size={28} /><span>{debouncedMessageSearch ? 'No messages match this search.' : 'No messages yet.'}</span></div>}
              {visibleMessages.map((message, index) => {
                const incoming = isIncoming(message)
                const currentDate = messageDate(message)
                const previousDate = messageDate(visibleMessages[index - 1])
                const previous = visibleMessages[index - 1]
                const grouped = previous && currentDate === messageDate(previous) && isIncoming(previous) === incoming
                  && Math.abs(new Date(message.provider_timestamp || message.created_at).getTime() - new Date(previous.provider_timestamp || previous.created_at).getTime()) < 5 * 60 * 1000
                return (
                  <Fragment key={message.idempotency_key || message.id || index}>
                    {currentDate && currentDate !== previousDate && <div className="message-date">{currentDate === new Date().toDateString() ? 'Today' : formatDate(message.provider_timestamp || message.created_at)}</div>}
                    {unreadSeparatorIndex === index && <div className="unread-separator"><span>New messages</span></div>}
                    {replyTo?.id === message.id && <div className="reply-banner"><span>Replying to {incoming ? 'contact' : 'you'}</span><button type="button" className="icon-button" onClick={() => setReplyTo(null)} aria-label="Cancel reply" title="Cancel reply"><Icon name="close" size={14} /></button></div>}
                    <MessageBubble
                      message={message}
                      incoming={incoming}
                      mediaItems={mediaItems}
                      onOpenMedia={openMediaViewer}
                      onReply={canSend && !String(message.id).startsWith('tmp-') ? setReplyTo : undefined}
                      onRetry={canSend ? retryMessage : undefined}
                      onCancelUpload={message.status === 'uploading' && canSend
                        ? () => outgoingRef.current.get(message.idempotency_key)?.controller?.abort()
                        : undefined}
                      onReact={canSend && reactingId == null && message.message_id ? reactToMessage : undefined}
                      onDelete={canDelete && !String(message.id).startsWith('tmp-') ? setMessageToDelete : undefined}
                      reactions={message.reactions}
                      grouped={grouped}
                    />
                  </Fragment>
                )
              })}
            </div>
            {showScrollToBottom && (
              <button type="button" className="scroll-to-latest" onClick={scrollToLatest}>
                <ArrowDown size={16} aria-hidden="true" />
                {newMessagesAvailable ? 'New messages' : 'Scroll to latest'}
              </button>
            )}

            {typists.length > 0 && <ChatActivity>{typists.length === 1 ? `${typists[0]} is typing` : `${typists.length} teammates are typing`}</ChatActivity>}
            {thinking && <ChatActivity ai>AI assistant is thinking</ChatActivity>}
            {replyTo && <div className="reply-context"><Icon name="reply" size={14} /><span>{messageText(replyTo) || 'Attachment'}</span><button type="button" className="icon-button" onClick={() => setReplyTo(null)} aria-label="Cancel reply" title="Cancel reply"><Icon name="close" size={14} /></button></div>}
            {canSend && <ChatComposer
              draft={draft}
              onDraftChange={changeDraft}
              onTyping={notifyTyping}
              onSend={send}
              sending={sending}
              file={selectedFile}
              onFileSelect={setSelectedFile}
              onFileRemove={() => setSelectedFile(null)}
              quickReplies={quickReplies}
              conversationId={selectedId}
              windowOpen={windowOpen}
              onSendInteractive={sendInteractive}
              onSendTemplate={sendTemplate}
            />}
          </>
        ) : (
          <div className="thread-empty-state">
            <span className="thread-empty-icon"><Icon name="chat" size={34} /></span>
            <div className="thread-empty-copy">
              <h2>WhatsApp CRM</h2>
              <p>Select a conversation to view its messages.</p>
            </div>
            <div className="thread-empty-actions">
              {canUseTemplates && <Link className="thread-empty-action" href="/templates"><Icon name="template" size={15} /> Templates</Link>}
              {canUseContacts && <Link className="thread-empty-action" href="/contacts"><Icon name="plus" size={15} /> Add contact</Link>}
              {canUseBroadcasts && <Link className="thread-empty-action" href="/broadcasts/new"><Icon name="radio" size={15} /> Broadcast</Link>}
            </div>
          </div>
        )}
      </section>

      {selected && (
        <aside className={`thread-side-panel${sidePanel ? ' is-open' : ''}`} aria-label="Conversation details">
          <div className="side-panel-tabs" role="group" aria-label="Conversation details sections">
            {[['info', 'user', 'Contact Details'], ['notes', 'note', 'Notes'], ['activity', 'clock', 'Activity']].map(([tab, icon, label]) => (
              <button key={tab} type="button" className={activePanel === tab ? 'is-active' : ''} aria-pressed={activePanel === tab} onClick={() => setSidePanel(tab)}><Icon name={icon} size={16} /> {label}</button>
            ))}
            <button type="button" className="icon-button inbox-panel-close" onClick={() => setSidePanel('')} aria-label="Close details" title="Close details"><Icon name="close" size={16} /></button>
          </div>
          <div className="side-panel-body">
            {activePanel === 'info' && (
              <>
                <div className="contact-detail-card">
                  <ChatAvatar contact={selected.contact} name={selectedName} className="avatar-lg" channel={hasWhatsApp(selected)} />
                  <div>
                    <strong>{selectedName}</strong>
                    <div className="inbox-contact-phone">{selected.contact?.phone || 'No phone number'}{selected.contact?.phone && <button type="button" className="icon-button" aria-label="Copy phone number" title="Copy phone number" onClick={copyPhone}><Icon name="copy" size={14} /></button>}</div>
                  </div>
                  <details className="inbox-list-filters inbox-contact-menu">
                    <summary className="icon-button" aria-label="Contact actions" title="Contact actions"><Icon name="moreVertical" size={17} /></summary>
                    <div className="inbox-filter-menu" onClick={(event) => { if (event.target.closest('button')) event.currentTarget.parentElement.open = false }}>
                      <button type="button" className="button button-sm button-secondary" onClick={refreshConversation}><Icon name="refresh" size={15} /> Refresh conversation</button>
                      <button type="button" className="button button-sm button-secondary" onClick={() => setSidePanel('notes')}><Icon name="note" size={15} /> View all notes</button>
                    </div>
                  </details>
                </div>
                <dl className="contact-detail-list">
                  <div><dt><Icon name="user" size={15} /> Status</dt><dd><span className={`conversation-status status-${selected.status || 'open'}`}>{selected.status || 'open'}</span></dd></div>
                  {showAssignees && <div><dt><Icon name="users" size={15} /> Assigned to</dt><dd>{canAssign ? assigneeSelect : selected.assignedAgent?.name || 'Unassigned'}</dd></div>}
                  {hasWhatsApp(selected) && <div><dt><Icon name="whatsapp" size={15} /> Source</dt><dd>WhatsApp</dd></div>}
                  {selected.contact?.created_at && <div><dt><Icon name="clock" size={15} /> Created</dt><dd>{formatInboxDate(selected.contact.created_at)}</dd></div>}
                </dl>
                <section className="inbox-detail-section">
                  <h3><Icon name="tag" size={17} /> Tags</h3>
                  <div className="tag-picker">
                    {selectedTagIds.map((id) => {
                      const tag = tags.find((item) => Number(item.id) === id) || selected.contact?.tags?.find((item) => Number(item.id) === id)
                      if (!tag) return null
                      if (!canUpdate) return <span key={id} className="tag-chip">{tag.name}</span>
                      return <button type="button" key={id} className="tag-chip is-selected" style={{ '--tag-color': tag.color || '#3177ba' }} onClick={() => toggleTag(id)} aria-label={`Remove tag ${tag.name}`}>{tag.name} <Icon name="close" size={12} /></button>
                    })}
                    {canUpdate && <button type="button" className="button button-sm button-secondary" aria-expanded={tagPickerOpen} onClick={() => setTagPickerOpen((open) => !open)}><Icon name="plus" size={14} /> Add Tag</button>}
                  </div>
                  {canUpdate && tagPickerOpen && <div className="tag-picker inbox-tag-options">
                    {tags.filter((tag) => !selectedTagIds.includes(Number(tag.id))).map((tag) => <button type="button" key={tag.id} className="button button-sm button-secondary" onClick={() => { toggleTag(tag.id); setTagPickerOpen(false) }}>{tag.name}</button>)}
                    {tags.every((tag) => selectedTagIds.includes(Number(tag.id))) && <span className="muted">No available tags.</span>}
                  </div>}
                </section>
              </>
            )}
            {activePanel !== 'activity' && (
              <section className="inbox-detail-section">
                <div className="inbox-section-head">
                  <h3><Icon name="note" size={17} /> Notes</h3>
                  {canAddNote && <button type="button" className="button button-sm button-secondary" aria-expanded={noteEditorOpen} onClick={() => setNoteEditorOpen((open) => !open)}><Icon name="plus" size={14} /> Add Note</button>}
                </div>
                {noteCards}
                {!notesLoading && !notes.length && <p className="muted">No notes yet.</p>}
                {noteEditorOpen && canAddNote && <form className="notes-compose" onSubmit={addNote}>
                  <textarea className="textarea" rows="2" aria-label="New note" placeholder="Write a note…" value={noteDraft} onChange={(event) => setNoteDraft(event.target.value)} />
                  <button type="submit" className="button button-sm button-primary" disabled={savingNote || !noteDraft.trim()}>{savingNote ? 'Adding…' : 'Save note'}</button>
                </form>}
              </section>
            )}
            {activePanel !== 'notes' && (
              <section className="inbox-detail-section">
                <h3><Icon name="clock" size={17} /> Recent Activity</h3>
                {activity.length ? <ol className="inbox-timeline">{activity.map(({ label, at }) => <li key={label}><strong>{label}</strong><time dateTime={at}>{formatInboxDate(at)}</time></li>)}</ol> : <p className="muted">No activity available.</p>}
              </section>
            )}
          </div>
        </aside>
      )}

      {mediaViewerIndex >= 0 && (
        <MediaViewer
          items={mediaItems}
          index={mediaViewerIndex}
          onIndexChange={openMediaViewer}
          onClose={() => setMediaViewer(null)}
        />
      )}
      <ConfirmDialog
        open={Boolean(deleteNoteId)}
        title="Delete this note?"
        message="This note will be removed from the conversation. This action cannot be undone."
        confirmLabel="Delete note"
        busy={deletingNote}
        onConfirm={confirmDeleteNote}
        onCancel={() => setDeleteNoteId(null)}
      />
      <ConfirmDialog
        open={Boolean(messageToDelete)}
        title="Delete this message from Ping?"
        message="This permanently removes the message from this CRM only. It will remain in WhatsApp."
        confirmLabel="Delete message"
        busy={deletingMessage}
        onConfirm={confirmDeleteMessage}
        onCancel={() => setMessageToDelete(null)}
      />
      <ConfirmDialog
        open={Boolean(conversationToDelete)}
        title="Delete this chat from Ping?"
        message="This permanently removes the conversation, its CRM messages, notes, and mirrored media. The contact remains, and nothing is deleted from WhatsApp."
        confirmLabel="Delete chat"
        busy={deletingConversation}
        onConfirm={confirmDeleteConversation}
        onCancel={() => setConversationToDelete(null)}
      />
    </div>
  )
}
