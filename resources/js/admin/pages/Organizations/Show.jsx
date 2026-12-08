// Ye page workspace counts, message activity aur WhatsApp status dikhata hai.
import { Link, router } from '@inertiajs/react'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Activity, ArrowRight, Building2, Contact, FileText, Megaphone, MessageCircle, MessagesSquare, Users } from 'lucide-react'
import StatCard from '../../components/StatCard.jsx'
import { formatDate, formatNumber, humanize } from '../../utils/format.js'

// Backend se mile workspace data ko Overview ke cards aur chart mein dikhata hai.
export default function OrganizationShow({ organization, details, days, whatsapp }) {
  const base = `/super-admin/organizations/${organization.id}`
  const { owner, stats, trend, modules, recent_messages: recentMessages } = details ?? {}
  const metrics = [['Users', stats?.users, Users], ['Contacts', stats?.contacts, Contact],
    ['Messages', stats?.messages, MessagesSquare], ['Broadcasts', stats?.broadcasts, Megaphone]]

  return <div className="sa-stack sa-org-overview">
    <div className="sa-grid sa-grid--stats">
      {metrics.map(([label, value, icon]) => <StatCard key={label} label={label} value={formatNumber(value)} icon={icon} tone="good" />)}
    </div>
    <div className="sa-org-overview__split">
      <section className="sa-panel">
        <header className="sa-panel__header"><h2 className="sa-panel__title"><Activity size={18} /> Message activity</h2>
          <select className="sa-select" aria-label="Message date range" value={days}
            onChange={(event) => router.get(base + '/overview', { days: event.target.value }, { preserveScroll: true })}>
            {[7, 14, 30].map((period) => <option key={period} value={period}>Last {period} days</option>)}
          </select>
        </header>
        <div className="sa-panel__body">
          {!details ? <p role="status">Loading message activity…</p> : !trend.length ? <div className="sa-org-overview__empty">
            <span><MessagesSquare size={24} aria-hidden="true" /></span>
            <strong>No messages in this period</strong>
            <p>Choose a different date range to check for activity.</p>
          </div> :
            <div className="sa-dashboard-chart"><ResponsiveContainer width="100%" height="100%">
              <BarChart data={trend}><CartesianGrid vertical={false} stroke="#e4ede7" />
                <XAxis dataKey="day" tickFormatter={(day) => formatDate(day + 'T00:00:00')} minTickGap={28} />
                <YAxis allowDecimals={false} /><Tooltip labelFormatter={(day) => formatDate(day + 'T00:00:00')} />
                <Bar dataKey="count" name="Messages" fill="#087b50" radius={[5, 5, 0, 0]} maxBarSize={36} isAnimationActive={false} />
              </BarChart>
            </ResponsiveContainer></div>}
        </div>
      </section>
      <section className="sa-panel">
        <header className="sa-panel__header"><h2 className="sa-panel__title"><Building2 size={18} /> Organization information</h2></header>
        <dl className="sa-panel__body sa-kv">
          {[['Business name', organization.name], ['Owner', owner?.name], ['Email', owner?.email],
            ['Organization ID', organization.id], ['Owner ID', owner?.id], ['Registered', formatDate(organization.created_at)],
            ['Active users', formatNumber(stats?.active_users)], ['Conversations', formatNumber(stats?.conversations)],
            ['Templates', formatNumber(stats?.templates)]].map(([label, value]) =>
            <div className="sa-kv__item" key={label}><dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{value || '—'}</dd></div>)}
          <div className="sa-org-overview__modules">
            <dt className="sa-kv__label">Enabled modules</dt>
            <dd>{modules ? modules.length ? <ul>{modules.map((module) => <li key={module}>{humanize(module)}</li>)}</ul>
              : 'None enabled' : 'Loading modules…'}</dd>
          </div>
        </dl>
      </section>
    </div>
    <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title"><MessageCircle size={18} /> WhatsApp connection</h2>
        <Link className="sa-panel__link" href={base + '/whatsapp'}>Manage WhatsApp <ArrowRight size={15} /></Link></header>
      {!whatsapp ? <p className="sa-panel__body" role="status">Loading connection details…</p> :
        !whatsapp.configured ? <p className="sa-panel__body">WhatsApp account is not configured.</p> :
          <dl className="sa-panel__body sa-kv">{[
            ['Registered number', whatsapp.verification?.phone], ['Verified business name', whatsapp.verification?.verified_name],
            ['WABA ID', whatsapp.waba_id], ['Phone Number ID', whatsapp.phone_number_id], ['Connection', humanize(whatsapp.status)],
            ['Webhook subscription', whatsapp.verification?.subscription], ['Last verified', formatDate(whatsapp.verification?.last_verified, { withTime: true })],
            ['Last webhook received', formatDate(whatsapp.events.last_received, { withTime: true })], ['Webhook failures (30 days)', whatsapp.events.failed],
          ].map(([label, value]) => <div className="sa-kv__item" key={label}>
            <dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{value ?? 'Not available'}</dd>
          </div>)}</dl>}
    </section>
    <div className="sa-org-overview__split">
    <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title">Recent message activity</h2>
        <Link className="sa-panel__link" href={base + '/operations/failed-messages'}>Failed messages</Link></header>
      {!details ? <p className="sa-panel__body" role="status">Loading message activity…</p>
        : recentMessages.length ? <ul className="sa-panel__body sa-org-overview__messages">
          {recentMessages.map((item) => <li key={item.id}>{item.sender_type === 'customer' ? 'Incoming' : 'Outgoing'} · {humanize(item.status)} · {formatDate(item.created_at, { withTime: true })}</li>)}
        </ul> : <p className="sa-panel__body sa-muted">No messages recorded yet.</p>}
    </section>
    <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title">Delivery status</h2>
        <Link className="sa-panel__link" href={base + '/reports'}>Reports</Link></header>
      <dl className="sa-panel__body sa-kv">
        {[['Delivered', stats?.delivered], ['Read', stats?.read], ['Failed', stats?.failed], ['WhatsApp errors', stats?.integration_errors]]
          .map(([label, value]) => <div className="sa-kv__item" key={label}><dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{formatNumber(value)}</dd></div>)}
      </dl>
    </section>
    </div>
    <section className="sa-panel">
      <header className="sa-panel__header"><h2 className="sa-panel__title">Quick actions</h2></header>
      <div className="sa-panel__body sa-stack-inline">
        <Link className="sa-button sa-button--ghost" href={base + '/users'}><Users size={15} /> Manage users</Link>
        <Link className="sa-button sa-button--ghost" href={base + '/whatsapp'}><MessageCircle size={15} /> WhatsApp</Link>
        <Link className="sa-button sa-button--ghost" href={base + '/directory/broadcasts'}><Megaphone size={15} /> Broadcasts</Link>
        <Link className="sa-button sa-button--ghost" href={base + '/directory/templates'}><FileText size={15} /> Templates</Link>
      </div>
    </section>
  </div>
}
