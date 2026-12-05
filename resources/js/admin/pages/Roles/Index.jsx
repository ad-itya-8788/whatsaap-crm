import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import AdminForm from '../../components/AdminForm.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import DataTable from '../../components/DataTable.jsx'
import Pagination from '../../components/Pagination.jsx'

function RoleForm({ role, modules, close }) {
  const form = useForm({ name: role?.name ?? '', description: role?.description ?? '', module_access: role?.module_access ?? [], is_active: role?.is_active ?? true })
  const save = () => role ? form.put(`/super-admin/roles/${role.id}`, { onSuccess: close }) : form.post('/super-admin/roles', { onSuccess: close })
  return <AdminForm title={role ? 'Edit role' : 'Create role'} form={form} onSubmit={save} fields={[
    { name: 'name', label: 'Name', required: true },
    { name: 'description', label: 'Description' },
    ...(!role?.is_system ? [{ name: 'is_active', label: 'Active', type: 'checkbox' }] : []),
  ]}>
    <fieldset><legend>Modules</legend>
      {modules.map(({ key, label }) => <label className="sa-stack-inline" key={key}>
        <input type="checkbox" checked={form.data.module_access.includes(key)}
          onChange={(event) => form.setData('module_access', event.target.checked ? [...form.data.module_access, key] : form.data.module_access.filter((item) => item !== key))} />
        {label}
      </label>)}
    </fieldset>
    <button className="sa-button sa-button--ghost" type="button" onClick={close}>Cancel</button>
  </AdminForm>
}

export default function RolesIndex({ roles, modules }) {
  const [editing, setEditing] = useState(null)
  const [removing, setRemoving] = useState(null)
  const form = useForm({})
  const columns = [
    { key: 'name', header: 'Role' },
    { key: 'description', header: 'Description' },
    { key: 'users_count', header: 'Users' },
    { key: 'actions', header: 'Actions', render: (role) => <div className="sa-stack-inline">
      {role.slug !== 'super_admin' && <button className="sa-button sa-button--ghost" onClick={() => setEditing(role)}>Edit</button>}
      {!role.is_system && !['owner', 'super_admin', 'agent', 'viewer'].includes(role.slug) && !role.users_count &&
        <button className="sa-button sa-button--ghost" onClick={() => setRemoving(role)}>Delete</button>}
    </div> },
  ]
  return <div className="sa-stack">
    <div><button className="sa-button sa-button--primary" onClick={() => setEditing({})}>Create role</button></div>
    {editing && <RoleForm key={editing.id ?? 'new'} role={editing.id ? editing : null} modules={modules} close={() => setEditing(null)} />}
    <DataTable columns={columns} rows={roles?.data ?? []} loading={!roles} caption="Global roles" emptyTitle="No global roles" />
    <Pagination paginator={roles} onPage={(page) => router.get('/super-admin/roles', { page })} />
    <ConfirmDialog open={Boolean(removing)} title="Delete role?" message="This permanently removes the role and its permission assignments."
      busy={form.processing} onCancel={() => setRemoving(null)}
      onConfirm={() => form.delete(`/super-admin/roles/${removing.id}`, { onFinish: () => setRemoving(null) })} />
    {form.errors.role && <p role="alert">{form.errors.role}</p>}
  </div>
}
