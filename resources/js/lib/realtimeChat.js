import { hasReadOnlyInbox } from './moduleAccess.js'
const waitingFilters = ['waiting', 'expiring']

function normalizeList(value) {
  return Array.isArray(value) ? value.filter(Boolean) : value ? [value] : []
}

function sameValue(left, right) {
  return JSON.stringify(left) === JSON.stringify(right)
}

function messageKeys(message) {
  const keys = []
  if (message?.idempotency_key) keys.push(`key:${message.idempotency_key}`)
  if (message?.message_id) keys.push(`wamid:${message.message_id}`)
  if (message?.id !== undefined && message?.id !== null && !String(message.id).startsWith('tmp-')) {
    keys.push(`id:${String(message.id)}`)
  }
  return keys.length ? keys : [`anon:${messageTime(message)}|${message?.content_text || ''}`]
}

function messageTime(message) {
  const value = Date.parse(message?.provider_timestamp || message?.created_at || '')
  return Number.isNaN(value) ? 0 : value
}

function numericId(value) {
  const id = Number(value)
  return Number.isFinite(id) ? id : Number.MAX_SAFE_INTEGER
}

export function sortMessages(messages) {
  return [...messages].sort((left, right) => (
    numericId(left.id) - numericId(right.id) || messageTime(left) - messageTime(right)
  ))
}

export function sortConversations(conversations, filter = 'all') {
  const waiting = waitingFilters.includes(filter)

  return [...conversations].sort((left, right) => {
    if (waiting) {
      const leftInbound = Date.parse(left.last_inbound_at || '') || 0
      const rightInbound = Date.parse(right.last_inbound_at || '') || 0
      if (leftInbound !== rightInbound) return leftInbound - rightInbound
    } else {
      const leftActivity = Date.parse(left.last_message_at || '') || 0
      const rightActivity = Date.parse(right.last_message_at || '') || 0
      if (leftActivity !== rightActivity) return rightActivity - leftActivity
    }

    if (!waiting) return numericId(right.id) - numericId(left.id)
    const leftUpdated = Date.parse(left.updated_at || '') || 0
    const rightUpdated = Date.parse(right.updated_at || '') || 0
    if (leftUpdated !== rightUpdated) return rightUpdated - leftUpdated

    return numericId(right.id) - numericId(left.id)
  })
}

function mergeMessage(previous, row) {
  if (previous.updated_at && row.updated_at && Date.parse(previous.updated_at) > Date.parse(row.updated_at)) return previous
  const merged = { ...previous, ...row }
  const statusOrder = { uploading: 0, sending: 0, queued: 0, pending: 1, unconfirmed: 1, accepted: 2, sent: 2, failed: 3, delivered: 4, read: 5 }
  if (statusOrder[previous.status] > statusOrder[row.status]
    && !(previous.status === 'unconfirmed' && row.status === 'queued' && Number(row.id) > 0)) {
    for (const field of ['status', 'provider_timestamp', 'error_code', 'error_title', 'error_details']) {
      merged[field] = previous[field]
    }
  }
  return merged
}

export function mergeMessageList(current, incoming) {
  const rows = normalizeList(incoming)
  if (!rows.length) return current

  const byKey = new Map()
  const unique = new Set()
  const register = (message) => {
    unique.add(message)
    messageKeys(message).forEach((key) => byKey.set(key, message))
  }

  current.forEach(register)
  let changed = false

  rows.forEach((row) => {
    const matches = [...new Set(messageKeys(row).map((key) => byKey.get(key)).filter(Boolean))]
    let merged = row
    matches.forEach((message) => { merged = mergeMessage(message, merged) })
    matches.forEach((message) => unique.delete(message))
    if (!matches.length || matches.some((message) => !sameValue(message, merged))) changed = true
    register(merged)
  })

  return changed ? sortMessages([...unique]) : current
}

export function mergeConversations(current, incoming, filter = 'all') {
  const rows = normalizeList(incoming)
  if (!rows.length) return current

  const byId = new Map(current.map((conversation) => [String(conversation.id), conversation]))
  let changed = false

  rows.forEach((row) => {
    if (!row?.id) return
    const id = String(row.id)
    const previous = byId.get(id)
    const contact = row.contact && previous?.contact
      ? { ...previous.contact, ...row.contact }
      : row.contact || previous?.contact
    const merged = previous ? { ...previous, ...row, contact } : row
    if (!previous || !sameValue(previous, merged)) changed = true
    byId.set(id, merged)
  })

  return changed ? sortConversations([...byId.values()], filter) : current
}

