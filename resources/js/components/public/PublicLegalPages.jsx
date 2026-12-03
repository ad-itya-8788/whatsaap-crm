import { Head } from '@inertiajs/react'
import PublicHeader from '../auth/PublicHeader.jsx'
import { useBranding } from '../../lib/branding.js'

const privacySections = [
  'About this policy',
  'Information and data',
  'How information is used',
  'Sharing and connected services',
  'Retention and deletion',
  'Privacy choices and contact',
]

const termsSections = [
  'Using the service',
  'Accounts and workspace access',
  'Messaging and user responsibilities',
  'Third-party services',
  'Fees and billing',
  'Suspension, termination, and contact',
]

function PublicLegalPage({ type, title, sections }) {
  const brand = useBranding()

  return (
    <main className="ping-legal-page">
      <img
        className="ping-login-waves"
        src="/img/Translucent%20Emerald%20Ribbon%20Corner%20Waves-3.png"
        alt=""
        aria-hidden="true"
        width="2172"
        height="724"
      />
      <Head title={`${title} | ${brand.name}`}>
        <meta name="description" content={`${title} page placeholder for ${brand.name}.`} />
      </Head>

      <PublicHeader
        homeHref="/login#home"
        featuresHref="/features"
        signInHref="/login#sign-in"
        activePage={type}
      />

      <div className="ping-legal-content">
        <header className="ping-legal-heading">
          <p className="ping-login-eyebrow">
            <span className="ping-login-pulse" aria-hidden="true" />
            Aayojan AI Ping
          </p>
          <h1>{title}</h1>
          <p className="ping-legal-intro">
            This page is a layout placeholder. Add approved {title.toLowerCase()} text before publishing.
          </p>
        </header>

        <aside className="ping-legal-notice" role="note">
          <strong>Placeholder only.</strong> The sections below contain no policy or contractual terms.
          Replace them with copy reviewed and approved for your service.
        </aside>

        <article className="ping-legal-sections" aria-label={`${title} sections`}>
          {sections.map((section, index) => (
            <section className="ping-legal-section" key={section}>
              <span className="ping-legal-section-number">{String(index + 1).padStart(2, '0')}</span>
              <div>
                <h2>{section}</h2>
                <p>[Insert approved text for this section.]</p>
              </div>
            </section>
          ))}
        </article>
      </div>

      <footer className="ping-legal-footer">
        <span>© {new Date().getFullYear()} {brand.developer.name}.</span>
        <nav className="ping-login-footer-links" aria-label="Public pages">
          <a href="/privacy-policy">Privacy</a>
          <a href="/terms-and-conditions">Terms</a>
          <a href="/contact-us">Contact</a>
        </nav>
        <span>Draft layout — review before publication.</span>
      </footer>
    </main>
  )
}

export function PrivacyPolicyPage() {
  return <PublicLegalPage type="privacy" title="Privacy Policy" sections={privacySections} />
}

export function TermsAndConditionsPage() {
  return <PublicLegalPage type="terms" title="Terms & Conditions" sections={termsSections} />
}
