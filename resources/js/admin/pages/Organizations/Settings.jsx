import { useState } from 'react'
import { useForm } from '@inertiajs/react'
import AdminForm from '../../components/AdminForm.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import { formatDate } from '../../utils/format.js'

export default function Settings({ organization }) {
  return <OrganizationSettings key={`${organization.id}:${organization.status}:${organization.name}`} organization={organization} />
}

function OrganizationSettings({ organization }) {
  const [action, setAction] = useState(null)
  const inactive = organization.status !== 'active'
  const url = `/super-admin/organizations/${organization.id}`
  const info = useForm({ name: organization.name })
  const state = useForm({ status: '', suspended_reason: '' })
  const actions = inactive ? [['active', 'Activate organization']] : [['suspended', 'Suspend organization']]
  if (organization.status !== 'archived') actions.push(['archived', 'Archive organization'])

  return <div className="sa-stack">
    <AdminForm title="General information" form={info} onSubmit={() => info.put(url)}
      fields={[{ name: 'name', label: 'Organization name', required: true, maxLength: 120 }]} />
    <section className="sa-panel" id="danger-zone">
      <header className="sa-panel__header"><h2 className="sa-panel__title">Account management</h2></header>
      <div className="sa-panel__body sa-stack">
        {inactive ? <p>Access disabled since {formatDate(organization.suspended_at)}. {organization.suspended_reason}</p>
          : <label className="sa-field"><span className="sa-field__label">Reason for disabling access</span>
            <input className="sa-input" value={state.data.suspended_reason} maxLength={500}
              onChange={(event) => state.setData('suspended_reason', event.target.value)} /></label>}
        <div className="sa-stack-inline">{actions.map(([status, label]) =>
          <button key={status} type="button" className={`sa-button sa-button--${status === 'active' ? 'primary' : 'danger'}`}
            onClick={() => { state.setData('status', status); setAction(label) }}>{label}</button>)}</div>
        {Object.values(state.errors).map((error) => <p role="alert" key={error}>{error}</p>)}
      </div>
    </section>
    <ConfirmDialog open={Boolean(action)} title={action ? action + '?' : ''}
      message={state.data.status === 'active' ? 'Workspace members will be able to sign in again.' : 'This disables access to the workspace while preserving its records.'}
      busy={state.processing} onCancel={() => setAction(null)} onConfirm={() => state.put(url, { onSuccess: () => setAction(null) })} />
  </div>
}
