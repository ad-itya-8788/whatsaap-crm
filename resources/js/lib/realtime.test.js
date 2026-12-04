// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from 'vitest'

const realtimeMocks = vi.hoisted(() => ({ instance: null, channel: null }))

vi.mock('laravel-echo', () => ({
  default: class {
    constructor(options) {
      this.options = options
      const subscriptionHandlers = new Map()
      const connectionHandlers = new Map()
      const subscription = {
        subscribed: false,
        bind: vi.fn((event, callback) => subscriptionHandlers.set(event, callback)),
        unbind: vi.fn((event) => subscriptionHandlers.delete(event)),
      }
      const listeners = new Map()
      const channel = {
        subscription,
        listen: vi.fn((event, callback) => listeners.set(event, callback)),
        stopListening: vi.fn((event) => listeners.delete(event)),
      }
      const connection = {
        bind: vi.fn((event, callback) => connectionHandlers.set(event, callback)),
        unbind: vi.fn((event) => connectionHandlers.delete(event)),
      }

      realtimeMocks.channel = { channel, listeners, subscriptionHandlers, connectionHandlers }
      this.connector = { pusher: { connection } }
      this.private = vi.fn(() => channel)
      this.leave = vi.fn()
      this.disconnect = vi.fn()
      this.subscriptionHandlers = subscriptionHandlers
      realtimeMocks.instance = this
    }
  },
}))

vi.mock('pusher-js', () => ({ default: vi.fn() }))

import { subscribeToRealtime } from './realtime.js'

beforeEach(() => {
  window.__WACRM_REALTIME__ = { enabled: true, key: 'test-key', host: 'localhost' }
})

it('shares a private channel and leaves it only after the final subscriber stops', () => {
  const firstMessage = vi.fn()
  const secondMessage = vi.fn()
  const stopFirst = subscribeToRealtime({ activityUserId: 7, activityOwnerId: 1, onMessageCreated: firstMessage })
  const stopSecond = subscribeToRealtime({ activityUserId: 7, activityOwnerId: 1, onMessageCreated: secondMessage })

  expect(realtimeMocks.instance.private).toHaveBeenCalledTimes(1)
  expect(realtimeMocks.channel.listeners.size).toBe(8)

  realtimeMocks.channel.listeners.get('.message.created')({ message: { id: 1 } })
  expect(firstMessage).toHaveBeenCalledTimes(1)
  expect(secondMessage).toHaveBeenCalledTimes(1)

  stopFirst()
  expect(realtimeMocks.instance.leave).not.toHaveBeenCalled()
  realtimeMocks.channel.listeners.get('.message.created')({ message: { id: 2 } })
  expect(firstMessage).toHaveBeenCalledTimes(1)
  expect(secondMessage).toHaveBeenCalledTimes(2)

  stopSecond()
  expect(realtimeMocks.instance.leave).toHaveBeenCalledTimes(1)
  expect(realtimeMocks.instance.disconnect).toHaveBeenCalledTimes(1)
  expect(realtimeMocks.channel.listeners.size).toBe(0)
})

it('authorizes private channels using the current encrypted XSRF cookie', () => {
  document.cookie = 'XSRF-TOKEN=first%3D'
  const stop = subscribeToRealtime({ activityUserId: 7, activityOwnerId: 1 })
  const auth = realtimeMocks.instance.options.channelAuthorization
  expect(auth.endpoint).toBe('/broadcasting/auth')
  expect(auth.headersProvider()).toMatchObject({ 'X-XSRF-TOKEN': 'first=' })
  expect(auth.headersProvider()).not.toHaveProperty('X-CSRF-TOKEN')

  document.cookie = 'XSRF-TOKEN=refreshed'
  expect(auth.headersProvider()['X-XSRF-TOKEN']).toBe('refreshed')
  stop()
  document.cookie = 'XSRF-TOKEN=; Max-Age=0'
})
