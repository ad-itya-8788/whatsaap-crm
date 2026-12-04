import { beforeEach, describe, expect, it } from 'vitest'
import { agentBadgeTone } from '../components/chat/chatUtils.js'
import {
  applyInboxRealtimeEvent,
  clearInboxCache,
  conversationMatchesFilters,
  conversationVisibleToUser,
  getInboxMessages,
  getInboxSnapshot,
  setInboxConversationList,
  setInboxMessages,
  mergeConversations,
  mergeMessageList,
  messagePreview,
  reconcileConversationList,
  removeConversations,
  removeMessages,
  sortConversations,
  updateInboxDraft,
  updateInboxUi,
} from './realtimeChat.js'

describe('realtimeChat', () => {
  beforeEach(() => clearInboxCache())

  it('keeps conversation events that arrive while an older list request is in flight', () => {
    const stale = [
      { id: 3, status: 'open', unread_count: 1, last_message_at: '2026-01-01T10:00:00Z' },
      { id: 2, status: 'open', unread_count: 0 },
      { id: 1, status: 'open', unread_count: 1 },
    ]
    const changes = new Map([
      ['4', { id: 4, status: 'open', unread_count: 1, last_message_at: '2026-01-01T10:01:00Z' }],
      ['3', { id: 3, unread_count: 2, last_message_text: 'New preview' }],
      ['2', null],
      ['1', { id: 1, unread_count: 0 }],
    ])
    const rows = reconcileConversationList(stale, changes, { status: 'unread' })

    expect(rows.map((row) => row.id)).toEqual([4, 3])
    expect(rows[1]).toMatchObject({ unread_count: 2, last_message_text: 'New preview' })
  })

  it('replaces an optimistic message with the saved message using the idempotency key', () => {
    const optimistic = {
      id: 'tmp-1',
      idempotency_key: 'key-1',
      content_text: 'Hello',
      status: 'sending',
      created_at: '2026-01-01T10:00:00.000Z',
    }
    const saved = {
      ...optimistic,
      id: 42,
      status: 'sent',
      created_at: '2026-01-01T10:00:01.000Z',
    }

    const merged = mergeMessageList([optimistic], [saved])

    expect(merged).toHaveLength(1)
    expect(merged[0].id).toBe(42)
    expect(merged[0].status).toBe('sent')
  })

  it('replaces an optimistic message when the saved row only shares the idempotency key', () => {
    const optimistic = {
      id: 'tmp-key-2',
      idempotency_key: 'key-2',
      content_text: 'Hello again',
      status: 'sending',
    }
    const saved = {
      id: 52,
      idempotency_key: 'key-2',
      content_text: 'Hello again',
      status: 'sent',
    }

    const merged = mergeMessageList([optimistic], [saved])

    expect(merged).toHaveLength(1)
    expect(merged[0].id).toBe(52)
    expect(merged[0].status).toBe('sent')
  })

  it('updates delivery status from a WhatsApp message id', () => {
    const current = [{ id: 52, message_id: 'wamid.123', status: 'sent' }]
    const incoming = [{ id: 52, message_id: 'wamid.123', status: 'read' }]

    expect(mergeMessageList(current, incoming)[0].status).toBe('read')
  })

  it('removes an optimistic message by its temporary id', () => {
    const messages = [{ id: 'tmp-key-3', idempotency_key: 'key-3', status: 'sending' }]
    expect(removeMessages(messages, ['tmp-key-3'])).toHaveLength(0)
  })

  it('does not duplicate messages received from polling and WebSocket', () => {
    const message = { id: 5, content_text: 'Hi', created_at: '2026-01-01T10:00:00.000Z' }
    const merged = mergeMessageList([message], [message])
    expect(merged).toHaveLength(1)
  })

  it('updates and sorts conversations by recent activity', () => {
    const older = { id: 1, last_message_at: '2026-01-01T09:00:00.000Z', unread_count: 0 }
    const newer = { id: 2, last_message_at: '2026-01-01T10:00:00.000Z', unread_count: 1 }
    const merged = mergeConversations([older, newer], [{ id: 1, unread_count: 2 }])

    expect(merged.map((item) => item.id)).toEqual([2, 1])
    expect(merged[1].unread_count).toBe(2)
    expect(merged[1].last_message_at).toBe(older.last_message_at)
  })

  it('updates assigned agent from realtime conversation payloads', () => {
    const current = [{
      id: 1,
      last_message_at: '2026-01-01T09:00:00.000Z',
      assigned_agent_id: null,
      assignedAgent: null,
    }]

    const assigned = mergeConversations(current, [{
      id: 1,
      assigned_agent_id: 9,
      assignedAgent: { id: 9, name: 'Priya' },
    }])
    expect(assigned[0].assignedAgent.name).toBe('Priya')

    const unassigned = mergeConversations(assigned, [{
      id: 1,
      assigned_agent_id: null,
      assignedAgent: null,
    }])
    expect(unassigned[0].assignedAgent).toBeNull()
  })

  it('keeps waiting conversations in oldest-inbound order', () => {
    const rows = [
      { id: 1, last_inbound_at: '2026-01-01T10:00:00.000Z' },
      { id: 2, last_inbound_at: '2026-01-01T09:00:00.000Z' },
    ]
    expect(sortConversations(rows, 'waiting').map((item) => item.id)).toEqual([2, 1])
  })

  it('removes deleted messages and conversations', () => {
    const messages = [{ id: 1 }, { id: 2 }]
    const conversations = [{ id: 3 }, { id: 4 }]
    expect(removeMessages(messages, [1]).map((item) => item.id)).toEqual([2])
    expect(removeConversations(conversations, [3]).map((item) => item.id)).toEqual([4])
  })

  it('hides realtime conversations that do not match the active inbox filters', () => {
    const conversation = {
      id: 1,
      status: 'closed',
      unread_count: 0,
      assigned_agent_id: null,
      contact: { name: 'Jane Doe', phone: '+15551234567' },
    }

    expect(conversationMatchesFilters(conversation, 'open')).toBe(false)
    expect(conversationMatchesFilters(conversation, 'closed')).toBe(true)
    expect(conversationMatchesFilters(conversation, 'all', 'unassigned')).toBe(true)
    expect(conversationMatchesFilters(conversation, 'all', 'me', '', 7)).toBe(false)
    expect(conversationMatchesFilters({ ...conversation, assigned_agent_id: 7 }, 'all', 'me', '', 7)).toBe(true)
    expect(conversationMatchesFilters(conversation, 'all', 'all', 'jane')).toBe(true)
    expect(conversationMatchesFilters(conversation, 'all', 'all', 'nomatch')).toBe(false)
  })

  it('keeps reassigned conversations out of the previous agent inbox', () => {
    const conversation = { id: 1, assigned_agent_id: 9, assignedAgent: { id: 9, name: 'Priya' } }

    expect(conversationVisibleToUser(conversation, { id: 9, role: 'agent' })).toBe(true)
    expect(conversationVisibleToUser(conversation, { id: 4, role: 'agent' })).toBe(false)
    expect(conversationVisibleToUser(conversation, { id: 4, role: 'owner' })).toBe(true)
    expect(conversationVisibleToUser({ ...conversation, assigned_agent_id: null }, { id: 9, role: 'agent' })).toBe(false)
  })

  it('matches waiting conversations only when the latest inbound message is unanswered', () => {
    const base = {
      id: 1,
      status: 'open',
      last_inbound_at: '2026-01-01T10:00:00.000Z',
      contact: { name: 'Jane' },
    }

    expect(conversationMatchesFilters(base, 'waiting')).toBe(true)
    expect(conversationMatchesFilters({ ...base, last_reply_at: '2026-01-01T11:00:00.000Z' }, 'waiting')).toBe(false)
  })

  it('builds a conversation preview from the available message fields', () => {
    expect(messagePreview({ content_type: 'image', filename: 'photo.jpg' })).toBe('photo.jpg')
  })

  it('assigns stable badge tones from agent ids', () => {
    const tones = ['green', 'blue', 'purple', 'orange', 'pink', 'teal']

    expect(tones).toContain(agentBadgeTone({ id: 12 }))
    expect(agentBadgeTone({ id: 12 })).toBe(agentBadgeTone({ id: '12' }))
    expect(agentBadgeTone({ id: 12 })).toBe(agentBadgeTone({ id: 12 }))
    expect(agentBadgeTone({ id: 12 })).not.toBe(agentBadgeTone({ id: 13 }))
    expect(agentBadgeTone(null)).toBe('neutral')
  })

  it('keeps bounded inbox caches isolated by session scope', () => {
    setInboxMessages('workspace-a', 7, {
      messages: Array.from({ length: 201 }, (_, index) => ({ id: index + 1 })),
      cursor: { next: 'older', hasMore: true },
    })

    expect(getInboxMessages('workspace-a', 7).messages).toHaveLength(200)
    expect(getInboxMessages('workspace-a', 7).messages[0].id).toBe(2)
    expect(getInboxMessages('workspace-b', 7)).toBeNull()

    for (let id = 1; id <= 41; id += 1) {
      setInboxMessages('workspace-a', id, { messages: [{ id }], cursor: null })
    }

    expect(getInboxSnapshot('workspace-a').messages.size).toBe(40)
    expect(getInboxMessages('workspace-a', 1)).toBeNull()
  })

  it('preserves per-conversation messages and merges realtime additions once', () => {
    const scope = 'workspace-live'
    const user = { id: 8, role: 'agent' }
    setInboxConversationList(scope, {
      key: 'all',
      rows: [{ id: 12, status: 'open', assigned_agent_id: 8, last_message_at: '2026-01-01T10:00:00Z' }],
      pagination: { currentPage: 1, lastPage: 1, total: 1 },
      filters: { query: '', status: 'all', assignee: 'all', userId: 8 },
    })
    setInboxMessages(scope, 12, {
      messages: [{ id: 1, conversation_id: 12, content_text: 'Earlier' }],
      cursor: { next: 'older', hasMore: true },
    })
    updateInboxUi(scope, { selectedId: '12' })
    updateInboxDraft(scope, 12, 'keep this draft')

    const message = { id: 2, conversation_id: 12, content_text: 'Latest', created_at: '2026-01-01T11:00:00Z' }
    const payload = {
      message,
      conversation: {
        id: 12,
        assigned_agent_id: 8,
        status: 'open',
        last_message_text: 'Latest',
        last_message_at: message.created_at,
      },
    }
    applyInboxRealtimeEvent(scope, 'message.created', payload, user)
    applyInboxRealtimeEvent(scope, 'message.created', payload, user)

    expect(getInboxMessages(scope, 12).messages.map((row) => row.id)).toEqual([1, 2])
    expect(getInboxSnapshot(scope).conversationList.rows[0].last_message_text).toBe('Latest')
    expect(getInboxSnapshot(scope).ui.drafts['12']).toBe('keep this draft')
  })

  it('clears cached chat data when a conversation is reassigned out of scope', () => {
    const scope = 'workspace-agent'
    setInboxConversationList(scope, {
      key: 'all',
      rows: [{ id: 12, status: 'open', assigned_agent_id: 8 }],
      pagination: { currentPage: 1, lastPage: 1, total: 1 },
      filters: { query: '', status: 'all', assignee: 'all', userId: 8 },
    })
    setInboxMessages(scope, 12, { messages: [{ id: 1 }], cursor: null })
    updateInboxUi(scope, { selectedId: '12' })
    updateInboxDraft(scope, 12, 'private draft')

    applyInboxRealtimeEvent(scope, 'conversation.updated', {
      conversation: { id: 12, assigned_agent_id: 9 },
    }, { id: 8, role: 'agent' })

    expect(getInboxMessages(scope, 12)).toBeNull()
    expect(getInboxSnapshot(scope).conversationList.rows).toHaveLength(0)
    expect(getInboxSnapshot(scope).ui.selectedId).toBe('')
    expect(getInboxSnapshot(scope).ui.drafts['12']).toBeUndefined()
  })
})