export function reconcileConversationList(rows, updates, filters) {
  if (!updates.size) return rows
  const { status, assignee, query, userId } = filters
  const surviving = rows.filter((row) => updates.get(String(row.id)) !== null)
  const previous = new Map(surviving.map((row) => [String(row.id), row]))
  const changed = [...updates.values()].filter(Boolean)
    .map((row) => ({ ...previous.get(String(row.id)), ...row }))
  const visible = changed.filter((row) => conversationMatchesFilters(row, status, assignee, query, userId))
  const visibleIds = new Set(visible.map((row) => String(row.id)))
  const matching = surviving.filter((row) => !updates.has(String(row.id)) || visibleIds.has(String(row.id)))
  if (matching.length === rows.length && visible.every((row) => sameValue(previous.get(String(row.id)), row))) return rows

  return mergeConversations(matching, visible, status)
}

export function removeMessages(current, ids) {
  const removed = new Set(normalizeList(ids).map((id) => String(id)))
  if (!removed.size) return current
  const next = current.filter((message) => (
    !removed.has(String(message.id))
    && !messageKeys(message).some((key) => removed.has(key.slice(key.indexOf(':') + 1)))
  ))
  return next.length === current.length ? current : next
}

export function removeConversations(current, ids) {
  const removed = new Set(normalizeList(ids).map((id) => String(id)))
  if (!removed.size) return current
  const next = current.filter((conversation) => !removed.has(String(conversation.id)))
  return next.length === current.length ? current : next
}

export function conversationMatchesFilters(conversation, status = 'all', assignee = 'all', search = '', currentUserId = null) {
  if (!conversation?.id) return false
  if ((Number(conversation.inbox_kind) === 2) !== (status === 'templates')) return false

  const query = String(search || '').trim().toLowerCase()
  if (query) {
    const contact = conversation.contact || {}
    const haystack = [contact.name, contact.phone, contact.phone_normalized]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()
    if (!haystack.includes(query)) return false
  }

  if (status === 'unread' && !(Number(conversation.unread_count) > 0)) return false
  if (status === 'unassigned' && (conversation.status !== 'open' || conversation.assigned_agent_id)) return false
  if (['open', 'pending', 'closed'].includes(status) && conversation.status !== status) return false

  if (status === 'waiting' || status === 'expiring') {
    const lastInbound = Date.parse(conversation.last_inbound_at || '')
    const lastReply = Date.parse(conversation.last_reply_at || '')
    const waiting = ['open', 'pending'].includes(conversation.status)
      && Number.isFinite(lastInbound)
      && (!Number.isFinite(lastReply) || lastReply < lastInbound)
    if (!waiting) return false

    if (status === 'expiring') {
      const now = Date.now()
      const oldest = now - 24 * 60 * 60 * 1000
      const newest = now - 22 * 60 * 60 * 1000
      if (lastInbound < oldest || lastInbound > newest) return false
    }
  }

  if (assignee === 'me') {
    if (!currentUserId || String(conversation.assigned_agent_id) !== String(currentUserId)) return false
  } else if (assignee === 'unassigned') {
    if (conversation.assigned_agent_id) return false
  } else if (assignee !== 'all' && String(conversation.assigned_agent_id) !== String(assignee)) {
    return false
  }

  return true
}

export function conversationVisibleToUser(conversation, user) {
  if (!conversation?.id || !user?.id) return false
  if (conversation.owner_id != null && user.account_owner_id != null
    && String(conversation.owner_id) !== String(user.account_owner_id)) return false
  if (user.is_owner ?? user.role === 'owner') return true
  if (Number(conversation.inbox_kind) === 2) return false
  if (hasReadOnlyInbox(user)) return true

  const hasAssigneeId = Object.prototype.hasOwnProperty.call(conversation, 'assigned_agent_id')
  const assigneeId = hasAssigneeId ? conversation.assigned_agent_id : conversation.assignedAgent?.id ?? null
  return assigneeId !== null && String(assigneeId) === String(user.id)
}

export function messagePreview(message) {
  const value = message?.content_text
    || message?.template?.body_text
    || message?.template_name
    || message?.filename
    || message?.content_type
    || 'Message'
  return String(value).slice(0, 500)
}

const MAX_CACHED_CONVERSATIONS = 150
const MAX_CACHED_MESSAGE_THREADS = 40
const MAX_CACHED_MESSAGES_PER_THREAD = 200
const MAX_CACHED_THREAD_UI_ITEMS = 40
const inboxSnapshots = new Map()

function limitObjectEntries(value) {
  const entries = Object.entries(value || {})
  return Object.fromEntries(entries.slice(-MAX_CACHED_THREAD_UI_ITEMS))
}

function createInboxSnapshot() {
  return {
    conversationList: null,
    conversationLists: new Map(),
    messages: new Map(),
    options: {},
    ui: {
      selectedId: '',
      mobileView: 'list',
      query: '',
      statusFilter: 'all',
      assigneeFilter: 'all',
      messageSearch: '',
      drafts: {},
      listScrollTop: 0,
      threadScrollTops: {},
    },
    realtimeSince: null,
  }
}

