import { Link, useForm } from '@inertiajs/react'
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

export default function Directory({ organization, directory, records }) {
  const { apply } = useAdminFilters()
  const [editing, setEditing] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [preview, setPreview] = useState(null)
  const form = useForm({})
  const sync = useForm({})
  const contacts = directory === 'contacts'
  const knowledge = directory === 'knowledge'
  const templates = directory === 'templates'
  const broadcasts = directory === 'broadcasts'
  const quickReplies = directory === 'quick-replies'
  const campaign = templates || broadcasts
  const title = { knowledge: 'Knowledge documents', contacts: 'Contacts', tags: 'Tags', templates: 'Templates', broadcasts: 'Broadcasts', 'quick-replies': 'Quick Replies' }[directory]
  const recordLabel = { knowledge: 'document', contacts: 'contact', tags: 'tag', templates: 'template draft', broadcasts: 'broadcast draft', 'quick-replies': 'quick reply' }[directory]
  const organizationUrl = '/super-admin/organizations/' + organization.id
  const url = organizationUrl + '/directory/' + directory
  let fields
  if (quickReplies) {
    fields = [
      { name: 'title', label: 'Title', required: true, maxLength: 255 },
      { name: 'body', label: 'Message', type: 'textarea', required: true, maxLength: 5000 },
    ]
  } else if (templates) {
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
      const editable = (!templates || (record.status === 'DRAFT' && !record.meta_template_id)) && (!broadcasts || record.status === 'draft')
      return <div className="sa-stack-inline">
      {templates && <button type="button" className="sa-button sa-button--ghost" onClick={() => setPreview(record)}>Preview</button>}
      {broadcasts && <Link className="sa-button sa-button--ghost" href={`${organizationUrl}/broadcasts/${record.id}/recipients`}>Recipients</Link>}
      {editable && <button type="button" className="sa-button sa-button--ghost" onClick={() => setEditing(record)}>Edit</button>}
      {(editable || broadcasts) && <button type="button" className="sa-button sa-button--ghost" onClick={() => setRemoving(record)}>Delete</button>}
    </div> } },
  ]

  return <div className="sa-stack">
    <Link className="sa-panel__link" href={organizationUrl}>{organization.name}</Link>
    {editing && <RecordForm key={editing.id ?? 'new'} record={editing} fields={fields} url={url} close={() => setEditing(null)} />}
    <section className="sa-panel">
      <div className="sa-panel__header">
        <h2 className="sa-panel__title">{title}</h2>
        <div className="sa-stack-inline">
          {templates && <button type="button" className="sa-button sa-button--ghost" disabled={sync.processing}
            onClick={() => sync.post(organizationUrl + '/templates/sync', { preserveScroll: true })}>Sync from Meta</button>}
          <button className="sa-button sa-button--primary" onClick={() => setEditing({})}>Create {recordLabel}</button>
        </div>
      </div>
      {sync.errors.sync && <p role="alert">{sync.errors.sync}</p>}
      {preview && <section className="sa-panel__body">
        <h3>{preview.name}</h3><p style={{ whiteSpace: 'pre-wrap' }}>{preview.body_text}</p>
        {preview.footer_text && <p className="sa-muted">{preview.footer_text}</p>}
        <button type="button" className="sa-button sa-button--ghost" onClick={() => setPreview(null)}>Close preview</button>
      </section>}
      {broadcasts && <p className="sa-empty-note">New drafts default to all contacts. Audience selection, scheduling, and sending stay in the workspace.</p>}
      {knowledge && <p className="sa-empty-note">Reindex knowledge from the workspace AI settings after editing documents.</p>}
      <DataTable columns={columns} rows={records?.data ?? []} loading={!records} emptyTitle={'No ' + directory + ' found'} caption={title} />
      <Pagination paginator={records} onPage={(page) => apply({ page })} />
    </section>
    <ConfirmDialog open={Boolean(removing)} title={'Delete ' + recordLabel + '?'}
      message={campaign ? 'Pending messages will be cancelled. Delivery history stays available in Message Queue.' : knowledge ? 'This permanently removes the document and its search index.' : contacts ? 'This permanently removes the contact.' : quickReplies ? 'This permanently removes the workspace quick reply.' : 'This removes the tag and its assignments from contacts.'}
      busy={form.processing} onCancel={() => setRemoving(null)}
      onConfirm={() => form.delete(url + '/' + removing.id, { onFinish: () => setRemoving(null) })} />
    {form.errors.record && <p role="alert">{form.errors.record}</p>}
  </div>
}
