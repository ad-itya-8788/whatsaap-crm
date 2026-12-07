import { router } from '@inertiajs/react'
import { useRef, useState } from 'react'
import api from '../../../api/client.js'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'

export default function WorkspaceConnection({ organization, account }) {
  const [open, setOpen] = useState(false)
  const [confirm, setConfirm] = useState(false)
  const [busy, setBusy] = useState(false)
  const [feedback, setFeedback] = useState(null)
  const pending = useRef(false)
  const url = `/super-admin/organizations/${organization.id}/whatsapp`

  const run = async (method, payload) => {
    if (pending.current) return
    pending.current = true
    setBusy(true)
    setFeedback(null)
    try {
      const { data } = await api[method](url, payload)
      setFeedback({ text: data.message })
      setOpen(false)
      setConfirm(false)
      router.reload()
    } catch (error) {
      setConfirm(false)
      setFeedback({ error: true, text: error.response?.data?.message || 'The WhatsApp request could not be completed.',
        fields: error.response?.data?.errors })
    } finally {
      pending.current = false
      setBusy(false)
    }
  }

  return <section className="sa-panel">
    <header className="sa-panel__header">
      <div><h2 className="sa-panel__title">WhatsApp configuration</h2>
        <p className="sa-panel__subtitle">This connection belongs to {organization.name}.</p></div>
      <div className="sa-stack-inline">
        <button type="button" className="sa-button sa-button--primary" disabled={busy || organization.status !== 'active'}
          onClick={() => setOpen((value) => !value)}>{open ? 'Close form' : account ? 'Edit configuration' : 'Add configuration'}</button>
        {account && <button type="button" className="sa-button sa-button--ghost" disabled={busy} onClick={() => setConfirm(true)}>Disconnect</button>}
      </div>
    </header>
    {feedback && <div className="sa-panel__body" role={feedback.error ? 'alert' : 'status'}>{feedback.text}</div>}
    {open && <form className="sa-panel__body sa-stack" onSubmit={(event) => {
      event.preventDefault()
      void run('post', Object.fromEntries(new FormData(event.currentTarget)))
    }}>
      {[
        ['waba_id', 'WhatsApp Business Account ID', 'text', account?.waba_id, 25],
        ['phone_number_id', 'Phone Number ID', 'text', account?.phone_number_id, 25],
        ['access_token', 'Access token', 'password', '', 4096],
        ['verify_token', 'Webhook verify token', 'password', '', 255],
      ].map(([name, label, type, value, maxLength]) => <label className="sa-field" key={name}>
        <span className="sa-field__label">{label}</span>
        <input className="sa-input" name={name} type={type} defaultValue={value || ''} maxLength={maxLength}
          autoComplete="off" inputMode={type === 'text' ? 'numeric' : undefined} pattern={type === 'text' ? '[0-9]{1,25}' : undefined}
          required={type === 'text' || (name === 'access_token' && !account)} />
        {feedback?.fields?.[name]?.[0] && <span role="alert">{feedback.fields[name][0]}</span>}
      </label>)}
      {account && <p className="sa-muted">Leave the token fields blank to keep their saved values.</p>}
      <div><button className="sa-button sa-button--primary" disabled={busy}>{busy ? 'Verifying…' : 'Verify and save'}</button></div>
    </form>}
    <ConfirmDialog open={confirm} title="Disconnect WhatsApp?"
      message="This removes the local configuration and pauses active sends. Your Meta account remains available."
      busy={busy} onCancel={() => setConfirm(false)} onConfirm={() => void run('delete')} />
  </section>
}
