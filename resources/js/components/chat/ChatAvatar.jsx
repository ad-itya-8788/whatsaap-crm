import { useEffect, useState } from 'react'
import Icon from '../common/Icon.jsx'

function initials(value) {
  return String(value || '?').trim().split(/\s+/).slice(0, 2).map((word) => Array.from(word)[0]).join('').toUpperCase() || '?'
}

const avatarTones = ['green', 'purple', 'blue', 'brown', 'pink']

function avatarTone(seed) {
  const value = String(seed ?? '')
  let hash = 0
  for (let index = 0; index < value.length; index += 1) {
    hash = (hash * 31 + value.charCodeAt(index)) >>> 0
  }
  return avatarTones[hash % avatarTones.length]
}

export default function ChatAvatar({ contact = null, name = '', className = '', channel = false }) {
  const [imageFailed, setImageFailed] = useState(false)
  const label = name || contact?.name || contact?.phone || '?'
  const src = contact?.avatar_url || contact?.profile_photo_url || contact?.photo_url
  const tone = avatarTone(contact?.id ?? contact?.phone ?? label)
  const classes = `chat-avatar tone-${tone}${className ? ` ${className}` : ''}`

  useEffect(() => setImageFailed(false), [src])

  return (
    <span className={classes}>
      {src && !imageFailed ? <img className="chat-avatar-image" src={src} alt="" onError={() => setImageFailed(true)} /> : initials(label)}
      {channel && <span className="inbox-avatar-channel" title="WhatsApp"><Icon name="whatsapp" size={11} /></span>}
    </span>
  )
}
