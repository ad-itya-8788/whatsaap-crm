import { router, useForm } from '@inertiajs/react'
import AdminForm from '../../components/AdminForm.jsx'
import Pagination from '../../components/Pagination.jsx'

export default function UserCreate({ organizations, roles }) {
  const form = useForm({ name: '', email: '', role_id: '', organization_id: '', password: '', password_confirmation: '', is_active: true })
  const placeholder = { value: '', label: 'Select?' }
  const options = (items) => [placeholder, ...items.map(({ id, name }) => ({ value: id, label: name }))]
  return <AdminForm title="Create workspace member" form={form} submitLabel="Create user"
    onSubmit={() => form.post('/super-admin/users', { onFinish: () => form.reset('password', 'password_confirmation') })}
    fields={[
      { name: 'name', label: 'Name', required: true },
      { name: 'email', label: 'Email', type: 'email', required: true },
      { name: 'organization_id', label: 'Organization', options: options(organizations.data), required: true },
      { name: 'role_id', label: 'Role', options: options(roles), required: true },
      { name: 'password', label: 'Initial password', type: 'password', autoComplete: 'new-password', required: true },
      { name: 'password_confirmation', label: 'Confirm password', type: 'password', autoComplete: 'new-password', required: true },
      { name: 'is_active', label: 'Active', type: 'checkbox' },
    ]}>
    <Pagination paginator={organizations} onPage={(org_page) => router.get('/super-admin/users/create', { org_page }, { preserveState: true })} />
  </AdminForm>
}
