import assert from 'node:assert/strict'
import test from 'node:test'
import { applyInboxRealtimeEvent, clearInboxCache, getInboxMessages, mergeMessageList, setInboxMessages } from '../resources/js/lib/realtimeChat.js'

const user = { id: 1, account_owner_id: 1, is_owner: true }
const scope = 'inbox-smoke'
const thread = 7

test('a socket event preserves the snapshot recovery checkpoint and verification time', () => {
  clearInboxCache()
  const syncedThrough = '2026-12-09T06:00:00.000Z'
  const message = { id: 9, conversation_id: thread, status: 'sent' }
  setInboxMessages(scope, thread, { messages: [message], cursor: null, syncedThrough, verified: true })
  const verifiedAt = getInboxMessages(scope, thread).updatedAt
  applyInboxRealtimeEvent(scope, 'message.status', { message: { ...message, status: 'read' } }, user)
  const cached = getInboxMessages(scope, thread)
  assert.equal(cached.syncedThrough, syncedThrough)
  assert.equal(cached.updatedAt, verifiedAt)
  assert.equal(cached.messages[0].status, 'read')
})

test('late API responses do not resurrect a deleted message', () => {
  const message = { id: 9, conversation_id: thread, status: 'read' }
  applyInboxRealtimeEvent(scope, 'message.deleted', { conversation_id: thread, message_id: message.id }, user)
  setInboxMessages(scope, thread, { messages: [message], cursor: null })
  applyInboxRealtimeEvent(scope, 'message.status', { message }, user)
  assert.deepEqual(getInboxMessages(scope, thread).messages, [])
})

test('a trimmed thread cache resumes pagination at the first retained message', () => {
  const messages = Array.from({ length: 215 }, (_, index) => ({ id: index + 1, conversation_id: thread }))
  setInboxMessages(scope, thread, { messages, cursor: null })
  const cached = getInboxMessages(scope, thread)
  assert.equal(cached.messages.length, 200)
  assert.deepEqual(JSON.parse(Buffer.from(cached.cursor.next, 'base64url')), { id: 16, _pointsToNextItems: true })
})

test('queued acceptance reconciles an uncertain temporary send without duplicates', () => {
  const local = { id: 'tmp-1', idempotency_key: 'key', status: 'unconfirmed' }
  const remote = { id: 10, idempotency_key: 'key', status: 'queued' }
  const reconciled = mergeMessageList([local], remote)
  assert.equal(reconciled.length, 1)
  assert.equal(reconciled[0].id, 10)
  assert.equal(reconciled[0].status, 'queued')
})
