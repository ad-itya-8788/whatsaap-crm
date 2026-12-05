import { ChartNoAxesColumn, Settings, ShieldCheck, Users, UsersRound } from 'lucide-react'
import DataTable from '../../components/DataTable.jsx'
import StatCard from '../../components/StatCard.jsx'
import StatusBadge from '../../components/StatusBadge.jsx'
import { formatNumber, humanize } from '../../utils/format.js'

export default function SettingsIndex({ platform = {}, counts = {}, roles = [] }) {
  const moduleEntries = Object.entries(platform.modules || {})

  const roleColumns = [
    {
      key: 'name',
      header: 'Role',
      render: (row) => (
        <div className="sa-entity__body">
          <strong>{row.name}</strong>
          <span className="sa-mono">{row.slug}</span>
        </div>
      ),
    },
    {
      key: 'scope',
      header: 'Scope',
      render: (row) => <StatusBadge status={row.is_global ? 'active' : 'neutral'} label={row.is_global ? 'Global' : 'Organization'} />,
    },
    {
      key: 'module_access',
      header: 'Module access',
      render: (row) => (
        <span className="sa-tag-list">
          {(row.module_access || []).slice(0, 6).map((module) => <span className="sa-tag" key={module}>{humanize(module)}</span>)}
          {(row.module_access || []).length > 6 ? <span className="sa-tag">+{(row.module_access || []).length - 6}</span> : null}
          {!(row.module_access || []).length ? <span className="sa-muted">—</span> : null}
        </span>
      ),
    },
  ]

  return (
    <div className="sa-stack">
      <div className="sa-grid sa-grid--stats">
        <StatCard label="Organizations" value={formatNumber(counts.organizations)} icon={UsersRound} tone="info" />
        <StatCard label="Users" value={formatNumber(counts.users)} icon={Users} tone="purple" />
        <StatCard label="Roles" value={formatNumber(counts.roles)} hint={`${formatNumber(counts.global_roles)} global roles`} icon={ShieldCheck} tone="good" />
        <StatCard label="Modules" value={formatNumber(moduleEntries.length)} icon={ChartNoAxesColumn} tone="neutral" />
      </div>

      <div className="sa-grid sa-grid--2">
        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">Platform</h2>
              <p className="sa-panel__subtitle">Read-only configuration summary</p>
            </div>
            <span className="sa-chip"><Settings size={13} aria-hidden="true" /> Read-only</span>
          </div>
          <div className="sa-panel__body">
            <div className="sa-kv">
              <div className="sa-kv__item">
                <span className="sa-kv__label">Application</span>
                <span className="sa-kv__value">{platform.app_name || '—'}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Brand</span>
                <span className="sa-kv__value">{platform.branding_name || '—'}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Environment</span>
                <span className="sa-kv__value">{humanize(platform.environment)}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Debug mode</span>
                <span className="sa-kv__value">{platform.debug ? 'Enabled' : 'Disabled'}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Timezone</span>
                <span className="sa-kv__value">{platform.timezone || '—'}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">App URL</span>
                <span className="sa-kv__value sa-mono">{platform.url || '—'}</span>
              </div>
              <div className="sa-kv__item">
                <span className="sa-kv__label">Realtime</span>
                <span className="sa-kv__value">{platform.realtime_enabled ? 'Reverb enabled' : 'Disabled'}</span>
              </div>
            </div>
          </div>
        </section>

        <section className="sa-panel">
          <div className="sa-panel__header">
            <div>
              <h2 className="sa-panel__title">View modules</h2>
              <p className="sa-panel__subtitle">Existing sidebar tabs governed by view permissions</p>
            </div>
          </div>
          <div className="sa-panel__body">
            <div className="sa-tag-list">
              {moduleEntries.map(([key, module]) => (
                <span className="sa-tag" key={key}>{module.label || humanize(key)}</span>
              ))}
            </div>
            <p className="sa-muted" style={{ margin: '14px 0 0', fontSize: 12 }}>
              This phase implements view permissions only. Create, edit, and delete permissions are intentionally out of scope.
            </p>
          </div>
        </section>
      </div>

      <section className="sa-panel">
        <div className="sa-panel__header">
          <div>
            <h2 className="sa-panel__title">Roles</h2>
            <p className="sa-panel__subtitle">Global and organization-scoped roles</p>
          </div>
        </div>
        <div className="sa-panel__body sa-panel__body--flush">
          <DataTable
            columns={roleColumns}
            rows={roles}
            emptyTitle="No roles found"
            emptyMessage="Roles are created by the seeder and organization administrators."
            caption="Roles"
          />
        </div>
      </section>
    </div>
  )
}
