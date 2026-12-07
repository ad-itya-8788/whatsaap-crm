import { useEffect, useState } from 'react'
import { Link } from '@inertiajs/react'
import { ArrowRight, BarChart3, Bot, Check, CheckCheck, Contact, Download, FileText, Inbox, Megaphone, MessageCircle, ShieldCheck, Users, Zap } from 'lucide-react'
import PublicLayout from './PublicLayout.jsx'

const orbit = '/img/public-whatsapp-orbit.webp'
export const laptop = '/img/public-whatsapp-laptop.webp'

const features = [
  [Inbox, 'Team Inbox', 'Collaborate easily.', 'Handle WhatsApp conversations from one shared inbox. Assign chats so teammates know who is responding.'],
  [Megaphone, 'Broadcasts', 'Send at scale.', 'Create campaigns, select recipients and track the outcome of your sends.'],
  [Bot, 'AI Replies', 'Respond faster.', 'Use AI-assisted replies to help your team draft responses with the context they need.'],
  [BarChart3, 'Analytics', 'Track and grow.', 'Review delivery results and campaign performance in reports.'],
  [FileText, 'Message Templates', 'Reuse approved messages.', 'Create and manage WhatsApp templates for recurring business conversations.'],
  [Contact, 'Contact Management', 'Organize your audience.', 'Import contacts, organize them and find the people you need to reach.'],
  [Users, 'Team Collaboration', 'Share the workload.', 'Invite teammates and give them access based on their role.'],
  [MessageCircle, 'WhatsApp Business Integration', 'Connect your number.', 'Connect a business number to bring WhatsApp conversations into your workspace.'],
]

export function ProductArt({ src = orbit, className = '', priority = false }) {
  return <img className={`public-art ${className}`} src={src} width="1536" height="1024" alt=""
    loading={priority ? 'eager' : 'lazy'} fetchPriority={priority ? 'high' : undefined} />
}

export function HeroCopy({ actions = false, heading = 'h1' }) {
  const Heading = heading
  return <div className="public-hero-copy">
    <p className="public-badge"><MessageCircle size={16} /> WhatsApp Business Platform</p>
    <Heading>Every business conversation, <em>in one place.</em></Heading>
    <p>Manage your WhatsApp inbox, broadcasts, contacts, templates and AI replies — all in a powerful, team-ready workspace.</p>
    {actions && <div className="public-actions">
      <Link href="/register" className="public-button">Get Started <ArrowRight size={18} /></Link>

      <a href="/assets/aayojan-ai-ping-user-manual.pptx" className="public-button public-button--soft"
        download="Aayojan AI Ping - Complete User Manual.pptx">
        <Download size={18} aria-hidden="true" /> User Manual
      </a>
    </div>}
  </div>
}

export function FeatureCards({ compact = false }) {
  return <div className={`public-feature-grid ${compact ? 'is-compact' : ''}`}>
    {(compact ? features.slice(0, 4) : features).map(([Icon, title, short, copy], index) =>
      <article className="public-feature" key={title} style={{ '--order': index }}>
        <span className="public-icon"><Icon size={compact ? 19 : 24} /></span>
        <h3>{title}</h3><p>{compact ? short : copy}</p>
      </article>)}
  </div>
}

export function CRMPreview() {
  const [phase, setPhase] = useState(0)
  useEffect(() => {
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)')
    let timer
    const sync = () => {
      window.clearInterval(timer)
      setPhase(motion.matches ? 6 : 0)
      if (!motion.matches) timer = window.setInterval(() => setPhase((value) => (value + 1) % 8), 1350)
    }
    sync()
    motion.addEventListener('change', sync)
    return () => {
      window.clearInterval(timer)
      motion.removeEventListener('change', sync)
    }
  }, [])
  return <figure className="public-preview" aria-label="Sample inbox showing a customer question and a team reply">
    <figcaption><Inbox size={18} /> Team Inbox <span>Product preview</span></figcaption>
    <div className="public-preview-grid" aria-hidden="true">
      <div className="public-preview-list">
        <small>Conversations</small>
        <strong>Priya Sharma {phase === 1 && <b>1</b>}</strong>
        <strong>Sam Patel</strong>
      </div>
      <div className="public-preview-chat">
        <strong>Priya Sharma</strong>
        {phase >= 1 && <p>Hi! Can I update my order?</p>}
        {phase === 2 && <p className="public-typing">● ● ●</p>}
        {phase >= 3 && <p className="public-chat-reply">Of course! How can we help?
          {phase >= 5 ? <CheckCheck size={15} color={phase >= 6 ? '#057da8' : undefined} /> : phase >= 4 ? <Check size={15} /> : null}
        </p>}
      </div>
    </div>
  </figure>
}

export function TrustStrip() {
  return <ul className="public-trust" aria-label="Workspace capabilities">
    {[[ShieldCheck, 'Secure workspace access'], [Zap, 'Real-time Updates'], [Users, 'Team Collaboration'], [MessageCircle, 'Customer Support']]
      .map(([Icon, label]) => <li key={label}><Icon size={20} />{label}</li>)}
  </ul>
}

export function GetStarted() {
  return <section className="public-cta">
    <div><h2>Bring your conversations together.</h2><p>Set up a shared workspace for your WhatsApp Business team.</p></div>
    <Link href="/register" className="public-button">Get Started <ArrowRight size={18} /></Link>
  </section>
}

export function HomePage() {
  return <PublicLayout title="WhatsApp Business CRM" description="Manage your WhatsApp conversations, campaigns and team in Aayojan AI Ping.">
    <section className="public-home-hero">
      <HeroCopy actions /><ProductArt priority />
    </section>
    <FeatureCards compact />
    <TrustStrip />
    <section className="public-split public-section">
      <div><h2>One inbox for the whole team.</h2><p>Assign WhatsApp conversations, keep replies in context and see who is handling each customer request.</p></div>
      <CRMPreview />
    </section>
    <section className="public-section"><h2>Everything your team needs on WhatsApp</h2><FeatureCards /></section>
    <section className="public-section">
      <h2>How it works</h2>
      <ol className="public-how">
        <li><strong>Create a workspace</strong><p>Set up your account and verify your email.</p></li>
        <li><strong>Connect WhatsApp Business</strong><p>Add your business number during setup or from Settings when you’re ready.</p></li>
        <li><strong>Bring your team in</strong><p>Invite teammates and manage conversations together.</p></li>
      </ol>
    </section>
    <GetStarted />
  </PublicLayout>
}
