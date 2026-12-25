import { useEffect, useState } from 'react'
import { BtnLabel } from '../design/BtnLabel'

const NOTICES: Record<string, string> = {
  fehlgeschlagen: 'Die Anmeldung hat nicht geklappt. Bitte versuche es erneut.',
  'nicht-bereit': 'Die Anmeldung ist noch nicht eingerichtet.',
}

export function LoginPage({ checking = false }: { checking?: boolean }) {
  const [notice] = useState(() => NOTICES[new URLSearchParams(window.location.search).get('anmeldung') ?? ''] ?? null)

  useEffect(() => {
    if (!notice) return
    const url = new URL(window.location.href)
    url.searchParams.delete('anmeldung')
    const next = `${url.pathname}${url.search}${url.hash}`
    window.history.replaceState(null, '', next === '' ? '/' : next)
  }, [notice])

  return (
    <div className="app login-app">
      <header className="top">
        <div className="brand">
          <div className="brand-name">
            Rehbock Stübli
            <div className="brand-sub">Gemeinsam Geschichte bewegen.</div>
          </div>
        </div>
        <div className="top-actions">
          <a className="public-link" href="https://new.historic-winterthur.ch/" rel="noopener noreferrer" target="_blank">Zur öffentlichen Website ↗</a>
        </div>
      </header>
      <div className="login-wrap">
        <div className="panel login-card">
          <div className="login-hero">
            <img src="/rehbock-banner.jpg" alt="" />
          </div>
          <div className="panel-head"><h2>Anmeldung</h2></div>
          <div className="panel-inner">
            {checking ? <p>Wird geladen …</p> : (
              <>
                {notice ? <div className="banner-error">{notice}</div> : null}
                <p>Die Vereinsplattform Rehbock Stübli ist den Mitgliedern des SBB Historic-Team Winterthur und des Supporterclubs vorbehalten.</p>
                <p className="muted">Die Anmeldung läuft über Historic Winterthur SSO.</p>
                <div className="login-actions">
                  <a className="btn primary" href="/api/v1/auth/login"><BtnLabel icon="external" iconOnly={false}>Historic Winterthur SSO</BtnLabel></a>
                </div>
              </>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
