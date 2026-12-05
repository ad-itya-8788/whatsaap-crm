import { describe, expect, it } from 'vitest'
import {
  incomingNotification,
  notificationPreview,
  notificationSender,
  notificationTimestamp,
} from './incomingNotifications.js'

const owner = { id: 1, role: 'owner' }
const agent = { id: 7, role: 'agent' }

function payload(overrides = {}) {
  return {
    message: {
      id: 41,
      conversation_id: 9,
      sender_type: 'customer',
      content_type: 'text',
      content_text: 'Hello from WhatsApp',
      created_at: '2026-12-05T10:30:00.000Z',
      ...overrides.message,
    },
    conversation: {
      id: 9,
      assigned_agent_id: 7,
      contact: {
        id: 3,
        name: 'Aarav Sharma',
        phone: '+91 98765 43210',
        avatar_url: 'https://example.test/avatar.jpg',
      },
      ...overrides.conversation,
    },
  }
}

describe('incomingNotifications', () => {
  it('builds a notification from the existing realtime message payload', () => {
    const notice = incomingNotification(payload(), owner)

    expect(notice).toMatchObject({
      key: 'id:41',
      conversationId: '9',
      sender: 'Aarav Sharma',
      phone: '+91 98765 43210',
      preview: 'Hello from WhatsApp',
      mediaType: 'text',
      timestamp: '2026-12-05T10:30:00.000Z',
    })
    expect(notice.contact.avatar_url).toBe('https://example.test/avatar.jpg')
  })

  it('ignores outgoing messages, receipts and messages from other agents', () => {
    expect(incomingNotification(payload({ message: { sender_type: 'agent' } }), owner)).toBeNull()
    expect(incomingNotification(payload({ message: { sender_type: 'system' } }), owner)).toBeNull()
    expect(incomingNotification(payload(), { id: 8, role: 'agent' })).toBeNull()
  })

  it('keeps assigned conversations visible to the assigned agent', () => {
    expect(incomingNotification(payload(), agent)).toMatchObject({
      conversationId: '9',
      sender: 'Aarav Sharma',
    })
  })

  it('uses media labels and document filenames for previews', () => {
    expect(notificationPreview({ content_type: 'image', content_text: 'Look at this' })).toBe('Photo · Look at this')
    expect(notificationPreview({ content_type: 'video' })).toBe('Video')
    expect(notificationPreview({ content_type: 'audio' })).toBe('Voice message')
    expect(notificationPreview({ content_type: 'document', filename: 'invoice.pdf' })).toBe('Document: invoice.pdf')
    expect(notificationPreview({ content_type: 'sticker' })).toBe('Sticker')
  })

  it('falls back to WhatsApp username and phone when a contact has no name', () => {
    expect(notificationSender({ wa_username: 'aarav' })).toBe('@aarav')
    expect(notificationSender({ phone: '+91 90000 00000' })).toBe('+91 90000 00000')
    expect(notificationSender({})).toBe('Unknown contact')
  })

  it('prefers the provider timestamp and falls back to the conversation activity time', () => {
    expect(notificationTimestamp({ provider_timestamp: '2026-12-05T11:00:00Z' }, {})).toBe('2026-12-05T11:00:00.000Z')
    expect(notificationTimestamp({}, { last_message_at: '2026-12-05T09:00:00Z' })).toBe('2026-12-05T09:00:00.000Z')
    expect(notificationTimestamp({}, {})).toBeNull()
  })
})