function inboxSnapshot(scope, create = false) {
  if (scope == null) return null
  const key = String(scope)
  let snapshot = inboxSnapshots.get(key)
  if (!snapshot && create) {
    snapshot = createInboxSnapshot()
    inboxSnapshots.set(key, snapshot)
    while (inboxSnapshots.size > 2) inboxSnapshots.delete(inboxSnapshots.keys().next().value)
  }
  if (snapshot) {
    inboxSnapshots.delete(key)
    inboxSnapshots.set(key, snapshot)
  }
  return snapshot || null
}

export function getInboxSnapshot(scope) {
  return inboxSnapshot(scope)
}

export function getInboxConversationList(scope, key) {
  return inboxSnapshot(scope)?.conversationLists.get(key)
}

export function setInboxListScroll(scope, key, scrollTop) {
  const entry = getInboxConversationList(scope, key)
  if (entry) entry.scrollTop = scrollTop
}

export function clearInboxCache() {
  inboxSnapshots.clear()
}

export function isInboxCacheFresh(entry, maxAge) {
  return Boolean(entry?.updatedAt && Date.now() - entry.updatedAt < maxAge)
}

export function updateInboxUi(scope, patch) {
  const snapshot = inboxSnapshot(scope, true)
  if (!snapshot) return
  snapshot.ui = { ...snapshot.ui, ...patch }
  if (patch.drafts) snapshot.ui.drafts = limitObjectEntries(snapshot.ui.drafts)
  if (patch.threadScrollTops) snapshot.ui.threadScrollTops = limitObjectEntries(snapshot.ui.threadScrollTops)
}

export function updateInboxDraft(scope, conversationId, draft) {
  const snapshot = inboxSnapshot(scope, true)
  if (!snapshot || conversationId == null) return
  snapshot.ui = {
    ...snapshot.ui,
    drafts: limitObjectEntries({ ...snapshot.ui.drafts, [String(conversationId)]: draft }),
  }
}

export function setInboxOptions(scope, options, updatedAt = Date.now()) {
  const snapshot = inboxSnapshot(scope, true)
  if (snapshot) snapshot.options = { ...snapshot.options, ...options, updatedAt }
}

export function setInboxConversationList(scope, { key, rows, pagination, filters, updatedAt = Date.now() }) {
  const snapshot = inboxSnapshot(scope, true)
  if (!snapshot) return
  if (rows.length > MAX_CACHED_CONVERSATIONS) {
    snapshot.conversationLists.delete(key)
    if (snapshot.conversationList?.key === key) snapshot.conversationList = null
    return
  }
  snapshot.conversationList = {
    key,
    scrollTop: snapshot.conversationLists.get(key)?.scrollTop || 0,
    rows: sortConversations(normalizeList(rows).slice(0, MAX_CACHED_CONVERSATIONS), filters?.status)
      .slice(0, MAX_CACHED_CONVERSATIONS),
    pagination,
    filters,
    updatedAt,
  }
  snapshot.conversationLists.delete(key)
  snapshot.conversationLists.set(key, snapshot.conversationList)
  while (snapshot.conversationLists.size > 8) {
    snapshot.conversationLists.delete(snapshot.conversationLists.keys().next().value)
  }
}

export function getInboxMessages(scope, conversationId) {
  const snapshot = inboxSnapshot(scope)
  const key = String(conversationId ?? '')
  const entry = snapshot?.messages.get(key)
  if (!entry) return null
  snapshot.messages.delete(key)
  snapshot.messages.set(key, entry)
  return entry
}

export function forgetInboxMessages(scope, conversationId) {
  inboxSnapshot(scope)?.messages.delete(String(conversationId))
}

export function setInboxMessages(scope, conversationId, { messages, cursor, search = '', syncedThrough, verified = false }) {
  if (search || conversationId == null) return
  const snapshot = inboxSnapshot(scope, true)
  if (!snapshot) return
  const key = String(conversationId)
  const previous = snapshot.messages.get(key)
  const deleted = previous?.deleted ?? []
  const ordered = sortMessages(removeMessages(normalizeList(messages), deleted))
  const rows = ordered.slice(-MAX_CACHED_MESSAGES_PER_THREAD)
  if (ordered.length > rows.length && Number(rows[0]?.id) > 0) {
    const next = btoa(JSON.stringify({ id: rows[0].id, _pointsToNextItems: true }))
      .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
    cursor = { next, hasMore: true }
  }
  snapshot.messages.delete(key)
  snapshot.messages.set(key, {
    messages: rows,
    cursor,
    deleted,
    syncedThrough: syncedThrough ?? previous?.syncedThrough ?? null,
    updatedAt: verified ? Date.now() : previous?.updatedAt ?? 0,
  })
  while (snapshot.messages.size > MAX_CACHED_MESSAGE_THREADS) {
    snapshot.messages.delete(snapshot.messages.keys().next().value)
  }
}

