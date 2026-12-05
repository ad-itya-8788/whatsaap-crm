import { incomingTypes, messageMediaType } from '../components/chat/chatUtils.js'
import { conversationVisibleToUser } from './realtimeChat.js'

export const MEDIA_LABELS = {
  image: 'Photo',
  video: 'Video',
  audio: 'Voice message',
  document: 'Document',
  sticker: 'Sticker',
  location: 'Location',
  contact: 'Contact',
  contacts: 'Contact',
  template: 'Template',
  reaction: 'Reaction',
  interactive: 'Reply',
}

export function notificationPreview(message) {
  const mediaType = messageMediaType(message)
  const rawType = String(message?.content_type || '').toLowerCase()
  const label = MEDIA_LABELS[rawType] || MEDIA_LABELS[mediaType] || ''
  const text = String(message?.content_text || '')
    .replace(/\s+/g, ' ')
    .trim()
  const filename = String(message?.filename || '').trim()

  if (!label) return text || 'New message'
  if (!text && mediaType === 'document' && filename) return `${label}: ${filename}`
  return text ? `${label} · ${text}` : label
}

export function notificationSender(contact = {}) {
  const name = String(contact?.name || '').trim()
  if (name) return name
  const username = String(contact?.wa_username || '').trim()
  if (username) return username.startsWith('@') ? username : `@${username}`
  return String(contact?.phone || '').trim() || 'Unknown contact'
}

export function notificationTimestamp(message, conversation) {
  const value = message?.provider_timestamp
    || message?.created_at
    || conversation?.last_message_at
    || conversation?.updated_at
  const time = Date.parse(value || '')
  return Number.isNaN(time) ? null : new Date(time).toISOString()
}

function messageKey(message, conversationId) {
  if (message?.id !== undefined && message?.id !== null) return `id:${message.id}`
  if (message?.message_id) return `wamid:${message.message_id}`
  if (message?.idempotency_key) return `key:${message.idempotency_key}`
  return `fallback:${conversationId}:${message?.created_at || ''}:${message?.content_text || ''}`
}

export function incomingNotification(payload, user) {
  const message = payload?.message
  const conversation = payload?.conversation
  if (!message || !conversation) return null

  const senderType = String(message.sender_type || '').toLowerCase()
  if (!incomingTypes.includes(senderType)) return null
  if (!conversationVisibleToUser(conversation, user)) return null

  const conversationId = conversation.id ?? message.conversation_id
  if (conversationId === undefined || conversationId === null) return null

  const contact = conversation.contact || {}
  return {
    key: messageKey(message, conversationId),
    conversationId: String(conversationId),
    sender: notificationSender(contact),
    phone: String(contact.phone || contact.phone_normalized || '').trim(),
    contact: {
      id: contact.id ?? null,
      name: contact.name || '',
      phone: contact.phone || contact.phone_normalized || '',
      wa_username: contact.wa_username || '',
      avatar_url: contact.avatar_url || contact.profile_photo_url || contact.photo_url || '',
    },
    preview: notificationPreview(message),
    timestamp: notificationTimestamp(message, conversation),
    mediaType: messageMediaType(message),
  }
}
