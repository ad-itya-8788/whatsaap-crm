import { useForm } from '@inertiajs/react'
import AdminForm from '../../components/AdminForm.jsx'

export default function OrganizationCreate() {
  const form = useForm({ name: '', owner_name: '', owner_email: '', password: '', password_confirmation: '' })
  return <AdminForm title="Create organization" form={form} submitLabel="Create organization"
    onSubmit={() => form.post('/super-admin/organizations', { onFinish: () => form.reset('password', 'password_confirmation') })}
    fields={[
      { name: 'name', label: 'Organization name', required: true },
      { name: 'owner_name', label: 'Owner name', required: true },
      { name: 'owner_email', label: 'Owner email', type: 'email', required: true },
      { name: 'password', label: 'Initial password', type: 'password', autoComplete: 'new-password', required: true },
      { name: 'password_confirmation', label: 'Confirm password', type: 'password', autoComplete: 'new-password', required: true },
    ]} />
}