function updateInboxConversation(scope, row, user, deleted = false) {
  const snapshot = inboxSnapshot(scope)
  const list = snapshot?.conversationList
  if (!snapshot || !row?.id) return
  const previous = list?.rows.find((conversation) => String(conversation.id) === String(row.id))
  const merged = previous
    ? { ...previous, ...row, contact: row.contact ? { ...previous.contact, ...row.contact } : previous.contact }
    : row
  const hasAssignment = Object.prototype.hasOwnProperty.call(merged, 'assigned_agent_id')
    || merged.assignedAgent?.id != null
  if (!(user?.is_owner ?? user?.role === 'owner') && !hasReadOnlyInbox(user) && !hasAssignment && !previous) return
  const visibleToUser = conversationVisibleToUser(merged, user)
  if (deleted || !visibleToUser) {
    snapshot.messages.delete(String(row.id))
    const drafts = { ...snapshot.ui.drafts }
    const threadScrollTops = { ...snapshot.ui.threadScrollTops }
    delete drafts[String(row.id)]
    delete threadScrollTops[String(row.id)]
    snapshot.ui = {
      ...snapshot.ui,
      selectedId: String(snapshot.ui.selectedId) === String(row.id) ? '' : snapshot.ui.selectedId,
      mobileView: String(snapshot.ui.selectedId) === String(row.id) ? 'list' : snapshot.ui.mobileView,
      linkedConversation: String(snapshot.ui.linkedConversation?.id) === String(row.id)
        ? null
        : snapshot.ui.linkedConversation,
      drafts,
      threadScrollTops,
    }
  }
  for (const [key, entry] of snapshot.conversationLists) {
    const matches = !deleted && visibleToUser
      && conversationMatchesFilters(merged, entry.filters?.status, entry.filters?.assignee, entry.filters?.query, user?.id)
    const present = entry.rows.some(item => String(item.id) === String(row.id))
    if (!present && !matches) continue
    if (!present && Number(merged.inbox_kind) === 2) {
      entry.updatedAt = 0
      continue
    }
    const rows = matches
      ? mergeConversations(entry.rows, [merged], entry.filters?.status)
      : removeConversations(entry.rows, [row.id])
    if (rows.length > MAX_CACHED_CONVERSATIONS) {
      snapshot.conversationLists.delete(key)
      if (list?.key === key) snapshot.conversationList = null
      continue
    }
    const updated = { ...entry, rows }
    snapshot.conversationLists.set(key, updated)
    if (list?.key === key) snapshot.conversationList = updated
  }
}

export function applyInboxRealtimeEvent(scope, type, payload, user) {
  const snapshot = inboxSnapshot(scope)
  if (!snapshot || !payload) return

  const message = payload.message
  const conversation = payload.conversation
  const conversationId = conversation?.id ?? message?.conversation_id ?? payload.conversation_id ?? payload.conversationId

  if (type === 'conversation.deleted') {
    const id = payload.conversation_id ?? payload.conversationId ?? conversation?.id
    if (id == null) return
    updateInboxConversation(scope, { id }, user, true)
    snapshot.messages.delete(String(id))
    return
  }

  if (type === 'message.deleted') {
    const ids = payload.message_id ?? payload.messageId ?? message?.id
    if (conversationId != null && ids != null) {
      const cached = snapshot.messages.get(String(conversationId))
      if (cached) {
        cached.deleted = [...new Set([...(cached.deleted || []), ...normalizeList(ids).map(String)])].slice(-200)
        cached.messages = removeMessages(cached.messages, ids)
      }
    }
    if (conversation) updateInboxConversation(scope, conversation, user)
    return
  }

  if (message && conversationId != null) {
    const cached = snapshot.messages.get(String(conversationId))
    if (cached) {
      if (!cached.deleted?.includes(String(message.id))) cached.messages = mergeMessageList(cached.messages, message)
    }
    if (!conversation && type === 'message.created') {
      updateInboxConversation(scope, {
        id: conversationId,
        last_message_text: messagePreview(message),
        last_message_at: message.created_at,
        ...(message.sender_type === 'customer' ? { last_inbound_at: message.created_at } : { last_reply_at: message.created_at }),
      }, user)
    }
  }
  if (conversation) updateInboxConversation(scope, conversation, user)
}

if (typeof window !== 'undefined') {
  window.addEventListener('wacrm:session-ended', clearInboxCache)
  window.addEventListener('wacrm:session-scope-changed', clearInboxCache)
}
