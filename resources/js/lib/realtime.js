import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

let echoClient = null
const channelSubscriptions = new Map()
let queueSubscriptions = 0

function cookieValue(name) {
  const prefix = `${name}=`
  const cookie = document.cookie.split('; ').find((item) => item.startsWith(prefix))
  return cookie ? decodeURIComponent(cookie.slice(prefix.length)) : ''
}

function channelAuthHeaders() {
  const cookie = cookieValue('XSRF-TOKEN')
  const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')

  return {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    ...(cookie ? { 'X-XSRF-TOKEN': cookie } : { 'X-CSRF-TOKEN': meta || '' }),
  }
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
      channelAuthorization: {
        endpoint: '/broadcasting/auth',
        transport: 'ajax',
        headersProvider: channelAuthHeaders,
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
      record.resume = () => {
        if (document.visibilityState !== 'visible' || record.ready) return
        if (connection.state !== 'connected') {
          echo.connector.pusher.connect?.()
        } else if (!subscription.subscribed && !subscription.subscriptionPending) {
          subscription.subscribe?.()
        }
      }
      record.onSubscriptionError = () => {
        record.ready = false
        record.handlers.forEach((handler) => handler.onConnectionChange?.(false))
      }
      subscription.bind('pusher:subscription_succeeded', record.onSubscribed)
      subscription.bind('pusher:subscription_error', record.onSubscriptionError)
      connection.bind('state_change', record.onStateChange)
      document.addEventListener('visibilitychange', record.resume)
      window.addEventListener('online', record.resume)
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
    document.removeEventListener('visibilitychange', record.resume)
    window.removeEventListener('online', record.resume)
    record.echo.leave(channelName)
    channelSubscriptions.delete(channelName)
    if (!channelSubscriptions.size && !queueSubscriptions) {
      record.echo.disconnect()
      echoClient = null
    }
  }
}

export function subscribeToMessageQueue(channelName, refresh, event = '.queue.changed') {
  const settings = config()
  if (!settings || !channelName) return () => {}
  const echo = getEcho(settings)
  const channel = echo.private(channelName)
  channel.listen(event, refresh)
  channel.subscribed(refresh)
  queueSubscriptions++
  return () => {
    queueSubscriptions--
    channel.stopListening(event, refresh)
    echo.leave(channelName)
    if (!queueSubscriptions && !channelSubscriptions.size) {
      echo.disconnect()
      echoClient = null
    }
  }
}
