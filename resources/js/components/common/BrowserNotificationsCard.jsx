import Icon from './Icon.jsx'
import { useToast } from './ToastProvider.jsx'
import { notificationsSupported } from '../../lib/browserNotifications.js'
import { useBrowserNotificationToggle } from './useBrowserNotificationToggle.js'

export default function BrowserNotificationsCard() {
  const toast = useToast()
  const { enabled, currentPermission, busy, toggle, sendTest } = useBrowserNotificationToggle()

  const test = async () => {
    const notification = await sendTest()
    if (!notification) toast.error('Allow browser notifications first.')
    else toast.success('Test notification sent.')
  }

  return (
    <section className="card appearance-card">
      <header className="panel-header"><h2>Browser notifications</h2></header>
      <div className="appearance-body">
        {!notificationsSupported() ? (
          <div className="alert alert-info">This browser does not support browser notifications.</div>
        ) : null}
        <div className="appearance-row">
          <div>
            <h3 className="settings-section-title">Device alerts</h3>
            <p className="field-hint">Show a notification for new customer messages while the CRM is open on this device.</p>
            <p className="field-hint">Permission: {currentPermission}</p>
          </div>
          <button
            type="button"
            className={`button ${enabled ? 'button-secondary' : 'button-primary'}`}
            onClick={toggle}
            disabled={busy || (!enabled && (!notificationsSupported() || currentPermission === 'denied'))}
          >
            <Icon name={enabled ? 'bell' : 'check'} size={14} /> {enabled ? 'Turn off' : 'Turn on'}
          </button>
        </div>
        {currentPermission === 'denied' ? (
          <div className="alert alert-error">Notifications are blocked in your browser settings. Allow this site, then reload.</div>
        ) : null}
        <button type="button" className="button button-secondary" onClick={test} disabled={!enabled || busy}>Send test</button>
      </div>
    </section>
  )
}
