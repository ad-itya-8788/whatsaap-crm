import { Link, useForm } from '@inertiajs/react'
import AdminForm from '../../components/AdminForm.jsx'

function PlatformForm({ platform }) {
  const form = useForm({ display_name: platform.display_name ?? '' })
  return <AdminForm title="Platform branding" form={form}
    fields={[{ name: 'display_name', label: 'Display name', required: true, maxLength: 120 }]}
    onSubmit={() => form.put('/super-admin/settings')}>
    <p className="sa-muted">This name appears in the CRM navigation.</p>
  </AdminForm>
}

export default function SettingsIndex({ platform }) {
  return <div className="sa-stack">
    {platform ? <PlatformForm platform={platform} /> : (
      <section className="sa-panel" aria-busy="true">
        <div className="sa-panel__header"><h2 className="sa-panel__title">Platform branding</h2></div>
        <div className="sa-panel__body" role="status">Loading settings?</div>
      </section>
    )}
    <section className="sa-panel">
      <div className="sa-panel__header">
        <h2 className="sa-panel__title">Platform access</h2>
        <Link className="sa-button sa-button--ghost" href="/super-admin/roles">Manage global roles</Link>
      </div>
      {platform && <div className="sa-panel__body sa-stack-inline">
        <span className="sa-tag">{platform.environment}</span>
        <span className="sa-tag">{platform.timezone}</span>
      </div>}
    </section>
  </div>
}
