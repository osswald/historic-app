# Vereinsplattform Historic Winterthur

Entwicklungsstand der Kernplattform: Anmeldung, Veranstaltungen, Tagesantworten und die Startseite nach der Designstudie v2.

## Start

Die Datenbank läuft lokal auf Port **5433**, damit ein bereits belegter Postgres auf 5432 nicht gestört wird.

```bash
docker compose -f infra/compose.test.yaml up -d
cd backend
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-demo
php -S 127.0.0.1:8000 -t public public/router.php
```

In einem zweiten Terminal:

```bash
cd frontend
npm run dev
```

Die Oberfläche liegt auf http://127.0.0.1:5173. Die Anmeldung läuft über Historic Winterthur SSO (Authentik), sobald die `AUTHENTIK_*`-Werte gesetzt sind. Lokal liest die App sie aus `.local/anbindungen.env`, wenn sie nicht schon in der Umgebung stehen. Auf https://app.historic-winterthur.ch ist die Demo-Anmeldung aus (`APP_ENV=prod`, `AUTH_DEV_MODE=0`). Bestehende Zeilen mit einem Auth0-`sub` in `auth0_sub` bleiben unverändert; neue Anmeldungen speichern den Authentik-`sub` in derselben Spalte. Alte Auth0-Konten treffen ihre bisherigen Zeilen nur noch über die Spond-ID, falls diese am Token hängt.

## Tests

```bash
cd backend && composer test
cd frontend && npm test
```

Die Backend-Tests legen die Datenbank `app_test` an und lassen die Demo-Datenbank `app` unangetastet. Lokal ist Postgres auf Port 5433. CI nutzt einen Postgres-16-Service.

## Anbindungen

Zugangsdaten für spätere Integrationen stehen in `.local/anbindungen.env`. Eine Kopie ist unnötig, wenn diese Datei schon existiert; die Schlüssel dort ausfüllen. Die Datei wird nicht eingecheckt. Die Vorlage ohne Werte liegt in `infra/anbindungen.env.example`. Die Fahrtenplanung verwendet diese Schlüssel noch nicht. `php bin/console app:spond:read` liest `SPOND_USERNAME` und `SPOND_PASSWORD` aus dieser Datei, wenn sie nicht schon in der Umgebung stehen. In Produktion kommen dieselben Namen aus der Umgebung, nicht aus dem Repository. Die Abfrage schreibt nichts nach Spond zurück.

## Deploy

`.github/workflows/ci.yml` testet bei Push und Pull Request. `.github/workflows/deploy.yml` startet nur nach grünem CI auf `main` und spielt per SSH und Docker Compose auf https://app.historic-winterthur.ch aus. Die Testinstanz in der Infomaniak Public Cloud (OpenStack, Ubuntu LTS, Docker) läuft. Die Floating IP ist `195.15.196.156`. DNS A/AAAA von `app.historic-winterthur.ch` muss auf diese Floating IP zeigen.
