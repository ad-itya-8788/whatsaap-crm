import { useState } from 'react'
import api from '../../api/client.js'
import Icon from '../common/Icon.jsx'
import { errorMessage } from '../../lib/utils.js'
import { useToast } from '../common/ToastProvider.jsx'

export default function RoleManagement({ catalog, onSaved }) {
  const toast = useToast()
  const [draft, setDraft] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const definitions = catalog?.definitions ?? []
  const actions = [['view', 'View'], ['create', 'Create'], ['edit', 'Update'], ['delete', 'Delete'], ['send', 'Send'], ['assign', 'Assign'], ['manage', 'Manage'], ['export', 'Export']]
  const grouped = Object.entries(catalog?.modules ?? {}).map(([key, module]) => ({
    key,
    label: module.label,
    actions: definitions.filter((d) => d.module_key === key),
  })).filter((g) => g.actions.length > 0)

  function open(role = {}) {
    setError('')
    setDraft({ id: role.id, name: role.name ?? '', ownerId: role.owner_id, permission_ids: [...(role.permission_ids ?? [])] })
  }

  function togglePermission(module, permission, checked) {
    setDraft((current) => {
      const ids = new Set(current.permission_ids)
      if (checked) {
        ids.add(permission.id)
        const view = module.actions.find((action) => action.action_key === 'view')
        if (view) ids.add(view.id)
      } else if (permission.action_key === 'view') {
        module.actions.forEach((action) => ids.delete(action.id))
      } else {
        ids.delete(permission.id)
      }
      return { ...current, permission_ids: [...ids] }
    })
  }

  async function save(event) {
    event.preventDefault()
    if (busy || !draft) return
    setBusy(true)
    setError('')
    try {
      const payload = { permission_ids: draft.permission_ids }
      if (!draft.id || draft.ownerId) payload.name = draft.name
      if (draft.id) await api.patch('/api/app/roles/' + draft.id, payload)
      else await api.post('/api/app/roles', payload)
      setDraft(null)
      await onSaved()
      toast.success('Role permissions updated.')
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to save role permissions.'))
    } finally {
      setBusy(false)
    }
  }

  if (!catalog) return (
    <div className="loading-state loading-state--blue loading-state--compact" role="status" aria-label="Loading roles">
      <span className="loading-state__ring"><Icon name="settings" /></span>
      <span className="loading-state__title">Loading Roles</span>
      <span className="loading-state__message">Loading access settings for your team.</span>
    </div>
  )

  return <div className="team-grid">
    <section className="team-card">
      <header className="team-card-head">
        <div>
          <h2>Roles</h2>
          <p className="muted">Create workspace roles and assign permissions granted to this organization.</p>
        </div>
        {catalog.can_create && <button type="button" className="button button-primary" onClick={() => open()}>Create role</button>}
      </header>
      {error && <div className="alert alert-error" role="alert">{error}</div>}
      <div className="table-wrap"><table className="data-table">
        <thead><tr><th>Role</th><th>Permissions</th><th>Members</th><th>Actions</th></tr></thead>
        <tbody>{(catalog.roles || []).map((role) => <tr key={role.id}>
          <td>
            <div style={{display:'grid'}}>
              <strong>{role.name}</strong>
              <span className="muted">{role.description || role.slug}</span>
            </div>
          </td>
          <td>{(role.permission_ids || []).length}</td>
          <td>{role.users_count ?? 0}</td>
          <td><div className="team-actions">
            {catalog.can_manage && role.slug !== 'owner' && <button type="button" className="button button-secondary button-sm" disabled={busy} onClick={() => open(role)}>Configure</button>}
          </div></td>
        </tr>)}</tbody>
      </table></div>
    </section>

    {draft && <form className="team-card team-form" onSubmit={save}>
      <h2>{draft.id ? 'Configure permissions' : 'Create workspace role'}</h2>
      {(!draft.id || draft.ownerId)
        ? <label>Role name <input className="input" required maxLength={100} value={draft.name} onChange={(event) => setDraft({ ...draft, name: event.target.value })} /></label>
        : <p>{draft.name}</p>}
      <p className="muted">For an Inbox viewer, select only View in the Inbox row.</p>
      <div className="table-wrap"><table className="data-table">
        <caption>Module permissions</caption>
        <thead><tr><th scope="col">Module</th>{actions.map(([key, label]) => <th scope="col" key={key}>{label}</th>)}</tr></thead>
        <tbody>{grouped.map((module) => (
          <tr key={module.key}>
            <th scope="row">{module.label}</th>
            {actions.map(([key, label]) => {
              const permission = module.actions.find((action) => action.action_key === key)
              const canSelect = permission && module.actions.some((action) => action.action_key === 'view')
              return <td key={key}>{canSelect ? (
                <input type="checkbox" aria-label={module.label + ' ' + label}
                  checked={draft.permission_ids.includes(permission.id)}
                  onChange={(event) => togglePermission(module, permission, event.target.checked)} />
              ) : <span aria-label="Unavailable">?</span>}</td>
            })}
          </tr>
        ))}</tbody>
      </table></div>
      <div className="team-actions">
        <button className="button button-primary" disabled={busy}>{busy ? 'Saving...' : 'Save permissions'}</button>
        <button type="button" className="button button-secondary" disabled={busy} onClick={() => setDraft(null)}>Cancel</button>
      </div>
    </form>}
  </div>
}
