import { useState } from 'react'
import { Link } from '@inertiajs/react'
import api, { csrf } from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { errorMessage } from '../../lib/utils.js'
import AuthShell from '../common/AuthShell.jsx'
import Icon from '../common/Icon.jsx'
import DeveloperAttribution from '../common/DeveloperAttribution.jsx'

export function SignupVerificationPage({ email }) {
  const { logout } = useAuth()
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState(() => new URLSearchParams(window.location.search).has('delivery')
    ? 'The verification email could not be sent. You can resend it below.'
    : '')

  const resend = async () => {
    setBusy(true)
    setError('')
    setMessage('')
    try {
      await csrf()
      await api.post('/email/verification-notification')
      setMessage('Verification email sent.')
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to resend the email.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <AuthShell title="Verify your email" subtitle={'Open the verification link sent to ' + email + '.'}>
      <div className="auth-form">
        {message && <p role="status">{message}</p>}
        {error && <div className="alert alert-error" role="alert">{error}</div>}
        <button type="button" className="button button-primary" disabled={busy} onClick={resend}>{busy ? 'Sending...' : 'Resend email'}</button>
        <button type="button" className="button button-secondary" onClick={async () => { await logout(); window.location.assign('/login') }}>Sign out</button>
      </div>
    </AuthShell>
  )
}

export function WhatsAppOnboardingPage({ connection }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const connected = connection?.status === 'connected' ? connection : null

  const continueToWorkspace = async () => {
    setBusy(true)
    setError('')
    try {
      await csrf()
      await api.post('/onboarding/whatsapp/skip')
      window.location.assign('/dashboard')
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to continue to the workspace.'))
      setBusy(false)
    }
  }

  return (
    <main className="whatsapp-onboarding-page">
      <header className="whatsapp-onboarding-header">
        <div className="whatsapp-onboarding-brand" aria-label="Aayojan AI Ping">
          <span className="whatsapp-onboarding-brand-mark"><Icon name="whatsapp" size={20} /></span>
          <span>Aayojan AI <strong>Ping</strong></span>
        </div>
        <span className="whatsapp-onboarding-step-label">Workspace setup <span>2 of 3</span></span>
      </header>

      <div className="whatsapp-onboarding-content">
        <section className="whatsapp-onboarding-intro" aria-labelledby="whatsapp-onboarding-title">
          <p className="whatsapp-onboarding-eyebrow">YOUR WORKSPACE IS READY</p>
          <h1 id="whatsapp-onboarding-title">Bring your WhatsApp conversations into one workspace.</h1>
          <p className="whatsapp-onboarding-description">
            WhatsApp setup is optional. Continue to your CRM now and connect from Settings whenever you are ready.
          </p>

          <ol className="whatsapp-onboarding-progress" aria-label="Onboarding progress">
            <li className="is-complete">
              <span>1</span>
              <div><strong>Create account</strong><small>Your workspace is ready</small></div>
            </li>
            <li className={connected ? 'is-complete' : 'is-current'} aria-current={connected ? undefined : 'step'}>
              <span>2</span>
              <div><strong>WhatsApp setup</strong><small>{connected ? 'Connection complete' : 'Optional - do it whenever you are ready'}</small></div>
            </li>
            <li className={connected ? 'is-current' : ''} aria-current={connected ? 'step' : undefined}>
              <span>3</span>
              <div><strong>Start using CRM</strong><small>Manage conversations and campaigns</small></div>
            </li>
          </ol>
        </section>

        <section className="whatsapp-onboarding-card" aria-labelledby="whatsapp-connection-title">
          <div className="whatsapp-onboarding-card-icon"><Icon name="whatsapp" size={26} /></div>
          <p role="status" className={`whatsapp-onboarding-status${connected ? ' is-connected' : ''}`}>
            <span />
            {connected ? 'Connected' : 'Not connected yet'}
          </p>
          <h2 id="whatsapp-connection-title">{connected ? 'Your WhatsApp is connected' : 'Your workspace is ready'}</h2>
          <p className="whatsapp-onboarding-card-copy">
            {connected
              ? [connected.verified_name, connected.display_phone_number].filter(Boolean).join(' - ')
              : 'You can connect a WhatsApp Business number later from your workspace settings.'}
          </p>
          {error && <div className="whatsapp-onboarding-error" role="alert">{error}</div>}
          {connected
            ? <Link className="whatsapp-onboarding-primary" href="/dashboard">Open dashboard</Link>
            : <button className="whatsapp-onboarding-primary" type="button" disabled={busy} onClick={continueToWorkspace}>
              {busy ? 'Opening workspace...' : 'Continue to workspace'}
            </button>}
          <Link className="whatsapp-onboarding-secondary" href="/settings?tab=whatsapp">WhatsApp settings</Link>
        </section>
      </div>

      <footer className="whatsapp-onboarding-footer">
        <DeveloperAttribution compact />
      </footer>
    </main>
  )
}
