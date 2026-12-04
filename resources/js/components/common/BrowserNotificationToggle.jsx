import { BellOff, BellRing } from 'lucide-react'
import { useBrowserNotificationToggle } from './useBrowserNotificationToggle.js'

export default function BrowserNotificationToggle() {
  const { enabled, busy, toggle } = useBrowserNotificationToggle()
  const StatusIcon = enabled ? BellRing : BellOff

  return (
    <button
      type="button"
      className="topbar-control topbar-browser-notifications"
      role="switch"
      aria-checked={enabled}
      aria-label="Browser notifications"
      title={enabled ? 'Turn off browser notifications' : 'Turn on browser notifications'}
      disabled={busy}
      onClick={toggle}
    >
      <StatusIcon size={17} strokeWidth={1.8} aria-hidden="true" />
      <span className="topbar-control-label">Browser alerts</span>
    </button>
  )
}
