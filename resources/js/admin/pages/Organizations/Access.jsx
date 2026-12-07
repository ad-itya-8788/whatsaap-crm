import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import AdminForm from '../../components/AdminForm.jsx'
import DataTable from '../../components/DataTable.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import Pagination from '../../components/Pagination.jsx'
import { formatDate, humanize } from '../../utils/format.js'

export default function Access({ organizationContext, tab, entitlements, roles, definitions, invitations }) {
  if (tab === 'roles') return <Roles organization={organizationContext} paginator={roles} definitions={definitions} />
  if (tab === 'invitations') return <section className="sa-panel">
    <header className="sa-panel__header"><h2 className="sa-panel__title">Team invitations</h2></header>
    <DataTable rows={invitations.data} columns={[
      { key: 'label', header: 'Invitation' }, { key: 'role', header: 'Role' },
      { key: 'expires_at', header: 'Expires', render: (item) => formatDate(item.expires_at) },
      { key: 'accepted_at', header: 'Accepted', render: (item) => formatDate(item.accepted_at) },
    ]} caption="Team invitations" />
    <Pagination paginator={invitations} onPage={(page) => router.reload({ data: { page } })} />
  </section>

  return <Entitlements key={organizationContext.id} organization={organizationContext} entitlements={entitlements} tab={tab} />
}

function Roles({ organization, paginator, definitions }) {
  const [editing, setEditing] = useState(null)
  const [deleting, setDeleting] = useState(null)
  const removal = useForm({})
  const url = `/super-admin/organizations/${organization.id}/roles`
  return <div className="sa-stack">
    {editing && <RoleForm key={editing.id ?? 'new'} role={editing} definitions={definitions} url={url} close={() => setEditing(null)} />}
    <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title">Workspace roles</h2>
        <button className="sa-button sa-button--primary" type="button" onClick={() => setEditing({})}>Create role</button></header>
      <DataTable rows={paginator.data} columns={[
        { key: 'name', header: 'Role' },
        { key: 'is_active', header: 'Status', render: (role) => <StatusBadge status={role.is_active ? 'active' : 'inactive'} /> },
        { key: 'actions', header: 'Actions', render: (role) => <div className="sa-stack-inline">
          <button type="button" className="sa-button sa-button--ghost" onClick={() => setEditing(role)}>Edit</button>
          {role.owner_id && <button type="button" className="sa-button sa-button--ghost" onClick={() => setDeleting(role)}>Delete</button>}
        </div> },
      ]} caption="Workspace roles" />
      <Pagination paginator={paginator} onPage={(page) => router.reload({ data: { page } })} />
    </section>
    <ConfirmDialog open={Boolean(deleting)} title="Delete this workspace role?" message="Only unassigned roles can be deleted."
      busy={removal.processing} onCancel={() => setDeleting(null)}
      onConfirm={() => removal.delete(url + '/' + deleting.id, { onFinish: () => setDeleting(null) })} />
    {removal.errors.role && <p role="alert">{removal.errors.role}</p>}
  </div>
}

function RoleForm({ role, definitions, url, close }) {
  const form = useForm({ name: role.name ?? '', permission_ids: role.permission_ids ?? [] })
  return <AdminForm title={role.id ? 'Edit role' : 'Create role'} form={form}
    fields={[{ name: 'name', label: 'Role name', required: true, maxLength: 100, readOnly: role.id && role.owner_id == null }]}
    onSubmit={() => form[role.id ? 'put' : 'post'](role.id ? url + '/' + role.id : url, { onSuccess: close })}>
    <PermissionPicker form={form} definitions={definitions} />
    <button type="button" className="sa-button sa-button--ghost" onClick={close}>Cancel</button>
  </AdminForm>
}

function Entitlements({ organization, entitlements, tab }) {
  const form = useForm({ permission_ids: entitlements.selected_permission_ids })
  return <AdminForm title={tab === 'module-access' ? 'Module access' : 'Workspace permissions'} form={form} fields={[]}
    onSubmit={() => form.put(`/super-admin/organizations/${organization.id}/entitlements`)}>
    <PermissionPicker form={form} definitions={entitlements.definitions} modulesOnly={tab === 'module-access'} />
  </AdminForm>
}

function PermissionPicker({ form, definitions, modulesOnly }) {
  const groups = {}
  for (const item of definitions) {
    const group = groups[item.module_key] ?? []
    group.push(item)
    groups[item.module_key] = group
  }
  const toggle = (ids, enabled) => form.setData('permission_ids', enabled
    ? [...new Set([...form.data.permission_ids, ...ids])]
    : form.data.permission_ids.filter((id) => !ids.includes(id)))

  return <>
    <div className="sa-entitlement-grid">
      {Object.entries(groups).map(([module, definitions]) => <fieldset key={module}>
        <legend>{humanize(module)}</legend>
        {modulesOnly
          ? <label><input type="checkbox" checked={definitions.every((item) => form.data.permission_ids.includes(item.id))}
            onChange={(event) => toggle(definitions.map((item) => item.id), event.target.checked)} /> Enable all actions</label>
          : definitions.map((item) => <label key={item.id}>
            <input type="checkbox" checked={form.data.permission_ids.includes(item.id)}
              onChange={(event) => toggle([item.id], event.target.checked)} /> {item.label || item.key}
          </label>)}
      </fieldset>)}
    </div>
    {form.errors.permission_ids && <p role="alert">{form.errors.permission_ids}</p>}
  </>
}
