import { useSearchParams } from '../lib/navigation.js'
import { useCallback, useEffect, useState } from 'react'
import api, { getCachedApiResponse } from '../api/client.js'
import PageHeader from '../components/common/PageHeader.jsx'
import Icon from '../components/common/Icon.jsx'
import ConfirmDialog from '../components/common/ConfirmDialog.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { PresenceDot, useMemberPresence } from '../components/common/MemberPresence.jsx'
import RoleManagement from '../components/settings/RoleManagement.jsx'
import TeamInvitations from '../components/settings/TeamInvitations.jsx'
import { errorMessage, extractList, extractPaginator, relativeTime } from '../lib/utils.js'

const blankCreate = { name: '', email: '', password: '', password_confirmation: '', role_id: '' }
const blankEdit = { name: '', email: '', role_id: '', password: '', password_confirmation: '', is_active: true }

function countLoader(tone) {
  return (
    <span className={`count-dots tone-${tone}`} role="status" aria-label="Loading count">
      <span /><span /><span />
    </span>
  )
}

export default function TeamPage() {
  const { user, refresh } = useAuth()
  const presence = useMemberPresence()
  const toast = useToast()
  const isOwner = String(user?.role || '').toLowerCase() === 'owner'
  const canManage = Boolean(user)
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'roles' && isOwner ? 'roles' : 'members'
  const setTab = (next) => setParams(next === 'roles' ? { tab: 'roles' } : {}, { replace: true })
  const rolesReady = user?.role_id != null
  const cachedCatalog = getCachedApiResponse('/api/app/roles')
  const initialUserParams = { search: undefined, role_id: undefined, page: 1, per_page: 15 }
  const cachedUsers = getCachedApiResponse('/api/app/users', { params: initialUserParams })
  const [rolesError, setRolesError] = useState('')
  const [rolesAttempt, setRolesAttempt] = useState(0)
  const [catalog, setCatalog] = useState(() => cachedCatalog?.data ?? null)
  const allRoles = catalog?.roles ?? []
  const roles = allRoles.filter((role) => role.slug !== 'owner')
  const loadRoles = useCallback(async (signal) => {
    setRolesError('')
    const cached = getCachedApiResponse('/api/app/roles')
    if (cached) setCatalog(cached.data)
    const { data } = await api.get('/api/app/roles', { signal })
    if (!signal?.aborted) setCatalog(data)
  }, [])
  useEffect(() => {
    if (!isOwner || !rolesReady) return undefined
    const controller = new AbortController()
    loadRoles(controller.signal).catch((error) => {
      if (!controller.signal.aborted && error.code !== 'ERR_CANCELED') setRolesError(errorMessage(error, 'Unable to load roles.'))
    })
    return () => controller.abort()
  }, [isOwner, rolesReady, loadRoles, rolesAttempt])
  const [users, setUsers] = useState(() => extractList(cachedUsers?.data))
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [roleFilter, setRoleFilter] = useState('')
  const [page, setPage] = useState(1)
  const [paginator, setPaginator] = useState(() => cachedUsers
    ? extractPaginator(cachedUsers.data)
    : { currentPage: 1, lastPage: 1, total: 0 })
  const [summary, setSummary] = useState(() => cachedUsers?.data?.summary ?? null)
  const [loading, setLoading] = useState(() => !cachedUsers)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [showCreate, setShowCreate] = useState(false)
  const [createForm, setCreateForm] = useState({ ...blankCreate, role_id: roles.find((role) => role.slug === 'agent')?.id ?? '' })
  const [editId, setEditId] = useState(null)
  const [editForm, setEditForm] = useState(blankEdit)
  const [deactivationTarget, setDeactivationTarget] = useState(null)
  const [transferTarget, setTransferTarget] = useState(null)
  const [showInvite, setShowInvite] = useState(false)
  const [openMenuId, setOpenMenuId] = useState(null)
  const [menuPosition, setMenuPosition] = useState(null)

  const loadUsers = useCallback(async (signal) => {
    const requestParams = {
      search: debouncedSearch || undefined,
      role_id: roleFilter || undefined,
      page,
      per_page: 15,
    }
    const cached = getCachedApiResponse('/api/app/users', { params: requestParams })
    if (cached) {
      const list = extractList(cached.data)
      const pageInfo = extractPaginator(cached.data)
      setUsers(list)
      setPaginator(pageInfo)
      setSummary(cached.data.summary ?? {
        total: pageInfo.total,
        active: list.filter((member) => member.is_active !== false).length,
        owners: list.filter((member) => member.assigned_role?.slug === 'owner').length,
        agents: list.filter((member) => member.assigned_role?.slug === 'agent').length,
      })
    }
    setLoading(!cached)
    setError('')
    try {
      const { data } = await api.get('/api/app/users', { params: requestParams, signal })
      if (signal?.aborted) return
      const list = extractList(data)
      const pageInfo = extractPaginator(data)
      setUsers(list)
      setPaginator(pageInfo)
      setSummary(data.summary ?? {
        total: pageInfo.total,
        active: list.filter((member) => member.is_active !== false).length,
        owners: list.filter((member) => member.assigned_role?.slug === 'owner').length,
        agents: list.filter((member) => member.assigned_role?.slug === 'agent').length,
      })
    } catch (requestError) {
      if (!signal?.aborted && requestError.code !== 'ERR_CANCELED') {
        setError(errorMessage(requestError, 'Unable to load team members.'))
      }
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [debouncedSearch, roleFilter, page])

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search)
      setPage(1)
    }, 300)
    return () => clearTimeout(timer)
  }, [search])

  useEffect(() => {
    if (!canManage) return undefined
    const controller = new AbortController()
    loadUsers(controller.signal)
    return () => controller.abort()
  }, [canManage, loadUsers])

  useEffect(() => {
    const close = () => {
      setOpenMenuId(null)
      setMenuPosition(null)
    }
    const closeMenu = (event) => {
      if (!(event.target instanceof Element) || !event.target.closest('.team-row-menu-wrap')) close()
    }
    const closeOnEscape = (event) => { if (event.key === 'Escape') close() }
    document.addEventListener('mousedown', closeMenu)
    document.addEventListener('keydown', closeOnEscape)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    return () => {
      document.removeEventListener('mousedown', closeMenu)
      document.removeEventListener('keydown', closeOnEscape)
      window.removeEventListener('scroll', close, true)
      window.removeEventListener('resize', close)
    }
  }, [])

  const changeRoleFilter = (value) => {
    setRoleFilter(value)
    setPage(1)
  }

  const startCreate = () => {
    setShowCreate(true)
    setEditId(null)
    setCreateForm({ ...blankCreate, role_id: roles.find((role) => role.slug === 'agent')?.id ?? '' })
    setError('')
    setNotice('')
  }

  const create = async (event) => {
    event.preventDefault()
    if (!createForm.name.trim() || !createForm.email.trim() || !createForm.password) {
      setError('Name, email and password are required.')
      return
    }
    if (createForm.password !== createForm.password_confirmation) {
      setError('Passwords do not match.')
      return
    }
    setSaving(true)
    setError('')
    setNotice('')
    try {
      const { data } = await api.post('/api/app/users', {
        name: createForm.name.trim(),
        email: createForm.email.trim(),
        password: createForm.password,
        password_confirmation: createForm.password_confirmation,
        role_id: createForm.role_id,
      })
      const sent = data.welcome_email_sent === true
      setNotice(sent ? `Team member created. Welcome email sent to ${data.email}.` : 'Team member created.')
      if (sent) toast.success('Team member created and welcome email sent.')
      setShowCreate(false)
      setCreateForm({ ...blankCreate, role_id: roles.find((role) => role.slug === 'agent')?.id ?? '' })
      await loadUsers()
      if (!sent) {
        const warning = 'The account was created, but the welcome email could not be sent. The member can request a new link using Forgot password.'
        setError((current) => current || warning)
        toast.error(warning)
      }
    } catch (requestError) {
      const message = errorMessage(requestError, 'Unable to create the team member.')
      setError(message)
      toast.error(message)
    } finally {
      setSaving(false)
    }
  }

  const startEdit = (member) => {
    setOpenMenuId(null)
    setMenuPosition(null)
    setEditId(member.id)
    setShowCreate(false)
    setEditForm({
      name: member.name || '',
      email: member.email || '',
      role_id: member.role_id,
      password: '',
      password_confirmation: '',
      is_active: member.is_active !== false,
    })
    setError('')
    setNotice('')
  }

  const toggleActionsMenu = (member, event) => {
    if (openMenuId === member.id) {
      setOpenMenuId(null)
      setMenuPosition(null)
      return
    }
    const rect = event.currentTarget.getBoundingClientRect()
    const menuHeight = 44
    const top = rect.bottom + menuHeight <= window.innerHeight - 8
      ? rect.bottom + 4
      : Math.max(8, rect.top - menuHeight - 4)
    const right = Math.max(8, Math.min(window.innerWidth - rect.right, window.innerWidth - 192))
    setMenuPosition({ top: `${top}px`, right: `${right}px` })
    setOpenMenuId(member.id)
  }

  const toggleActive = (checked, member) => {
    if (!checked) {
      setDeactivationTarget(member)
      return
    }
    setEditForm((current) => ({ ...current, is_active: true }))
  }

  const confirmDeactivation = () => {
    setEditForm((current) => ({ ...current, is_active: false }))
    setDeactivationTarget(null)
  }

  const transferOwnership = async () => {
    setSaving(true)
    try {
      await api.post(`/api/app/users/${transferTarget.id}/transfer-ownership`)
      setTransferTarget(null)
      await refresh()
      await loadUsers()
      toast.success('Ownership transferred.')
    } catch (requestError) {
      toast.error(errorMessage(requestError, 'Unable to transfer ownership.'))
    } finally {
      setSaving(false)
    }
  }

  const update = async (event) => {
    event.preventDefault()
    if (!editForm.name.trim() || !editForm.email.trim()) {
      setError('Name and email are required.')
      return
    }
    if (editForm.password && editForm.password !== editForm.password_confirmation) {
      setError('Passwords do not match.')
      return
    }
    setSaving(true)
    setError('')
    setNotice('')
    const payload = {
      name: editForm.name.trim(),
      email: editForm.email.trim(),
      role_id: editForm.role_id,
      is_active: editForm.is_active,
    }
    if (editForm.password) {
      payload.password = editForm.password
      payload.password_confirmation = editForm.password_confirmation
    }
    try {
      await api.patch(`/api/app/users/${editId}`, payload)
      setNotice('Team member updated.')
      toast.success('Team member updated.')
      setEditId(null)
      await loadUsers()
    } catch (requestError) {
      const current = users.find((member) => member.id === editId)
      setEditForm((formState) => ({
        ...formState,
        is_active: current ? current.is_active !== false : formState.is_active,
      }))
      const message = errorMessage(requestError, 'Unable to update the team member.')
      setError(message)
      toast.error(message)
    } finally {
      setSaving(false)
    }
  }

  const title = <span className="tm-page-title"><Icon name="users" size={22} /><span>Team</span></span>
  const roleOptions = allRoles.length
    ? allRoles
    : users.reduce((items, member) => {
      const role = member.assigned_role
      return role && !items.some((item) => item.id === role.id) ? [...items, role] : items
    }, [])
  const summaryCards = [
    { label: 'Total members', value: summary?.total, icon: 'users', tone: 'primary' },
    { label: 'Active members', value: summary?.active, icon: 'checkCircle', tone: 'success' },
    { label: 'Owners', value: summary?.owners, icon: 'shield', tone: 'warning' },
    { label: 'Agents', value: summary?.agents, icon: 'user', tone: 'info' },
  ]

  if (!canManage) {
    return (
      <>
        <PageHeader title={title} subtitle="Manage the people who work in this workspace." />
        <div className="card team-empty"><Icon name="shield" size={28} /><p>Only admins and owners can manage team members.</p></div>
      </>
    )
  }

  return (
    <>
      <PageHeader
        title={title}
        subtitle="Manage team members, roles, invitations, and workspace access."
        actions={isOwner && rolesReady && tab === 'members' && <div className="tm-header-actions">
          <button type="button" className="button button-secondary" onClick={startCreate}><Icon name="user" size={15} /> Add member</button>
          <button type="button" className="button button-primary" onClick={() => setShowInvite(true)}><Icon name="mail" size={15} /> Invite member</button>
        </div>}
      />

      <section className="tm-summary" aria-label="Team overview" aria-busy={loading}>
        {summaryCards.map((card) => (
          <article className="tm-summary-card" key={card.label}>
            <span className={`tm-summary-icon tone-${card.tone}`}><Icon name={card.icon} size={18} /></span>
            <div className="tm-summary-copy">
              <span className="tm-summary-label">{card.label}</span>
              <strong className="tm-summary-value">
                {card.value === undefined || card.value === null
                  ? loading ? <span className="count-value">{countLoader(card.tone)}</span> : '—'
                  : <span className="count-value">{card.value}</span>}
              </strong>
            </div>
          </article>
        ))}
      </section>

      {isOwner && (
        <nav className="tm-tabs" aria-label="Team sections">
          <button type="button" className={`tm-tab ${tab === 'members' ? 'is-active' : ''}`} aria-pressed={tab === 'members'} onClick={() => setTab('members')}>
            <Icon name="users" size={15} /> Members
          </button>
          <button type="button" className={`tm-tab ${tab === 'roles' ? 'is-active' : ''}`} aria-pressed={tab === 'roles'} onClick={() => setTab('roles')}>
            <Icon name="shield" size={15} /> Role management
          </button>
        </nav>
      )}
      {isOwner && tab === 'roles' ? (rolesReady
        ? <>
          {rolesError && <div className="alert alert-error" role="alert">
            {rolesError} <button type="button" className="button button-sm button-secondary" onClick={() => setRolesAttempt((attempt) => attempt + 1)}>Retry</button>
          </div>}
          {(!rolesError || catalog) && <RoleManagement catalog={catalog} onSaved={async () => { await loadRoles(); await loadUsers() }} />}
        </>
        : <div className="alert alert-info" role="status">Role management requires the database role migration. Your Owner access is active.</div>) : <>
      {error && <div className="alert alert-error">{error}</div>}
      {notice && <div className="alert alert-success">{notice}</div>}

      {showCreate && (
        <section className="team-card team-form">
          <header className="panel-header">
            <h2>New team member</h2>
            <button type="button" className="icon-button" onClick={() => setShowCreate(false)} aria-label="Close form" title="Close form"><Icon name="close" size={18} /></button>
          </header>
          <form onSubmit={create}>
            <div className="form-grid">
              <div className="field">
                <label className="field-label" htmlFor="team-create-name">Name</label>
                <input id="team-create-name" className="input" required value={createForm.name} onChange={(event) => setCreateForm({ ...createForm, name: event.target.value })} />
              </div>
              <div className="field">
                <label className="field-label" htmlFor="team-create-email">Email</label>
                <input id="team-create-email" className="input" type="email" required value={createForm.email} onChange={(event) => setCreateForm({ ...createForm, email: event.target.value })} />
              </div>
              <div className="field">
                <label className="field-label" htmlFor="team-create-role">Role</label>
                <select id="team-create-role" className="select" required value={createForm.role_id} onChange={(event) => setCreateForm({ ...createForm, role_id: event.target.value })}>
                  <option value="">Select a role</option>{roles.map((role) => <option key={role.id} value={role.id}>{role.name}</option>)}
                </select>
              </div>
              <div className="field">
                <label className="field-label" htmlFor="team-create-password">Password</label>
                <input id="team-create-password" className="input" type="password" autoComplete="new-password" required value={createForm.password} onChange={(event) => setCreateForm({ ...createForm, password: event.target.value })} />
              </div>
              <div className="field">
                <label className="field-label" htmlFor="team-create-confirm">Confirm password</label>
                <input id="team-create-confirm" className="input" type="password" autoComplete="new-password" required value={createForm.password_confirmation} onChange={(event) => setCreateForm({ ...createForm, password_confirmation: event.target.value })} />
              </div>
            </div>
            <details className="team-welcome-preview">
              <summary>Preview welcome email</summary>
              <p><strong>Subject:</strong> Your Aayojan AI Ping account is ready</p>
              <p><strong>To:</strong> {createForm.email.trim() || 'Member email address'}</p>
              <p>Welcome, {createForm.name.trim() || 'team member'}</p>
              <p>A team administrator created your Aayojan AI Ping account. Choose your own password to sign in.</p>
              <span className="team-welcome-preview-cta">Set your password</span>
            </details>
            <div className="tm-form-actions">
              <button type="submit" className="button button-primary" disabled={saving}>{saving ? 'Creating...' : 'Create member'}</button>
              <button type="button" className="button button-secondary" onClick={() => setShowCreate(false)}>Cancel</button>
            </div>
          </form>
        </section>
      )}

      <div className="tm-page-body">
        <section className="team-card tm-members-card">
          <div className="tm-toolbar">
            <div className="tm-filters">
              <div className="search-wrap search-wide tm-search">
                <Icon name="search" size={16} />
                <input
                  className="input search-input"
                  type="search"
                  aria-label="Search team members"
                  placeholder="Search name or email..."
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                />
              </div>
              <select className="select tm-role-filter" aria-label="Filter by role" value={roleFilter} onChange={(event) => changeRoleFilter(event.target.value)}>
                <option value="">All roles</option>
                {roleOptions.map((role) => <option key={role.id} value={role.id}>{role.name}</option>)}
              </select>
            </div>
            <span className="tm-total"><strong>{loading && !users.length ? '—' : paginator.total}</strong> members</span>
          </div>
          <div className="table-wrap">
            <table className="data-table tm-table">
              <thead>
                <tr><th>Member</th><th>Email</th><th>Role</th><th>Status</th><th>Last activity</th><th className="tm-actions-head">Actions</th></tr>
              </thead>
              <tbody>
                {users.map((member) => {
                  const canEdit = isOwner && rolesReady && (member.id === user.id || member.assigned_role?.slug !== 'owner')
                  const canTransfer = isOwner && rolesReady && member.assigned_role?.slug !== 'owner' && member.is_active
                  return editId === member.id ? (
                    <tr key={member.id} className="team-edit-row">
                      <td colSpan="6">
                        <form className="team-form" onSubmit={update}>
                          <div className="form-grid">
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-name-${member.id}`}>Name</label>
                              <input id={`team-edit-name-${member.id}`} className="input" required value={editForm.name} onChange={(event) => setEditForm({ ...editForm, name: event.target.value })} />
                            </div>
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-email-${member.id}`}>Email</label>
                              <input id={`team-edit-email-${member.id}`} className="input" type="email" required value={editForm.email} onChange={(event) => setEditForm({ ...editForm, email: event.target.value })} />
                            </div>
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-role-${member.id}`}>Role</label>
                              <select id={`team-edit-role-${member.id}`} className="select" value={editForm.role_id} disabled={Number(user?.id) === Number(member.id)} onChange={(event) => setEditForm({ ...editForm, role_id: event.target.value })}>
                                {member.assigned_role?.slug === 'owner' && <option value={member.role_id}>Owner</option>}{roles.map((role) => <option key={role.id} value={role.id}>{role.name}</option>)}
                              </select>
                            </div>
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-password-${member.id}`}>New password (optional)</label>
                              <input id={`team-edit-password-${member.id}`} className="input" type="password" autoComplete="new-password" value={editForm.password} onChange={(event) => setEditForm({ ...editForm, password: event.target.value })} />
                            </div>
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-confirm-${member.id}`}>Confirm password</label>
                              <input id={`team-edit-confirm-${member.id}`} className="input" type="password" autoComplete="new-password" value={editForm.password_confirmation} onChange={(event) => setEditForm({ ...editForm, password_confirmation: event.target.value })} />
                            </div>
                            <div className="field">
                              <label className="field-label" htmlFor={`team-edit-active-${member.id}`}>Active</label>
                              <input id={`team-edit-active-${member.id}`} type="checkbox" checked={editForm.is_active} disabled={Number(user?.id) === Number(member.id)} onChange={(event) => toggleActive(event.target.checked, member)} />
                            </div>
                          </div>
                          <div className="tm-form-actions">
                            <button type="submit" className="button button-sm button-primary" disabled={saving}>{saving ? 'Saving...' : 'Save'}</button>
                            <button type="button" className="button button-sm button-secondary" onClick={() => setEditId(null)}>Cancel</button>
                          </div>
                        </form>
                      </td>
                    </tr>
                  ) : (
                    <tr key={member.id} className={member.is_active === false ? 'is-inactive' : ''}>
                      <td>
                        <div className="tm-member">
                          <span className="tm-avatar" aria-hidden="true">{(member.name || '?').trim().slice(0, 2).toUpperCase()}</span>
                          <span className="tm-member-name"><PresenceDot member={presence[member.id]} /><strong>{member.name || 'Unnamed member'}</strong>{Number(user?.id) === Number(member.id) && <span className="tm-you">you</span>}</span>
                        </div>
                      </td>
                      <td className="tm-email">{member.email}</td>
                      <td><span className={`role-badge role-${String(member.assigned_role?.slug || '').toLowerCase()}`}>{member.assigned_role?.name || '—'}</span></td>
                      <td><span className={`tm-status ${member.is_active === false ? 'is-inactive' : 'is-active'}`}><span /> {member.is_active === false ? 'Inactive' : 'Active'}</span></td>
                      <td className="tm-activity">{member.last_seen_at ? relativeTime(member.last_seen_at) : '—'}</td>
                      <td>
                        <div className="tm-row-actions">
                          {canEdit && <button type="button" className="button button-sm button-secondary" onClick={() => startEdit(member)}><Icon name="edit" size={14} /> Edit</button>}
                          {canTransfer && (
                            <div className="team-row-menu-wrap">
                              <button type="button" className="icon-button tm-more" aria-label={`More actions for ${member.name}`} aria-expanded={openMenuId === member.id} onClick={(event) => toggleActionsMenu(member, event)}>
                                <Icon name="moreVertical" size={16} />
                              </button>
                              {openMenuId === member.id && (
                                <div className="team-row-menu" role="menu" style={menuPosition || undefined}>
                                  <button type="button" role="menuitem" onClick={() => { setOpenMenuId(null); setMenuPosition(null); setTransferTarget(member) }}><Icon name="shield" size={14} /> Transfer ownership</button>
                                </div>
                              )}
                            </div>
                          )}
                        </div>
                      </td>
                    </tr>
                  )
                })}
                {loading && !users.length && (
                  <tr>
                    <td colSpan="6">
                      <div className="loading-state loading-state--blue loading-state--compact" role="status" aria-label="Loading team members">
                        <span className="loading-state__ring"><Icon name="users" /></span>
                        <span className="loading-state__title">Loading Team Members</span>
                        <span className="loading-state__message">Getting your team ready.</span>
                      </div>
                    </td>
                  </tr>
                )}
                {!loading && !users.length && <tr><td colSpan="6" className="team-empty">{search || roleFilter ? 'No team members match your filters.' : 'No team members yet.'}</td></tr>}
              </tbody>
            </table>
          </div>
          <div className="tm-pagination">
            <span>{loading ? 'Loading team...' : `Page ${paginator.currentPage} of ${paginator.lastPage}`}</span>
            <div className="tm-pagination-actions">
              <button type="button" className="button button-sm button-secondary" disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}><Icon name="back" size={14} /> Previous</button>
              <button type="button" className="button button-sm button-secondary" disabled={loading || page >= paginator.lastPage} onClick={() => setPage((value) => value + 1)}>Next <Icon name="arrowRight" size={14} /></button>
            </div>
          </div>
        </section>
      </div>
      {isOwner && rolesReady && <TeamInvitations roles={roles} showForm={showInvite} onClose={() => setShowInvite(false)} />}
      <ConfirmDialog
        open={Boolean(transferTarget)}
        title="Transfer ownership?"
        message={transferTarget ? `${transferTarget.name} will become the owner of this workspace, and your role will change to Agent.` : ''}
        confirmLabel="Transfer ownership"
        busy={saving}
        onConfirm={transferOwnership}
        onCancel={() => setTransferTarget(null)}
      />
      <ConfirmDialog
        open={Boolean(deactivationTarget)}
        title="Deactivate team member?"
        message={deactivationTarget ? `${deactivationTarget.name || 'This member'} will no longer be able to sign in until reactivated.` : ''}
        confirmLabel="Deactivate"
        busy={saving}
        onConfirm={confirmDeactivation}
        onCancel={() => setDeactivationTarget(null)}
      />
      </>}
    </>
  )
}
