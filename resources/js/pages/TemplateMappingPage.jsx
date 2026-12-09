import { useState } from 'react'
import { Head } from '@inertiajs/react'

export default function TemplateMappingPage({ mappings }) {
  const [selectedId, setSelectedId] = useState('')
  const selected = mappings.find((mapping) => String(mapping.id) === selectedId)

  return (
    <>
      <Head title="Template Mapping" />
      <section className="card settings-panel">
        <h1>Template Mapping</h1>
        {mappings.length === 0 ? (
          <p className="muted">No template mappings have been configured in this workspace.</p>
        ) : (
          <>
            <label className="field-label" htmlFor="template-mapping">Mapping name (enquiry type)</label>
            <select
              className="input"
              id="template-mapping"
              value={selectedId}
              onChange={(event) => setSelectedId(event.target.value)}
            >
              <option value="">Select a mapping</option>
              {mappings.map((mapping) => (
                <option key={mapping.id} value={mapping.id}>
                  {mapping.enquiry_type} · {mapping.template_name} · {mapping.template_language}
                  {mapping.api_key_name ? ` · ${mapping.api_key_name}` : ''}
                  {mapping.is_active ? '' : ' (Inactive)'}
                </option>
              ))}
            </select>
            {selected && (
              <dl>
                <dt>Mapping name</dt>
                <dd>{selected.enquiry_type}</dd>
                <dt>WhatsApp template</dt>
                <dd>{selected.template_name} ({selected.template_language})</dd>
                <dt>Template message</dt>
                <dd style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>
                  {selected.template_body || 'No message text available.'}
                </dd>
              </dl>
            )}
          </>
        )}
      </section>
    </>
  )
}
