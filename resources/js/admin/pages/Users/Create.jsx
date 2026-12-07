import { router, useForm } from '@inertiajs/react'
import AdminForm from '../../components/AdminForm.jsx'
import Pagination from '../../components/Pagination.jsx'

export default function UserCreate({ organizations, roles, organizationContext }) {
  const base = organizationContext ? `/super-admin/organizations/${organizationContext.id}/users` : '/super-admin/users'
  const form = useForm({ name: '', email: '', role_id: '', organization_id: organizationContext?.id ?? '', password: '', password_confirmation: '', is_active: true })
  const placeholder = { value: '', label: 'Select?' }
  const options = (items) => [placeholder, ...items.map(({ id, name }) => ({ value: id, label: name }))]
  return <AdminForm title="Create workspace member" form={form} submitLabel="Create user"
    onSubmit={() => form.post(base, { onFinish: () => form.reset('password', 'password_confirmation') })}
    fields={[
      { name: 'name', label: 'Name', required: true },
      { name: 'email', label: 'Email', type: 'email', required: true },
      ...(!organizationContext ? [{ name: 'organization_id', label: 'Organization', options: options(organizations.data), required: true }] : []),
      { name: 'role_id', label: 'Role', options: options(roles), required: true },
      { name: 'password', label: 'Initial password', type: 'password', autoComplete: 'new-password', required: true },
      { name: 'password_confirmation', label: 'Confirm password', type: 'password', autoComplete: 'new-password', required: true },
      { name: 'is_active', label: 'Active', type: 'checkbox' },
    ]}>
    {!organizationContext && <Pagination paginator={organizations} onPage={(org_page) => router.get(base + '/create', { org_page }, { preserveState: true })} />}
  </AdminForm>
}
