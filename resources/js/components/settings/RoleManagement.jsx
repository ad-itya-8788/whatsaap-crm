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
  const grouped = Object.entries(catalog?.modules ?? {}).map(([key, module]) => ({
    key,
    label: module.label,
    actions: definitions.filter((d) => d.module_key === key),
  })).filter((g) => g.actions.length > 0)

  function open(role) {
    setError('')
    setDraft({ id: role.id, name: role.name, slug: role.slug, description: role.description, permission_ids: [...(role.permission_ids ?? [])] })
  }

  function togglePermission(id, checked) {
    setDraft((current) => {
      if (!current) return current
      const ids = new Set(current.permission_ids)
      if (checked) ids.add(id); else ids.delete(id)
      return { ...current, permission_ids: [...ids] }
    })
  }

  function setModule(moduleKey, checked) {
    const ids = grouped.find((g) => g.key === moduleKey)?.actions.map((a) => a.id) ?? []
    setDraft((current) => {
      if (!current) return current
      const next = new Set(current.permission_ids)
      ids.forEach((id) => checked ? next.add(id) : next.delete(id))
      return { ...current, permission_ids: [...next] }
    })
  }

  async function save(event) {
    event.preventDefault()
    if (busy || !draft) return
    setBusy(true)
    setError('')
    try {
      await api.patch('/api/app/roles/' + draft.id, { permission_ids: draft.permission_ids })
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
          <p className="muted">Global roles are created by Super Admin. You can only assign permissions that were granted to this organization.</p>
        </div>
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
            <button type="button" className="button button-secondary button-sm" disabled={busy} onClick={() => open(role)}>Configure</button>
          </div></td>
        </tr>)}</tbody>
      </table></div>
    </section>

    {draft && <form className="team-card team-form" onSubmit={save}>
      <h2>Configure: {draft.name}</h2>
      <p className="muted">Only permissions granted to this organization by Super Admin are shown.</p>
      <div className="team-actions">
        <button type="button" className="button button-secondary button-sm" onClick={() => setDraft({...draft, permission_ids: definitions.map((d) => d.id)})}>Select all granted</button>
        <button type="button" className="button button-secondary button-sm" onClick={() => setDraft({...draft, permission_ids: []})}>Clear</button>
      </div>
      <div className="team-module-options">
        {grouped.map((group) => {
          const allSelected = group.actions.every((a) => draft.permission_ids.includes(a.id))
          return <fieldset key={group.key} style={{border:'1px solid var(--line, #e5e7eb)', borderRadius:12, padding:12, marginBottom:10}}>
            <legend style={{padding:'0 6px'}}>
              <label className="team-module-option" style={{margin:0}}>
                <input type="checkbox" checked={allSelected} onChange={(e) => setModule(group.key, e.target.checked)} />
                <strong>{group.label}</strong>
              </label>
            </legend>
            <div style={{display:'grid', gridTemplateColumns:'repeat(auto-fit,minmax(140px,1fr))', gap:8}}>
              {group.actions.map((action) => (
                <label className="team-module-option" key={action.id}>
                  <input type="checkbox" checked={draft.permission_ids.includes(action.id)} onChange={(e) => togglePermission(action.id, e.target.checked)} />
                  {action.action_key}
                </label>
              ))}
            </div>
          </fieldset>
        })}
      </div>
      <div className="team-actions">
        <button className="button button-primary" disabled={busy}>{busy ? 'Saving...' : 'Save permissions'}</button>
        <button type="button" className="button button-secondary" disabled={busy} onClick={() => setDraft(null)}>Cancel</button>
      </div>
    </form>}
  </div>
}
