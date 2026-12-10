import { Head, Link } from '@inertiajs/react'
import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import Icon from '../components/common/Icon.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { errorMessage } from '../lib/utils.js'

const endpoint = '/api/app/admin-enquiry-form'
const statuses = ['queued', 'processing', 'pending', 'accepted', 'sent', 'delivered', 'read', 'failed', 'cancelled']
const label = (value) => String(value || '').replace(/[-_]/g, ' ')
  .replace(/\b\w/g, (char) => char.toUpperCase())

export default function AdminEnquiryFormPage() {
  const { user } = useAuth()
  const editable = hasPermission(user, 'settings', 'manage')
  const [data, setData] = useState(null)
  const [application, setApplication] = useState('')
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const [type, setType] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const request = useRef(null)

  const load = useCallback(async (quiet = false) => {
    if (quiet && request.current) return
    request.current?.abort()
    const controller = new AbortController()
    request.current = controller
    if (!quiet) setError('')
    try {
      const result = await api.get(endpoint, {
        params: { q: query || undefined, type: type || undefined, status: status || undefined, page },
        signal: controller.signal, cache: false,
      })
      if (!controller.signal.aborted) setData(result.data)
    } catch (failure) {
      if (!controller.signal.aborted && !quiet) setError(errorMessage(failure, 'Unable to load enquiries.'))
    } finally {
      if (request.current === controller) request.current = null
    }
  }, [query, type, status, page])

  useEffect(() => {
    const timer = window.setTimeout(() => { setPage(1); setQuery(search.trim()) }, 250)
    return () => window.clearTimeout(timer)
  }, [search])

  useEffect(() => {
    void load()
    const timer = window.setInterval(() => { if (!document.hidden) void load(true) }, 20_000)
    return () => { window.clearInterval(timer); request.current?.abort(); request.current = null }
  }, [load])

  const configured = data?.form?.api_key_id
  useEffect(() => { setApplication(configured ? String(configured) : '') }, [configured])

  async function save(enabled) {
    setSaving(true)
    setError('')
    setNotice('')
    try {
      await api.put(endpoint, { enabled, ...(enabled ? { api_key_id: Number(application) } : {}) })
      setNotice(enabled ? 'Public form enabled.' : 'Public form disabled.')
      await load()
    } catch (failure) {
      setError(errorMessage(failure, 'Unable to save form settings.'))
    } finally {
      setSaving(false)
    }
  }

  async function copy() {
    try {
      await navigator.clipboard.writeText(data.form.url)
      setNotice('Form URL copied.')
    } catch {
      const input = document.getElementById('admin-enquiry-url')
      input?.focus()
      input?.select()
      setNotice('The URL is selected. Copy it with Ctrl+C or Command+C.')
    }
  }

  const form = data?.form
  const records = data?.records
  return (
    <div className="settings-page api-integration-page admin-enquiry-page">
      <Head title="Admin Enquiry Form" />
      <div className="settings-main">
        <div className="admin-enquiry-toolbar">
          <Link className="button button-sm button-ghost" href="/settings?tab=api">
            <Icon name="back" size={16} /> API settings
          </Link>
          <Link className="button button-sm button-secondary" href="/settings/api-integration">
            <Icon name="document" size={15} /> API integration
          </Link>
        </div>
        <header className="admin-enquiry-hero">
          <div className="admin-enquiry-hero-copy">
            <span className="admin-enquiry-eyebrow"><Icon name="inbox" size={14} /> PUBLIC ENQUIRY FORM</span>
            <h1>Enquiry form control center</h1>
            <p>Enable your public form, choose the API application, and review test submissions in one place.</p>
          </div>
          {data && <span className={`admin-enquiry-state${form?.enabled ? ' is-enabled' : ''}`}>
            <span /> {form?.enabled ? 'Form is live' : 'Form is off'}
          </span>}
        </header>

        {error && <p role="alert" className="alert alert-error">{error}</p>}
        {notice && <p role="status" className="admin-enquiry-notice"><Icon name="checkCircle" size={17} /> {notice}</p>}
        {!data && !error && <section className="card admin-enquiry-card"><p className="admin-enquiry-loading" role="status">Loading form settings…</p></section>}

        {data && <>
          <section className="admin-enquiry-stats" aria-label="Enquiry summary">
            <article className="admin-enquiry-stat">
              <span className="admin-enquiry-stat-icon"><Icon name="inbox" size={19} /></span>
              <span><small>Total test enquiries</small><strong>{data.totals.total}</strong></span>
            </article>
            <article className="admin-enquiry-stat is-success">
              <span className="admin-enquiry-stat-icon"><Icon name="checkCircle" size={19} /></span>
              <span><small>Successful sends</small><strong>{data.totals.successful}</strong></span>
            </article>
            <article className="admin-enquiry-stat is-failed">
              <span className="admin-enquiry-stat-icon"><Icon name="alertCircle" size={19} /></span>
              <span><small>Failed sends</small><strong>{data.totals.failed}</strong></span>
            </article>
          </section>

          <section className="card admin-enquiry-card">
            <header className="admin-enquiry-section-heading">
              <div><span className="admin-enquiry-step">01</span><div><h2>Form setup</h2><p>Choose which API application receives form submissions.</p></div></div>
              <span className={`admin-enquiry-state${form?.enabled ? ' is-enabled' : ''}`}><span /> {form?.enabled ? 'Enabled' : 'Disabled'}</span>
            </header>
            <div className="admin-enquiry-setup">
              <label className="field admin-enquiry-app-field">
                <span className="field-label">API application</span>
                <select className="select" value={application} disabled={!editable || saving}
                  onChange={(event) => setApplication(event.target.value)}>
                  <option value="">Select an enquiry-enabled application</option>
                  {data.applications.map((key) => <option key={key.id} value={key.id}>{key.name}</option>)}
                </select>
                <small>Submissions use this application's API permissions and template mapping.</small>
              </label>
              {editable && <div className="admin-enquiry-form-actions">
                <button type="button" className="button button-primary" disabled={!application || saving || (form.enabled && Number(application) === configured)}
                  onClick={() => save(true)}>
                  <Icon name={form.enabled ? 'check' : 'play'} size={16} />
                  {saving ? 'Saving…' : form.enabled ? 'Save application' : 'Enable form'}
                </button>
                {form.enabled && <button type="button" className="button button-secondary" disabled={saving}
                  onClick={() => save(false)}><Icon name="pause" size={16} /> Disable form</button>}
              </div>}
            </div>
          </section>

          {form.url && <section className="card admin-enquiry-card admin-enquiry-url-card">
            <div className="admin-enquiry-section-heading">
              <div><span className="admin-enquiry-step">02</span><div><h2>Public form link</h2><p>Share this URL with users or open it to test the form.</p></div></div>
              <span className="admin-enquiry-link-label"><Icon name="shield" size={15} /> Public URL</span>
            </div>
            <label className="field" htmlFor="admin-enquiry-url">
              <span className="field-label">Form URL</span>
              <input id="admin-enquiry-url" className="input" readOnly value={form.url} />
            </label>
            <div className="admin-enquiry-form-actions">
              {form.enabled && <a className="button button-primary" href={form.url} target="_blank" rel="noopener noreferrer">
                <Icon name="arrowRight" size={16} /> Open form
              </a>}
              <button type="button" className="button button-secondary" onClick={copy}>
                <Icon name="copy" size={16} /> Copy URL
              </button>
            </div>
          </section>}
        </>}

        {records && <section className="card admin-enquiry-card admin-enquiry-records">
          <header className="admin-enquiry-section-heading admin-enquiry-records-heading">
            <div><span className="admin-enquiry-step">03</span><div><h2>Test enquiry records</h2><p>Search recent submissions and check their WhatsApp delivery status.</p></div></div>
            <button type="button" className="button button-sm button-secondary" onClick={() => load()}>
              <Icon name="refresh" size={15} /> Refresh
            </button>
          </header>
          <div className="admin-enquiry-filters">
            <label className="admin-enquiry-search">
              <Icon name="search" size={16} />
              <input className="input" type="search" maxLength={120} aria-label="Search enquiries"
                placeholder="Search name, number or enquiry ID" value={search} onChange={(event) => setSearch(event.target.value)} />
            </label>
            <select className="select" aria-label="Enquiry type" value={type}
              onChange={(event) => { setType(event.target.value); setPage(1) }}>
              <option value="">All enquiry types</option>
              {data.types.map((value) => <option key={value} value={value}>{label(value)}</option>)}
            </select>
            <select className="select" aria-label="Sending status" value={status}
              onChange={(event) => { setStatus(event.target.value); setPage(1) }}>
              <option value="">All statuses</option>
              {statuses.map((value) => <option key={value} value={value}>{label(value)}</option>)}
            </select>
          </div>
          <div className="table-wrap admin-enquiry-table-wrap">
            <table className="data-table">
              <thead><tr>{['Enquiry ID', 'User Name', 'WhatsApp Number', 'Enquiry Type', 'Template Name',
                'Submission Date and Time', 'Sending Status', 'Error Details'].map((heading) => <th key={heading}>{heading}</th>)}</tr></thead>
              <tbody>
                {records.data.map((row) => <tr key={row.id}>
                  <td>{row.enquiry_id}</td><td>{row.name}</td><td>{row.phone}</td><td>{label(row.enquiry_type)}</td>
                  <td>{row.template_name || '—'} {row.template_language ? `(${row.template_language})` : ''}</td>
                  <td>{new Date(row.created_at).toLocaleString()}</td>
                  <td><span className="admin-enquiry-status" data-status={row.status}>{label(row.status)}</span></td><td>{row.error_message || '—'}</td>
                </tr>)}
                {!records.data.length && <tr><td colSpan={8} className="admin-enquiry-empty">No enquiries match this view.</td></tr>}
              </tbody>
            </table>
          </div>
          <nav className="admin-enquiry-pagination" aria-label="Enquiry pages">
            <span>Page {records.current_page} of {records.last_page}</span>
            <div>
              <button type="button" className="button button-sm button-secondary" disabled={page === 1}
                onClick={() => setPage((current) => current - 1)}>Previous</button>
              <button type="button" className="button button-sm button-secondary" disabled={page >= records.last_page}
                onClick={() => setPage((current) => current + 1)}>Next</button>
            </div>
          </nav>
        </section>}
      </div>
    </div>
  )
}
