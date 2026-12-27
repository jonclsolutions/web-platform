<!--
  @file README.md
  @path docs/apps/booking/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application JS Rezervace (booking): what it does, where
    its code lives, its pages, API, tables, permissions, hooks into the core, embedding and tests.
  @dependencies api/app/Apps/Booking, erp/src/app/apps/booking, api/tests/Apps/Booking
-->

# JS Rezervace (booking)

Rezervační události s vlastním odkazem a nastavením (pevné časy nebo volný začátek s délkou
pobytu, kapacita v rezervacích nebo osobách, okno rezervací, výjimky na data, pole formuláře),
veřejné stránky rezervací vedle webu, potvrzovací e-mail s `.ics` a odkazem na zrušení
a rezervace v administraci (vytvoření i nad kapacitu, zrušení, docházka, interní poznámka).

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Booking` (manifest `BookingApp.php`, `routes.php`, `config.php`) |
| Frontend | `erp/src/app/apps/booking` (manifest `booking.app.ts`, `admin/`, `public/`) |
| Testy | `api/tests/Apps/Booking` (`php artisan test --testsuite Booking`), specy vedle kódu |
| Manuál administrace | `api/app/Apps/Booking/Resources/knowledge-base` |

## Stránky

| Administrace (`/admin/booking/…`) | Veřejně |
|---|---|
| `dashboard`, `reservations`, `events`, `events/:id`, `texts` + `texts/editor` (vizuální editor), `settings`, `logs` | `/booking` (přehled), `/booking/:slug` (událost), `/booking/link/:token` (tajný odkaz), `/booking/cancel/:token`, `/booking/maintenance`, `/booking/embed/…` (vložení do webu) – s jazykem v adrese |

## API, data, oprávnění

- API: `booking/…` (administrace, `auth:sanctum` + oprávnění), `booking/public/…` (limity
  požadavků, údržba `booking.active`, nová rezervace přes `public-form` + `PublicFormGuard`).
- Tabulky `booking_*`: události, pravidla, výjimky, rezervace, příjemci e-mailů, nastavení, log.
  Odkaz na zrušení se ukládá jen jako SHA-256, IP jen jako otisk.
- Oprávnění: `view-booking` (záložka), `booking-view-dashboard`, `booking-view-logs`,
  `booking-set-maintenance-mode`, `booking-settings-view` / `-update`, `booking-events-manage`,
  `booking-reservations-view` / `-manage`.
- Napojení na core (`BookingApp`): údržba a pauza, retence (anonymizace po konci, otisky IP),
  kalendář, upozornění, okamžité aktualizace (`booking.reservations.changed`), historie záznamů,
  texty po jazycích, sitemap a `robotsDisallowed()` (tajné odkazy), vložení do webu (`embeds()`).
- Tajný odkaz otevřený v záložce si `BookingPublicService` pamatuje jen v paměti stránky: seznam `/booking` pak první
  ukáže jeho událost (`linkedEvent()`; veřejnou událost pozná podle `public_ref` a neopakuje ji).
- E-maily administrátorům o nových rezervacích jsou opt-in a ve výchozím stavu vypnuté.

## Další dokumenty

- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
- [docs/security.md](../../security.md) – bezpečnost a GDPR platformy
