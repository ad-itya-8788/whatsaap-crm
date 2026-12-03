import { Head, Link } from '@inertiajs/react'
import Icon from '../common/Icon.jsx'
import PublicHeader from '../auth/PublicHeader.jsx'
import { useBranding } from '../../lib/branding.js'

const features = [
  {
    icon: 'inbox',
    title: 'Shared WhatsApp inbox',
    description: 'Filter conversations, assign teammates, add internal notes, and keep message status in view.',
  },
  {
    icon: 'megaphone',
    title: 'Broadcast workflows',
    description: 'Build audiences from contacts, tags, or CSVs, then use approved templates to send or schedule.',
  },
  {
    icon: 'template',
    title: 'Template management',
    description: 'Create and sync WhatsApp templates, review approval states, and work with variables and media.',
  },
  {
    icon: 'contacts',
    title: 'Contact management',
    description: 'Import or export contacts, organize records with tags, and keep team notes alongside details.',
  },
  {
    icon: 'bot',
    title: 'AI-assisted replies',
    description: 'Configure assistant knowledge and test suggested replies. Your team stays in control of what gets sent.',
  },
  {
    icon: 'reports',
    title: 'Messaging reports',
    description: 'Review sent, delivered, read, failed, and pending message activity across date ranges.',
  },
  {
    icon: 'team',
    title: 'Team and permissions',
    description: 'Invite teammates, manage workspace roles, and control access to available modules.',
  },
  {
    icon: 'workspace',
    title: 'Workspace tools',
    description: 'Maintain shared tags and quick replies, alongside WhatsApp connection settings available to your role.',
  },
]

export function FeaturesPage() {
  const brand = useBranding()

  return (
    <main className="ping-features-page">
      <img
        className="ping-login-waves"
        src="/img/Translucent%20Emerald%20Ribbon%20Corner%20Waves-3.png"
        alt=""
        aria-hidden="true"
        width="2172"
        height="724"
      />
      <Head title={`Features | ${brand.name}`}>
        <meta name="description" content={`Explore the messaging and team tools in ${brand.name}.`} />
      </Head>

      <PublicHeader
        homeHref="/login#home"
        featuresHref="#features"
        signInHref="/login#sign-in"
        activePage="features"
      />

      <div className="ping-features-content">
        <section className="ping-features-hero" aria-labelledby="ping-features-title">
          <div className="ping-features-copy">
            <p className="ping-login-eyebrow">
              <span className="ping-login-pulse" aria-hidden="true" />
              One workspace for WhatsApp teams
            </p>
            <h1 id="ping-features-title">
              Keep every conversation <span>moving.</span>
            </h1>
            <p>
              Bring customer messages, team handoffs, campaigns, contacts, and reporting together in your Ping workspace.
              Your team stays in control of every reply.
            </p>
            <Link className="ping-features-cta" href="/login#sign-in">
              Sign in to Ping <Icon name="arrowRight" size={16} />
            </Link>
          </div>

          <div className="ping-features-visual">
            <img
              className="ping-features-inbox-image"
              src="/img/Aayojan%20AI%20inbox%20dashboard%20mockup-4.png"
              alt="Promotional illustration of the Aayojan AI Ping inbox"
              width="1752"
              height="897"
              fetchPriority="high"
            />
            <div className="ping-features-message-flow" role="img" aria-label="Illustration of an incoming message reaching a shared inbox and a team reply">
              <div className="ping-features-message ping-features-message--incoming">
                <span className="ping-features-message-icon"><Icon name="messageSquare" size={16} /></span>
                <span><strong>Incoming message</strong><small>Added to the team inbox</small></span>
                <span className="ping-features-message-pulse" />
              </div>
              <div className="ping-features-message ping-features-message--reply">
                <span className="ping-features-message-icon"><Icon name="checks" size={16} /></span>
                <span><strong>Team reply</strong><small>Sent from one workspace</small></span>
              </div>
            </div>
          </div>
        </section>

        <section className="ping-features-list" id="features" aria-labelledby="ping-features-list-title">
          <header className="ping-features-section-heading">
            <p>Made for everyday messaging work</p>
            <h2 id="ping-features-list-title">The tools your team uses, together.</h2>
          </header>
          <div className="ping-features-grid">
            {features.map((feature, index) => (
              <article
                className="ping-features-card"
                key={feature.title}
                style={{ '--feature-index': index }}
              >
                <span className="ping-features-card-icon"><Icon name={feature.icon} size={20} /></span>
                <h3>{feature.title}</h3>
                <p>{feature.description}</p>
              </article>
            ))}
          </div>
        </section>

        <section className="ping-features-bottom-cta" aria-label="Open your workspace">
          <span className="ping-features-bottom-icon"><Icon name="whatsapp" size={21} /></span>
          <div>
            <h2>Bring your team’s messages into one place.</h2>
            <p>Sign in to continue to your Aayojan AI Ping workspace.</p>
          </div>
          <Link className="ping-features-cta" href="/login#sign-in">
            Go to sign in <Icon name="arrowRight" size={16} />
          </Link>
        </section>
      </div>

      <footer className="ping-features-footer">
        <span>© {new Date().getFullYear()} {brand.developer.name}.</span>
        <nav className="ping-login-footer-links" aria-label="Public pages">
          <Link href="/privacy-policy">Privacy</Link>
          <Link href="/terms-and-conditions">Terms</Link>
          <Link href="/contact-us">Contact</Link>
        </nav>
      </footer>
    </main>
  )
}
