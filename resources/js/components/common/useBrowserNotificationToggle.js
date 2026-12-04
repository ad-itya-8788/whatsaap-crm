import { useEffect, useRef, useState } from 'react'
import { useToast } from './ToastProvider.jsx'
import {
  BROWSER_NOTIFY_EVENT,
  isEnabled,
  notificationsSupported,
  permission,
  requestPermission,
  setEnabled,
  showNotification,
} from '../../lib/browserNotifications.js'

export function useBrowserNotificationToggle() {
  const toast = useToast()
  const [enabled, setEnabledState] = useState(isEnabled)
  const [currentPermission, setCurrentPermission] = useState(permission)
  const [busy, setBusy] = useState(false)
  const pending = useRef(false)

  useEffect(() => {
    const sync = () => {
      setEnabledState(isEnabled())
      setCurrentPermission(permission())
    }
    for (const event of [BROWSER_NOTIFY_EVENT, 'storage', 'focus']) window.addEventListener(event, sync)
    return () => {
      for (const event of [BROWSER_NOTIFY_EVENT, 'storage', 'focus']) window.removeEventListener(event, sync)
    }
  }, [])

  const sendTest = async () => showNotification(
    'Welcome to Aayojan Ping',
    'Browser notifications are turned on for this device.',
    '/notifications',
  )

  const toggle = async () => {
    if (pending.current) return
    if (isEnabled()) {
      setEnabled(false)
      toast.success('Browser notifications turned off.')
      return
    }
    if (!notificationsSupported()) {
      toast.error('Browser notifications are unavailable on this device.')
      return
    }

    pending.current = true
    setBusy(true)
    try {
      const result = permission() === 'granted' ? 'granted' : await requestPermission()
      setCurrentPermission(result)
      if (result !== 'granted') {
        toast.error(result === 'denied'
          ? 'Allow notifications for this site in your browser settings.'
          : 'Allow browser notifications to turn on device alerts.')
        return
      }

      setEnabled(true)
      const sent = await sendTest()
      if (sent) toast.success('Browser notifications turned on.')
      else toast.warning('Browser notifications are on, but the test alert could not be displayed.')
    } catch {
      toast.error('Unable to turn on browser notifications.')
    } finally {
      pending.current = false
      setBusy(false)
    }
  }

  return { enabled, currentPermission, busy, toggle, sendTest }
}
