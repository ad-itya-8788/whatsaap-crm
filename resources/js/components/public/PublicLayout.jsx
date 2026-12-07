import { Head, Link } from '@inertiajs/react'
import { LoaderCircle } from 'lucide-react'
import PublicHeader, { publicLinks, PublicLogo } from '../auth/PublicHeader.jsx'
import { useBranding } from '../../lib/branding.js'
import './public-site.css'

export function PublicButton({ busy = false, busyLabel = 'Please wait…', children, className = '', ...props }) {
  return <button className={`public-button ${className}`} {...props} disabled={busy || props.disabled} aria-busy={busy}>
    {busy && <LoaderCircle className="public-spinner" size={18} aria-hidden="true" />}
    {busy ? busyLabel : children}
  </button>
}

export default function PublicLayout({ title, description, children, setup = false }) {
  const { developer, name } = useBranding()
  return (
    <div className="public-site">
      <Head title={`${title} | ${name}`}>
        {description && <meta head-key="description" name="description" content={description} />}
      </Head>
      <a className="public-skip" href="#public-content">Skip to content</a>
      {setup ? <header className="public-nav public-setup-nav"><PublicLogo /><span>Workspace setup</span></header> : <PublicHeader />}
      <main className="public-main" id="public-content" tabIndex={-1}>{children}</main>
      <footer className="public-footer">
        <div><PublicLogo /><p>WhatsApp Messenger for Business</p></div>
        {!setup && <nav aria-label="Footer navigation">
          {publicLinks.map(([label, href]) => <Link key={href} href={href}>{label === 'Privacy' ? 'Privacy Policy' : label === 'Terms' ? 'Terms and Conditions' : label}</Link>)}
          <Link href="/login">Sign In</Link><Link href="/register">Get Started</Link>
        </nav>}
        <p>Designed &amp; Developed by <a href={developer.url}>{developer.name}</a></p>
      </footer>
    </div>
  )
}
