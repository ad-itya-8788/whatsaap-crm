import { useRef, useState } from 'react'
import { Link } from '@inertiajs/react'
import { Check, CircleCheck, MessageCircle } from 'lucide-react'
import api, { csrf } from '../../api/client.js'
import { useAuth } from '../../context/AuthContext.jsx'
import { errorMessage } from '../../lib/utils.js'
import { PublicAuthCard, PublicAuthLayout } from './LoginExperience.jsx'
import { PublicPassword, SignupStepper } from './PublicSignup.jsx'
import PublicLayout, { PublicButton } from '../public/PublicLayout.jsx'
import { ProductArt } from '../public/PublicProduct.jsx'

export function SignupVerificationPage({ email }) {
  const { logout } = useAuth()
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState(() => new URLSearchParams(window.location.search).has('delivery')
    ? 'The verification email could not be sent. You can resend it below.'
    : '')

  const resend = async () => {
    if (busy) return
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

  const signOut = async () => {
    try {
      await logout()
      window.location.assign('/login')
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to sign out.'))
    }
  }

  return <PublicAuthLayout setup title="Verify your email" subtitle={`Open the verification link sent to ${email}.`}>
    <div className="public-form">
      {message && <p role="status">{message}</p>}
      {error && <p className="public-error" role="alert">{error}</p>}
      <PublicButton type="button" busy={busy} busyLabel="Sending…" onClick={resend}>Resend email</PublicButton>
      <PublicButton type="button" className="public-button--soft" onClick={signOut}>Sign out</PublicButton>
    </div>
  </PublicAuthLayout>
}

export function WhatsAppOnboardingPage({ connection }) {
  const [connected, setConnected] = useState(connection?.status === 'connected')
  const [complete, setComplete] = useState(false)
  const [busy, setBusy] = useState('')
  const [showAccess, setShowAccess] = useState(false)
  const [showVerify, setShowVerify] = useState(false)
  const [error, setError] = useState('')
  const pending = useRef(false)

  // This endpoint clears the pending signup marker without changing saved credentials.
  const finish = async () => {
    if (pending.current) return
    pending.current = true
    setBusy('finish')
    setError('')
    try {
      await csrf()
      await api.post('/onboarding/whatsapp/skip')
      setComplete(true)
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to finish workspace setup.'))
    } finally {
      setBusy('')
      pending.current = false
    }
  }

  const connect = async (event) => {
    event.preventDefault()
    if (pending.current) return
    const form = event.currentTarget
    const payload = Object.fromEntries(new FormData(form))
    pending.current = true
    setBusy('manual')
    setError('')
    try {
      await csrf()
      const { data } = await api.post('/api/app/whatsapp/config', payload)
      if (data.status !== 'connected') throw new Error('WhatsApp could not be verified. Check the credentials and try again.')
      form.reset()
      setConnected(true)
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to verify these WhatsApp credentials.'))
    } finally {
      setBusy('')
      pending.current = false
    }
  }

  return <PublicLayout title="Workspace setup" setup>
    <SignupStepper step={complete ? 4 : 3} />
    <div className="public-auth-split public-auth-split--simple">
      <aside className="public-auth-promo public-tour" key={String(complete)}>
        {complete ? <span className="public-tour-icon"><CircleCheck size={64} /></span> : <ProductArt priority />}
        <h2>{complete ? 'Your workspace is ready' : 'Bring WhatsApp into your workspace'}</h2>
      </aside>
      <PublicAuthCard title={complete ? 'You’re all set! 🎉' : 'Connect WhatsApp Business'}
        subtitle={complete ? 'Welcome to Aayojan AI Ping. Your workspace is ready.' : 'Connect your business number now, or continue and connect later in Settings.'}>
        <div className="public-setup-status">
          {error && <p role="alert" className="public-error">{error}</p>}
          {complete ? <>
            <ul><li>Account created</li><li>Workspace created</li><li>Owner permissions configured</li>{connected && <li>WhatsApp connected</li>}</ul>
            <Link href="/dashboard" className="public-button">Launch Workspace</Link>
          </> : connected ? <>
            <p role="status"><Check size={18} /> WhatsApp connected</p>
            <PublicButton type="button" busy={busy === 'finish'} busyLabel="Finishing setup…" onClick={finish}>Finish setup</PublicButton>
          </> : <>
            <form className="public-form" onSubmit={connect}>
              <label className="field"><span className="field-label">WhatsApp Business Account ID</span>
                <input className="input" name="waba_id" placeholder="Enter the account ID" required inputMode="numeric" pattern="[0-9]{1,25}" maxLength={25} autoComplete="off" />
                <small>Find this in WhatsApp Manager under your business account details.</small>
              </label>
              <label className="field"><span className="field-label">Phone Number ID</span>
                <input className="input" name="phone_number_id" placeholder="Enter the phone number ID" required inputMode="numeric" pattern="[0-9]{1,25}" maxLength={25} autoComplete="off" />
                <small>Use the ID shown for your number in WhatsApp Manager.</small>
              </label>
              <div className="field">
                <label htmlFor="setup-access" className="field-label">Access Token</label>
                <PublicPassword id="setup-access" name="access_token" placeholder="Paste your Meta access token" required maxLength={4096} autoComplete="off"
                  visible={showAccess} toggle={() => setShowAccess(!showAccess)} toggleName="access token" />
                <small>Use a Meta token with access to this WhatsApp Business account.</small>
              </div>
              <div className="field">
                <label htmlFor="setup-verify" className="field-label">Verify Token</label>
                <PublicPassword id="setup-verify" name="verify_token" placeholder="Enter your webhook verify token" maxLength={255} autoComplete="off"
                  visible={showVerify} toggle={() => setShowVerify(!showVerify)} toggleName="verify token" />
                <small>Use the same verify token configured for the Meta webhook, if applicable.</small>
              </div>
              <PublicButton type="submit" busy={busy === 'manual'} busyLabel="Verifying connection…" disabled={Boolean(busy)}>
                <MessageCircle size={18} /> Verify and connect
              </PublicButton>
            </form>
            <PublicButton type="button" className="public-button--soft" busy={busy === 'finish'} busyLabel="Finishing setup…"
              disabled={Boolean(busy)} onClick={finish}>Connect later</PublicButton>
          </>}
        </div>
      </PublicAuthCard>
    </div>
  </PublicLayout>
}
