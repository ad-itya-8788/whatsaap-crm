import { useRef, useState } from 'react'
import { Link, usePage } from '@inertiajs/react'
import { ArrowUpRight, Menu, X } from 'lucide-react'

export const publicLinks = [
  ['Home', '/'], ['Features', '/features'], ['Privacy', '/privacy-policy'],
  ['Terms', '/terms-and-conditions'], ['Contact', '/contact-us'],
]

export function PublicLogo() {
  return <span className="public-logo"><img src="/img/logo.png" width="2172" height="724" alt="Aayojan AI Ping" /></span>
}

export default function PublicHeader() {
  const { url } = usePage()
  const [open, setOpen] = useState(false)
  const toggle = useRef(null)
  const current = (href) => url.split(/[?#]/)[0] === href

  return (
    <header className="public-nav" onKeyDown={(event) => {
      if (event.key === 'Escape' && open) {
        setOpen(false)
        toggle.current?.focus()
      }
    }}>
      <Link href={publicLinks[0][1]} aria-label="Aayojan AI Ping home"><PublicLogo /></Link>
      <button ref={toggle} className="public-menu" type="button" aria-label={open ? 'Close menu' : 'Open menu'} aria-expanded={open}
        aria-controls="public-navigation" onClick={() => setOpen(!open)}>{open ? <X /> : <Menu />}</button>
      <nav id="public-navigation" className={open ? 'is-open' : ''} aria-label="Main navigation">
        {publicLinks.map(([label, href]) => <Link key={href} href={href} aria-current={current(href) ? 'page' : undefined} onClick={() => setOpen(false)}>{label}</Link>)}
        <Link className="public-button public-button--soft" href="/register" onClick={() => setOpen(false)}>Get Started</Link>
        <Link className="public-button" href="/login" aria-current={current('/login') ? 'page' : undefined} onClick={() => setOpen(false)}>Sign In <ArrowUpRight size={17} /></Link>
      </nav>
    </header>
  )
}
