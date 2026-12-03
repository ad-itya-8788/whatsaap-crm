import { Link } from '@inertiajs/react'
import DeveloperAttribution from '../common/DeveloperAttribution.jsx'
import Icon from '../common/Icon.jsx'
import PublicHeader from './PublicHeader.jsx'
import { useBranding } from '../../lib/branding.js'

const features = [
  { icon: 'inbox', label: 'Team Inbox', hint: 'Shared conversations' },
  { icon: 'megaphone', label: 'Broadcasts', hint: 'Reach at scale' },
  { artwork: 'ai', label: 'AI Replies', hint: 'Respond instantly' },
  { artwork: 'analytics', label: 'Analytics', hint: 'Track & grow' },
]

function FeatureIcon({ feature }) {
  return (
    <span className="ping-login-feature-icon" aria-hidden="true">
      {feature.artwork
        ? (
          <img
            className={`ping-login-feature-art ping-login-feature-art--${feature.artwork}`}
            src="/img/Mint%20Robot,%20Message,%20and%20Analytics%20Tiles-5.png"
            alt=""
            width="2172"
            height="724"
          />
        )
        : <Icon name={feature.icon} size={18} />}
    </span>
  )
}

export default function LoginExperience({ title, subtitle, children, footer }) {
  const brand = useBranding()

  return (
    <main className="ping-login-page">
      <img
        className="ping-login-waves"
        src="/img/Translucent%20Emerald%20Ribbon%20Corner%20Waves-3.png"
        alt=""
        aria-hidden="true"
        width="2172"
        height="724"
      />

      <PublicHeader />

      <div className="ping-login-main">
        <section className="ping-login-hero" id="home" aria-label={`About ${brand.name}`}>
          <div className="ping-login-hero-copy">
            <p className="ping-login-eyebrow">
              <span className="ping-login-pulse" aria-hidden="true" />
              WhatsApp Messenger for Business
            </p>
            <h1 className="ping-login-title">
              Every business<br />
              conversation, <span className="ping-login-title-highlight">in one<br />
                <span className="ping-login-title-underline">place.</span>
              </span>
            </h1>
            <p className="ping-login-copy">
              Manage your WhatsApp inbox, campaigns, contacts, and AI-assisted replies from one focused workspace built for modern teams.
            </p>
          </div>

          <div className="ping-login-hero-art" role="img" aria-label="WhatsApp illustration with messaging, AI, and analytics icons">
            <img
              src="/img/Emerald%20WhatsApp%20orbit%20icon%20cluster-1.png"
              alt=""
              aria-hidden="true"
              width="1536"
              height="1024"
              fetchPriority="high"
            />
            <span className="ping-login-orbit-glint" aria-hidden="true" />
          </div>
        </section>

        <section className="ping-login-panel-wrap" id="sign-in" aria-labelledby="ping-login-card-title">
          <div className="ping-login-panel">
            <img
              className="ping-login-laptop"
              src="/img/Emerald%20laptop%20with%20WhatsApp%20and%20plant-2.png"
              alt="Laptop displaying WhatsApp"
              width="1536"
              height="1024"
              fetchPriority="high"
            />
            <div className="ping-login-panel-head">
              <h2 id="ping-login-card-title">{title}</h2>
              {subtitle && <p className="ping-login-panel-subtitle">{subtitle}</p>}
            </div>
            {children}
            {footer && <div className="ping-login-panel-footer">{footer}</div>}
            <DeveloperAttribution className="ping-login-attribution" />
          </div>
        </section>

        <section className="ping-login-feature-grid" id="features" aria-label="Ping features">
          {features.map((feature) => (
            <div className="ping-login-feature" key={feature.label}>
              <FeatureIcon feature={feature} />
              <strong>{feature.label}</strong>
              <span>{feature.hint}</span>
            </div>
          ))}
        </section>

        <section className="ping-login-preview-wrap" aria-label="A preview of the Ping inbox">
          <img
            className="ping-login-preview-image"
            src="/img/Aayojan%20AI%20inbox%20dashboard%20mockup-4.png"
            alt="Promotional illustration of the Aayojan AI Ping inbox with a conversation list and WhatsApp message"
            width="1752"
            height="897"
            loading="lazy"
            decoding="async"
          />
        </section>
      </div>

      <section className="ping-login-trust-strip" aria-label="Workspace capabilities">
        <div className="ping-login-trust-item">
          <span className="ping-login-trust-icon"><Icon name="inbox" size={18} /></span>
          <span><strong>Shared inbox</strong><small>Team conversations</small></span>
        </div>
        <div className="ping-login-trust-item">
          <span className="ping-login-trust-icon"><Icon name="megaphone" size={18} /></span>
          <span><strong>Messaging tools</strong><small>Broadcasts &amp; templates</small></span>
        </div>
        <div className="ping-login-trust-item">
          <span className="ping-login-trust-icon"><Icon name="users" size={18} /></span>
          <span><strong>Team controls</strong><small>Roles &amp; workspace access</small></span>
        </div>
      </section>

      <footer className="ping-login-page-footer">
        <span>© {new Date().getFullYear()} {brand.developer.name}. All rights reserved.</span>
        <nav className="ping-login-footer-links" aria-label="Public pages">
          <Link href="/privacy-policy">Privacy</Link>
          <Link href="/terms-and-conditions">Terms</Link>
          <Link href="/contact-us">Contact</Link>
        </nav>
      </footer>
    </main>
  )
}
