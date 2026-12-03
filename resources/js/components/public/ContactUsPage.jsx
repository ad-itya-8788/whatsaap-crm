import { Head, Link } from '@inertiajs/react'
import Icon from '../common/Icon.jsx'
import PublicHeader from '../auth/PublicHeader.jsx'
import { useBranding } from '../../lib/branding.js'

export function ContactUsPage() {
  const brand = useBranding()

  return (
    <main className="ping-contact-page">
      <img
        className="ping-login-waves"
        src="/img/Translucent%20Emerald%20Ribbon%20Corner%20Waves-3.png"
        alt=""
        aria-hidden="true"
        width="2172"
        height="724"
      />
      <Head title={`Contact | ${brand.name}`}>
        <meta name="description" content={`Contact Aayojan AI about ${brand.name}.`} />
      </Head>

      <PublicHeader
        homeHref="/login#home"
        featuresHref="/features"
        signInHref="/login#sign-in"
        activePage="contact"
      />

      <div className="ping-contact-content">
        <header className="ping-contact-heading">
          <p className="ping-login-eyebrow">
            <span className="ping-login-pulse" aria-hidden="true" />
            Aayojan AI
          </p>
          <h1>Contact us</h1>
          <p>Get in touch with the Aayojan AI team about Ping.</p>
        </header>

        <section className="ping-contact-options" aria-label="Contact details">
          <a className="ping-contact-card" href="mailto:info@aayojanai.com">
            <span className="ping-contact-icon"><Icon name="mail" size={21} /></span>
            <span className="ping-contact-label">Email</span>
            <strong>info@aayojanai.com</strong>
            <span className="ping-contact-action">Send an email <Icon name="arrowRight" size={14} /></span>
          </a>

          <a className="ping-contact-card" href="tel:+917378432525">
            <span className="ping-contact-icon"><Icon name="whatsapp" size={21} /></span>
            <span className="ping-contact-label">Phone</span>
            <strong>+91 73784 32525</strong>
            <span className="ping-contact-action">Call Aayojan AI <Icon name="arrowRight" size={14} /></span>
          </a>
        </section>

        <div className="ping-contact-back">
          <Link href="/login#home"><Icon name="back" size={15} /> Back to Ping</Link>
        </div>
      </div>

      <footer className="ping-features-footer">
        <span>© {new Date().getFullYear()} {brand.developer.name}.</span>
        <nav className="ping-login-footer-links" aria-label="Public pages">
          <Link href="/privacy-policy">Privacy</Link>
          <Link href="/terms-and-conditions">Terms</Link>
          <Link href="/features">Features</Link>
        </nav>
      </footer>
    </main>
  )
}
