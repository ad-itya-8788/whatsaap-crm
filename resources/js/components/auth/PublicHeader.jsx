import { useState } from 'react'
import { Link } from '@inertiajs/react'
import BrandLogo from '../common/BrandLogo.jsx'
import Icon from '../common/Icon.jsx'
import { useBranding } from '../../lib/branding.js'

export default function PublicHeader({
  homeHref = '#home',
  featuresHref = '/features',
  signInHref = '#sign-in',
  activePage = '',
}) {
  const brand = useBranding()
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false)
  const closeMobileMenu = () => setMobileMenuOpen(false)

  return (
    <header className="ping-login-header">
      <a className="ping-login-brand" href={homeHref} aria-label={`${brand.name} home`} onClick={closeMobileMenu}>
        <div className="ping-login-logo-wrap">
          <BrandLogo className="ping-login-logo" />
        </div>
        <span className="ping-login-brand-divider" aria-hidden="true" />
        <span className="ping-login-tagline">{brand.tagline}</span>
      </a>

      <button
        className="ping-login-mobile-toggle"
        type="button"
        aria-label={mobileMenuOpen ? 'Close navigation menu' : 'Open navigation menu'}
        aria-controls="ping-login-navigation"
        aria-expanded={mobileMenuOpen}
        onClick={() => setMobileMenuOpen((open) => !open)}
      >
        <Icon name={mobileMenuOpen ? 'close' : 'menu'} size={20} />
      </button>

      <nav
        className={`ping-login-nav${mobileMenuOpen ? ' is-open' : ''}`}
        id="ping-login-navigation"
        aria-label="Public navigation"
      >
        <a href={homeHref} onClick={closeMobileMenu}>Home</a>
        <a
          href={featuresHref}
          aria-current={activePage === 'features' ? 'page' : undefined}
          onClick={closeMobileMenu}
        >
          Features
        </a>
        <Link
          href="/privacy-policy"
          aria-current={activePage === 'privacy' ? 'page' : undefined}
          onClick={closeMobileMenu}
        >
          Privacy
        </Link>
        <Link
          href="/terms-and-conditions"
          aria-current={activePage === 'terms' ? 'page' : undefined}
          onClick={closeMobileMenu}
        >
          Terms
        </Link>
        <Link
          href="/contact-us"
          aria-current={activePage === 'contact' ? 'page' : undefined}
          onClick={closeMobileMenu}
        >
          Contact
        </Link>
        <Link href="/register" onClick={closeMobileMenu}>Get started</Link>
      </nav>

      <a className="ping-login-signin" href={signInHref} onClick={closeMobileMenu}>
        Sign In <Icon name="arrowRight" size={15} />
      </a>
    </header>
  )
}
