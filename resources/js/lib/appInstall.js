import { notificationWorker } from './browserNotifications.js'

const installChange = 'wacrm:app-install-change'
let deferredPrompt = null
let installed = false

export function initializeAppInstall() {
  const notify = () => window.dispatchEvent(new Event(installChange))
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault()
    deferredPrompt = event
    notify()
  })
  window.addEventListener('appinstalled', () => {
    installed = true
    deferredPrompt = null
    notify()
  })
  void notificationWorker()
}

export function subscribeToAppInstall(callback) {
  window.addEventListener(installChange, callback)
  return () => window.removeEventListener(installChange, callback)
}

export function appInstallState() {
  if (installed || window.matchMedia?.('(display-mode: standalone)')?.matches || navigator.standalone) return 'installed'
  return deferredPrompt ? 'ready' : 'manual'
}

export async function promptAppInstall() {
  const prompt = deferredPrompt
  if (!prompt) return
  deferredPrompt = null
  try {
    await prompt.prompt()
  } finally {
    window.dispatchEvent(new Event(installChange))
  }
}
