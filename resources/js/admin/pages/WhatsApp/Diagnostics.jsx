import { Link, router } from '@inertiajs/react'
import { useRef, useState } from 'react'
import api from '../../../api/client.js'
import { formatDate } from '../../utils/format.js'

export default function Diagnostics({ data, tab, organization }) {
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const pending = useRef(false)
  const base = `/super-admin/organizations/${organization.id}`
  const verification = data.verification ?? {}
  const webhook = tab === 'webhook'
  const details = tab === 'diagnostics'
  const fields = webhook ? [
    ['Verify token', data.has_verify_token ? 'Configured (hidden)' : 'Unconfigured'],
    ['Meta application ID', data.app_id],
    ['WABA subscription', status(verification.subscription)],
    ['Subscription checked', time(verification.subscription_checked_at)],
    ['Subscribed webhook fields', 'Not available'],
    ['Last received change', time(data.events.last_received)],
    ['Last processed change', time(data.events.last_processed)],
    ['Observed changes (30 days)', data.events.received],
    ['Processed changes (30 days)', data.events.processed],
    ['Failed changes (30 days)', data.events.failed],
  ] : details ? [
    ['Phone access and WABA relationship', status(verification.connection)],
    ['Latest connection check', time(verification.checked_at)],
    ['Last successful verification', time(verification.last_verified)],
    ['Meta account data refreshed', time(verification.metadata_at)],
    ['WABA subscription', status(verification.subscription)],
    ['Registration', data.registration_error ? 'Needs attention' : 'No registration error recorded'],
    ['Latest diagnostics', verification.error || '—'],
  ] : [
    ['Registered phone number', verification.phone],
    ['Verified business name', verification.verified_name],
    ['Business display name', verification.business_name],
    ['WhatsApp Business Account ID', data.waba_id],
    ['Phone Number ID', data.phone_number_id],
    ['Graph API version', data.graph_version],
    ['Access token', data.has_access_token ? 'Configured (hidden)' : 'Unconfigured'],
    ['Verify token', data.has_verify_token ? 'Configured (hidden)' : 'Unconfigured'],
    ['Connection status', data.status],
    ['Last successful verification', time(verification.last_verified)],
  ]

  const refresh = async () => {
    if (pending.current) return
    pending.current = true
    setBusy(true)
    setNotice('')
    try {
      const { data: response } = await api.post(base + '/whatsapp/refresh', { subscription: webhook })
      const result = response.verification
      setNotice(webhook ? `Subscription check: ${status(result.subscription)}.` : (result.error || 'Meta verified the connection and returned account details.'))
      router.reload({ only: ['diagnostics'] })
    } catch (error) {
      setNotice(error.response?.data?.message || 'The verification request failed. Try again.')
    } finally {
      pending.current = false
      setBusy(false)
    }
  }

  return <section className="sa-panel">
    <header className="sa-panel__header">
      <h2 className="sa-panel__title">{webhook ? 'Webhook details' : details ? 'Connection diagnostics' : 'Business account details'}</h2>
      <button className="sa-button sa-button--primary" type="button" disabled={!data.configured || busy} onClick={refresh}>
        {busy ? 'Checking…' : webhook ? 'Refresh subscription status' : details ? 'Verify connection' : 'Refresh account details'}
      </button>
    </header>
    {webhook && <div className="sa-panel__body sa-stack-inline">
      <label className="sa-field"><span className="sa-field__label">Callback URL</span>
        <input className="sa-input" readOnly value={data.callback_url} /></label>
      <button type="button" className="sa-button sa-button--ghost" onClick={async () => {
        try { await navigator.clipboard.writeText(data.callback_url); setNotice('Callback URL copied.') }
        catch { setNotice('Select the callback URL field and copy it manually.') }
      }}>Copy callback URL</button>
      <Link className="sa-button sa-button--ghost" href={base + '/operations/webhook-events'}>View recent events</Link>
    </div>}
    {notice && <p className="sa-panel__body" role="status">{notice}</p>}
    {!data.configured && <p className="sa-panel__body">WhatsApp account is not configured.</p>}
    <dl className="sa-panel__body sa-kv">{fields.map(([label, value]) => <div className="sa-kv__item" key={label}>
      <dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{value ?? 'Not available'}</dd>
    </div>)}</dl>
  </section>
}

const time = (value) => value ? formatDate(value, { withTime: true }) : 'Not available'
const status = (value) => ({ verified: 'Verified by Meta', failed: 'Verification failed', unverified: 'Subscription could not be verified', unavailable: 'App ID unavailable' }[value] ?? 'Not yet verified')
