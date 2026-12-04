import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

let echoClient = null
const channelSubscriptions = new Map()

function cookieValue(name) {
  const prefix = `${name}=`
  const cookie = document.cookie.split('; ').find((item) => item.startsWith(prefix))
  return cookie ? decodeURIComponent(cookie.slice(prefix.length)) : ''
}

function csrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
  return meta || cookieValue('XSRF-TOKEN')
}

function config() {
  const shared = typeof window !== 'undefined' ? window.__WACRM_REALTIME__ : null
  const source = shared || {
    key: import.meta.env.VITE_REVERB_APP_KEY,
    host: import.meta.env.VITE_REVERB_HOST,
    port: import.meta.env.VITE_REVERB_PORT,
    scheme: import.meta.env.VITE_REVERB_SCHEME,
  }
  if (shared && shared.enabled === false) return null
  if (!source.key) return null

  const host = String(source.host || window.location.hostname)
    .replace(/^https?:\/\//, '')
    .replace(/\/$/, '')

  return {
    key: source.key,
    host,
    port: Number(source.port || 8080),
    scheme: source.scheme || 'http',
  }
}

function getEcho(settings) {
  if (!echoClient) {
    echoClient = new Echo({
      broadcaster: 'reverb',
      Pusher,
      key: settings.key,
      host: settings.host,
      wsHost: settings.host,
      wsPort: settings.port,
      wssPort: settings.port,
      forceTLS: settings.scheme === 'https',
      enabledTransports: ['ws', 'wss'],
      disableStats: true,
      authEndpoint: '/broadcasting/auth',
      auth: {
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': csrfToken(),
        },
      },
    })
  }

  return echoClient
}

export function subscribeToRealtime(handlers = {}) {
  const settings = config()
  if (!settings || !handlers.activityUserId || !handlers.activityOwnerId) {
    handlers.onConnectionChange?.(false)
    return () => {}
  }

  const channelName = `inbox-activity.${handlers.activityOwnerId}.${handlers.activityUserId}`
  let record = channelSubscriptions.get(channelName)
  if (!record) {
    try {
      const echo = getEcho(settings)
      const channel = echo.private(channelName)
      const subscription = channel.subscription
      const connection = echo.connector.pusher.connection
      const listeners = {
        'conversation.activity': (payload) => record.handlers.forEach((handler) => handler.onConversationActivity?.(payload)),
        'message.created': (payload) => record.handlers.forEach((handler) => handler.onMessageCreated?.(payload)),
        'message.updated': (payload) => record.handlers.forEach((handler) => handler.onMessageUpdated?.(payload)),
        'message.status': (payload) => record.handlers.forEach((handler) => handler.onMessageStatusChanged?.(payload)),
        'message.deleted': (payload) => record.handlers.forEach((handler) => handler.onMessageDeleted?.(payload)),
        'conversation.updated': (payload) => record.handlers.forEach((handler) => handler.onConversationUpdated?.(payload)),
        'conversation.deleted': (payload) => record.handlers.forEach((handler) => handler.onConversationDeleted?.(payload)),
        'notification.created': (payload) => record.handlers.forEach((handler) => handler.onNotificationCreated?.(payload)),
      }

      record = { echo, channel, subscription, connection, listeners, handlers: new Set(), ready: false }
      Object.entries(listeners).forEach(([event, listener]) => channel.listen(`.${event}`, listener))

      record.onSubscribed = () => {
        record.ready = true
        record.handlers.forEach((handler) => {
          handler.onConnectionChange?.(true)
          handler.onReconnected?.()
        })
      }
      record.onStateChange = ({ current }) => {
        if (current === 'connected') return
        record.ready = false
        record.handlers.forEach((handler) => handler.onConnectionChange?.(false))
      }
      record.onSubscriptionError = () => {
        record.ready = false
        record.handlers.forEach((handler) => handler.onConnectionChange?.(false))
      }
      subscription.bind('pusher:subscription_succeeded', record.onSubscribed)
      subscription.bind('pusher:subscription_error', record.onSubscriptionError)
      connection.bind('state_change', record.onStateChange)
      channelSubscriptions.set(channelName, record)

      if (subscription.subscribed) record.onSubscribed()
    } catch {
      handlers.onConnectionChange?.(false)
      return () => {}
    }
  }

  record.handlers.add(handlers)
  handlers.onConnectionChange?.(record.ready)
  if (record.ready) handlers.onReconnected?.()

  return () => {
    record.handlers.delete(handlers)
    if (record.handlers.size) return

    Object.entries(record.listeners).forEach(([event, listener]) => record.channel.stopListening(`.${event}`, listener))
    record.subscription.unbind('pusher:subscription_succeeded', record.onSubscribed)
    record.subscription.unbind('pusher:subscription_error', record.onSubscriptionError)
    record.connection.unbind('state_change', record.onStateChange)
    record.echo.leave(channelName)
    channelSubscriptions.delete(channelName)
    if (!channelSubscriptions.size) {
      record.echo.disconnect()
      echoClient = null
    }
  }
}
