// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import { BROWSER_NOTIFY_STORAGE_KEY } from '../../lib/browserNotifications.js'
import BrowserNotificationToggle from './BrowserNotificationToggle.jsx'
import { ToastProvider } from './ToastProvider.jsx'

afterEach(() => {
  cleanup()
  localStorage.removeItem(BROWSER_NOTIFY_STORAGE_KEY)
  vi.unstubAllGlobals()
})

it('sends one branded test on enable and turns off without sending again', async () => {
  const send = vi.fn()
  class BrowserNotification {
    static permission = 'default'
    static requestPermission = vi.fn(async () => {
      BrowserNotification.permission = 'granted'
      return 'granted'
    })
    constructor(title, options) { send(title, options) }
  }
  vi.stubGlobal('Notification', BrowserNotification)
  render(<ToastProvider><BrowserNotificationToggle /></ToastProvider>)

  const toggle = screen.getByRole('switch', { name: 'Browser notifications' })
  expect(toggle.getAttribute('aria-checked')).toBe('false')
  fireEvent.click(toggle)
  await waitFor(() => expect(toggle.disabled).toBe(false))
  expect(BrowserNotification.requestPermission).toHaveBeenCalledOnce()
  expect(send).toHaveBeenCalledExactlyOnceWith('Welcome to Aayojan Ping', expect.objectContaining({
    icon: '/assets/android-chrome-192x192.png',
    data: { url: '/notifications' },
  }))
  expect(toggle.getAttribute('aria-checked')).toBe('true')

  fireEvent.click(toggle)
  expect(toggle.getAttribute('aria-checked')).toBe('false')
  expect(localStorage.getItem(BROWSER_NOTIFY_STORAGE_KEY)).toBeNull()
  expect(send).toHaveBeenCalledOnce()
})
