import { Link, useForm } from '@inertiajs/react'
import { Search } from 'lucide-react'
import { useState } from 'react'
import AdminForm from '../../components/AdminForm.jsx'
import ConfirmDialog from '../../components/ConfirmDialog.jsx'
import DataTable from '../../components/DataTable.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import Pagination from '../../components/Pagination.jsx'
import { useAdminFilters } from '../../hooks/useAdminFilters.js'

function RecordForm({ record, fields, url, close }) {
  const form = useForm(Object.fromEntries(fields.map(({ name }) => [name, record[name] ?? (name === 'is_active' ? true : '')])))
  const save = () => record.id ? form.put(url + '/' + record.id, { onSuccess: close }) : form.post(url, { onSuccess: close })
  return <AdminForm title={record.id ? 'Edit record' : 'Create record'} form={form} fields={fields} onSubmit={save}>
    <button type="button" className="sa-button sa-button--ghost" onClick={close}>Cancel</button>
  </AdminForm>
}

export default function Directory({ organization, directory, filters, records }) {
  const { filters: values, setFilter, apply } = useAdminFilters(filters)
  const [editing, setEditing] = useState(null)
  const [removing, setRemoving] = useState(null)
  const form = useForm({})
  const contacts = directory === 'contacts'
  const knowledge = directory === 'knowledge'
  const templates = directory === 'templates'
  const broadcasts = directory === 'broadcasts'
  const campaign = templates || broadcasts
  const title = { knowledge: 'Knowledge documents', contacts: 'Contacts', tags: 'Tags', templates: 'Templates', broadcasts: 'Broadcasts' }[directory]
  const recordLabel = { knowledge: 'document', contacts: 'contact', tags: 'tag', templates: 'template draft', broadcasts: 'broadcast draft' }[directory]
  const organizationUrl = '/super-admin/organizations/' + organization.id
  const url = organizationUrl + '/directory/' + directory
  let fields
  if (templates) {
    fields = [
      { name: 'name', label: 'Name', required: true, pattern: '[a-z0-9_]+' },
      { name: 'category', label: 'Category', required: true, options: [
        { value: '', label: 'Select a category' },
        ...['UTILITY', 'MARKETING', 'AUTHENTICATION'].map((value) => ({ value, label: value })),
      ] },
      { name: 'language', label: 'Language code', placeholder: 'en_US', required: true },
      { name: 'body_text', label: 'Body', type: 'textarea', required: true, maxLength: 4096 },
      { name: 'footer_text', label: 'Footer', maxLength: 2048 },
    ]
  } else if (broadcasts) {
    fields = [
      { name: 'name', label: 'Name', required: true, maxLength: 120 },
      { name: 'template_id', label: 'Workspace template ID', type: 'number', min: 1, required: true },
    ]
  } else {
    fields = knowledge ? [
    { name: 'title', label: 'Title', required: true },
    { name: 'content', label: 'Content', type: 'textarea', required: true, maxLength: 100000 },
    { name: 'source', label: 'Source' },
    { name: 'is_active', label: 'Active', type: 'checkbox' },
  ] : [
    { name: 'name', label: 'Name', required: !contacts },
    ...(contacts ? [
      { name: 'phone', label: 'Phone', type: 'tel', required: !editing?.id },
      { name: 'email', label: 'Email', type: 'email' },
      { name: 'company', label: 'Company' },
    ] : [{ name: 'color', label: 'Color', placeholder: '#336699' }]),
  ]
  }
  const columns = [
    ...fields.filter(({ type, name }) => type !== 'textarea' && name !== 'footer_text').map(({ name, label }) => ({
      key: name, header: label,
      ...(name === 'is_active' ? { render: (record) => record.is_active ? 'Active' : 'Inactive' } : {}),
    })),
    ...(campaign ? [{ key: 'id', header: 'ID' }, { key: 'status', header: 'Status', render: (record) => <StatusBadge status={record.status} /> }] : []),
    { key: 'actions', header: 'Actions', render: (record) => {
      if (templates && (record.status !== 'DRAFT' || record.meta_template_id)) return 'Managed in Meta'
      if (broadcasts && record.status !== 'draft') return 'Delivery history'
      return <div className="sa-stack-inline">
      <button className="sa-button sa-button--ghost" onClick={() => setEditing(record)}>Edit</button>
      <button className="sa-button sa-button--ghost" onClick={() => setRemoving(record)}>Delete</button>
    </div> } },
  ]

  return <div className="sa-stack">
    <Link className="sa-panel__link" href={organizationUrl}>{organization.name}</Link>
    {editing && <RecordForm key={editing.id ?? 'new'} record={editing} fields={fields} url={url} close={() => setEditing(null)} />}
    <section className="sa-panel">
      <div className="sa-panel__header">
        <h2 className="sa-panel__title">{title}</h2>
        <button className="sa-button sa-button--primary" onClick={() => setEditing({})}>Create {recordLabel}</button>
      </div>
      {templates && <p className="sa-empty-note">Manage local drafts here. Meta approval and publishing stay in the workspace.</p>}
      {broadcasts && <p className="sa-empty-note">New drafts default to all contacts. Audience selection, scheduling, and sending stay in the workspace.</p>}
      {knowledge && <p className="sa-empty-note">Reindex knowledge from the workspace AI settings after editing documents.</p>}
      <div className="sa-filters" role="search">
        <label className="sa-field sa-field--grow">
          <span className="sa-field__label">Search {directory}</span>
          <span className="sa-search"><Search size={15} aria-hidden="true" />
            <input className="sa-input" type="search" value={values.search || ''}
              onChange={(event) => setFilter('search', event.target.value, { debounce: 300 })} />
          </span>
        </label>
      </div>
      <DataTable columns={columns} rows={records?.data ?? []} loading={!records} emptyTitle={'No ' + directory + ' found'} caption={title} />
      <Pagination paginator={records} onPage={(page) => apply({ page })} />
    </section>
    <ConfirmDialog open={Boolean(removing)} title={'Delete ' + recordLabel + '?'}
      message={campaign ? 'This permanently removes the local draft.' : knowledge ? 'This permanently removes the document and its search index.' : contacts ? 'This permanently removes the contact.' : 'This removes the tag and its assignments from contacts.'}
      busy={form.processing} onCancel={() => setRemoving(null)}
      onConfirm={() => form.delete(url + '/' + removing.id, { onFinish: () => setRemoving(null) })} />
    {form.errors.record && <p role="alert">{form.errors.record}</p>}
  </div>
}
