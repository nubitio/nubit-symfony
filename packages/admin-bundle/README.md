# nubitio/admin-bundle

> **Read-only split** of [`nubitio/nubit-symfony`](https://github.com/nubitio/nubit-symfony). Open issues and pull requests there. Commits here are overwritten on every split from `main`.

One-line backend for the Nubit admin stack. Install it, point [`@nubitio/react-admin`](https://www.npmjs.com/package/@nubitio/react-admin) at your API, and you have a CRUD admin system.

```bash
composer require nubitio/admin-bundle
```

Registers automatically:

- The **API Platform bridge** from `nubitio/api-platform`: `DataGridFilter`, translated OpenAPI docs with `x-crud` hints, pagination headers, domain-exception mapping.
- **Dual JWT auth**: `POST /api/auth/login`, `/api/auth/refresh`, `/api/auth/logout`, `/api/auth/change-password`, `GET /api/me`. Web clients get HttpOnly cookies; mobile/API clients get tokens in the body (`response_mode: json` or `X-Client-Type: android|ios`). Refresh tokens are rotated and stored hashed (Doctrine entity `nubit_refresh_token`); changing the password revokes every session and re-issues tokens for the current one. An access token ends with its session: after logout, a killed session or a refresh, the access token already issued is refused, not left to run until it expires (see [Sessions and the signing secret](#sessions-and-the-signing-secret)). Purge old tokens with `bin/console nubit:auth:purge-refresh-tokens`.
- **CSRF protection for cookie auth** (`nubit_admin.auth.csrf_protection`, on by default — see [CSRF policy](#csrf-policy-for-cookie-authenticated-mutations) below): `POST`/`PUT`/`PATCH`/`DELETE` requests authenticated via the `AUTH_TOKEN`/`REFRESH_TOKEN` cookie must carry a `X-CSRF-Token` header matching the readable `CSRF_TOKEN` cookie set on login/refresh. Bearer-token and `X-Api-Key` clients are exempt — the browser never attaches those automatically, so they are not exposed to CSRF the same way.
- **Mercure** (`nubit_admin.mercure.enabled: true`): issues the `mercureAuthorization` subscriber-JWT cookie on login/refresh so the React grids receive live updates. Replace `MercureCookieDecorator` to scope topics per tenant/user.
- **Fail-safe Mercure publishing** (`mercure.fail_safe`, on by default whenever MercureBundle is installed): API Platform publishes `mercure: true` updates after the flush, so a dead hub used to turn an already-persisted write into a 500 — clients retry and duplicate data. The bundle decorates the default hub: during HTTP requests publish failures are logged and swallowed (response stays 2xx, live refresh degrades to manual); in messenger workers and console commands they are rethrown, so routing `Symfony\Component\Mercure\Update` to an async transport keeps full retry/delivery semantics. Apps with a custom hub name decorate it themselves with `Nubit\AdminBundle\Mercure\FailSafeHub`.
- **Soft delete**: mark entities with `#[Nubit\ApiPlatform\Attribute\SoftDeletable]` and the registered Doctrine filter (`nubit_soft_delete`) hides rows whose `deleted_at` is set. Opt-in per entity by design.
- **Single-tenant defaults** for the `Nubit\Platform` contracts (registry, connection switcher, feature checker, quota enforcer) — multi-tenant apps override the aliases.
- **Autoconfiguration** for `GridVirtualFieldInterface` and `LoginResponseDecoratorInterface` implementations.
- **Discovery CLI**: `bin/console nubit:discover` lists API Platform resources, embedded-lines routes, and (when installed) sequence/workflow features.
- **Security audit CLI**: `bin/console nubit:security:audit` flags write operations with no `security:` expression (`--strict` for CI).
- **Opt-in modules**, each off by default and covered below: queued exports, identity lifecycle (2FA, invitations, API keys), granular permissions, issued documents (PDF), spreadsheet import, spreadsheet export, SSO/OpenID Connect, notifications (email + in-app), tenant backups, analytics outbox, audit trail, media library.
- **Embedded lines in docs**: `x-embedded-lines` on parent resources lets `SchemaCrudPage` infer `formDetail` line fields automatically. Set an explicit `route` on `#[EmbeddedLines]` (omitting it is deprecated).

## Setup

1. Import the routes (`config/routes/nubit_admin.yaml`):

```yaml
nubit_admin:
    resource: '@NubitAdminBundle/config/routes.php'
```

2. Wire the firewall (`config/packages/security.yaml`) — the bundle cannot define firewalls for you.
   **Apps with more than one user provider** (e.g. an extra admin firewall) must also alias the one
   the API uses, otherwise autowiring is ambiguous:

```yaml
# config/services.yaml
Symfony\Component\Security\Core\User\UserProviderInterface: '@App\Security\ApiUserProvider'
```


```yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
    providers:
        app_users:
            entity: { class: App\Entity\User, property: email }
    firewalls:
        api:
            pattern: ^/api
            stateless: true
            provider: app_users
            custom_authenticator: Nubit\AdminBundle\Auth\JWTAuthenticator
    access_control:
        - { path: ^/api/auth/(login|refresh), roles: PUBLIC_ACCESS }
        - { path: ^/api/docs, roles: PUBLIC_ACCESS }
        - { path: ^/api, roles: ROLE_USER }
```

3. Create the refresh-token table: `bin/console make:migration && bin/console doctrine:migrations:migrate` (the bundle's `RefreshToken` entity is auto-mapped).

## Sessions and the signing secret

**An access token ends with its session.** The two tokens of a pair are one
session: the access token carries `sid`, the `jti` of its refresh token. On
every authenticated request the bundle checks that this refresh token is still
active, so signing out, killing a session from the session list, changing the
password or refreshing all stop the access token at once. Without the check a
copied access token kept working for up to `access_token_ttl` after the user
signed out.

- It costs one read of `nubit_refresh_token` by its unique `jti` per
  authenticated request. `revoke_access_tokens_with_session: false` turns it
  off.
- It applies when the refresh-token store implements
  `AccessSessionStoreInterface`, as the bundled Doctrine store does. A custom
  store that does not is not asked, and its access tokens run until they expire.
- Tokens issued before the upgrade carry no `sid` and are accepted; they expire
  within one `access_token_ttl`.
- A client using an access token that was just replaced by a refresh gets a 401
  and must use the new one. Clients that refresh on 401 are unaffected.

**A refresh whose answer is lost.** Refresh tokens are single use, so a client
that loses the answer to a refresh keeps a token that no longer works, and the
user has to sign in again. For clients on bad connections:

```yaml
nubit_admin:
    auth:
        refresh_token_grace: 60   # seconds; 0 (the default) turns it off
```

A token replaced less than that many seconds ago can then be exchanged again.
Its replacement is revoked, so there is still one live session, and the window
is not extended by retrying. It closes early when the replacement is refreshed
in turn, signed out, killed, or revoked by a password change. The cost is that a
stolen token also works for those seconds. It needs a `cache.app` shared by
every server; without one a retry is refused, as when it is off.

**Use a dedicated signing secret, and rotate it without signing anyone out.**
`auth.secret` defaults to `APP_SECRET`, which Symfony also uses for other
signatures; a leak of it would let someone forge sessions. To move to its own
secret, or to replace a secret:

```yaml
nubit_admin:
    auth:
        secret: '%env(JWT_SECRET)%'              # new tokens are signed with this
        previous_secrets: ['%env(APP_SECRET)%']  # still accepted, never used to sign
```

Sessions issued under the old secret keep working and move to the new one at
their next refresh. Remove the entry after one `refresh_token_ttl`; from then on
the old secret opens nothing.

## CSRF policy for cookie-authenticated mutations

The API accepts the JWT either as a `Authorization: Bearer` header or as the
HttpOnly `AUTH_TOKEN`/`REFRESH_TOKEN` cookie. A cookie is attached by the
browser automatically, even on a cross-site request — `SameSite=Strict` on
both cookies (`CookieFactory`) already blocks the simple case, but it is not
a complete contract by itself: some reverse-proxy setups strip or rewrite
`Set-Cookie`, and a cross-subdomain deployment (`domain: .example.com`) opts
every subdomain back into being "same-site" for each other.

`CsrfProtectionListener` closes that gap with a stateless double-submit
token — no server-side session is needed, which matters because the `api`
firewall is `stateless: true`:

- On login and refresh, the bundle sets a **third**, JS-readable cookie:
  `CSRF_TOKEN` (same `Secure`/`SameSite` policy as the auth cookies, but not
  HttpOnly — the frontend has to read it).
- The frontend must read that cookie and send its value back as a
  `X-CSRF-Token` header on every `POST`/`PUT`/`PATCH`/`DELETE` request.
- The listener rejects (`403`) any such request that is cookie-authenticated
  (carries `AUTH_TOKEN` or `REFRESH_TOKEN`) and whose `X-CSRF-Token` header
  does not match the `CSRF_TOKEN` cookie.
- A cross-site page can make the browser attach the cookies, but same-origin
  policy stops it from *reading* `CSRF_TOKEN` to also set the header, so it
  cannot assemble a request that passes both checks — regardless of what
  SameSite enforcement a proxy in front of the app does or does not honor.

**Exempt by design**: requests authenticated with `Authorization: Bearer`
(mobile/API clients) or `X-Api-Key` (`ApiKeyAuthenticator`, identity module)
never carry the cookie automatically, so they are not vulnerable to CSRF the
same way and need no token — this keeps them usable with zero browser
coupling. `POST /api/auth/login` is exempt too: it is what issues the
`CSRF_TOKEN` cookie in the first place, so it cannot require a token that
does not exist yet (a stale cookie from a previous session must not block a
fresh login, the same call `JWTAuthenticator` already makes for the JWT
cookie itself).

**Reverse proxies and cross-subdomain deployments**: the policy needs no
special handling there — it never inspects `Origin`/`Referer` or depends on
SameSite being honored, only on the `CSRF_TOKEN` cookie and the header
reaching the app together. The one requirement is that `Set-Cookie` and
custom request headers both pass through unmodified end to end; a proxy that
strips either breaks the policy (and, for the CSRF cookie, breaks it closed
— the request is rejected, not silently allowed). Set `cookie_secure: true`
in production and terminate TLS before the app so `Secure` cookies survive
the hop.

Turn the policy off (`nubit_admin.auth.csrf_protection: false`) only if an
application enforces CSRF some other way in front of it (e.g. a strict
`Origin` allowlist at the edge) — turning it off does not weaken the
existing `SameSite=Strict` cookies, it only removes this extra check.

## Session profile (`GET /api/me`)

The React `SessionProvider` calls this on boot. Default response:

```json
{
  "username": "admin@example.com",
  "roles": ["ROLE_ADMIN"],
  "appProfile": "internal",
  "timeZone": "America/Lima"
}
```

`timeZone` is the zone the frontend must render timestamps in. Storage is always
UTC, so without it the client has nothing to format against.

| `app_profile` | Extra blocks |
| --- | --- |
| `internal` | none (single-org panel) |
| `saas` | `tenant` (when `TenantContext` is set), `features` (from `FeatureCheckerInterface::getEntitlements()`) |
| `hybrid` | same as `saas` — branch/context fields come from a custom `MeResponseBuilderInterface` |

Alias `MeResponseBuilderInterface` to add application-specific fields without forking the route.

## Money

Amounts are exact. `Nubit\Platform\Money\Money` holds an integer count of minor
units plus a currency; nothing in the stack converts it to a float, and every
operation that can lose precision demands a rounding mode rather than picking
one silently.

```php
use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use Nubit\ApiPlatform\Doctrine\Money\MoneyColumns;
use Nubit\Platform\Money\Money;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ApiResource]
class Invoice
{
    // Name the embedded property something other than the exposed field, mark
    // it #[Ignore], and set columnPrefix — see MoneyColumns for why.
    #[ORM\Embedded(class: MoneyColumns::class, columnPrefix: 'total_')]
    #[Ignore]
    private MoneyColumns $totalColumns;

    public function getTotal(): ?Money
    {
        return $this->totalColumns->toMoney();
    }

    public function setTotal(?Money $total): void
    {
        $this->totalColumns = MoneyColumns::fromMoney($total);
    }
}
```

That is all the wiring. The property is published as
`{ "amount": "1234.50", "currency": "EUR", "scale": 2, "minorAmount": 123450 }`
with `x-crud.format: money`, so `@nubitio/crud` renders a money field without
further configuration.

The amount travels as a **string**: a JSON number is an IEEE-754 double in every
JavaScript runtime, and publishing it as a number would undo the exactness at
the last step. `minorAmount` rides along for clients that want to compute in
integers.

Storage is three columns — `bigint` minor units, currency, scale — because an
ERP has to `SUM` and compare amounts in SQL, and none of that works against a
formatted string. The scale is stored rather than derived, so a row stays
readable independently of the currency table the application shipped that day.

```php
$unit  = Money::of('19.99', 'EUR');
$line  = $unit->multipliedBy(3);                          // exact, no rounding needed
$tax   = $line->multipliedBy('0.21', RoundingMode::HalfUp);
$total = $line->plus($tax);

// Splitting without losing a cent:
[$a, $b, $c] = $total->allocate([1, 1, 1]);               // always sums back to $total
```

Mixing currencies throws. So does an amount with more decimals than the currency
has, unless a rounding mode says what to do with them.

## Time

Timestamps are stored in UTC and displayed in the viewer's zone. Two settings:

```yaml
nubit_admin:
    time:
        default_timezone: 'America/Lima'  # used when neither user nor tenant states one
        enforce_utc: true                 # default
```

`enforce_utc` overrides Doctrine's `datetime_immutable` so values are both
written *and read* as UTC. Reading is the half that is easy to forget: the stock
type parses the stored string in PHP's default timezone, so a server set to
anything but UTC silently shifts every value it loads.

For a per-user or per-tenant zone, implement
`Nubit\Platform\Time\TimeZoneAwareInterface` on the entity that decides. The
resolution order is user → tenant → `default_timezone` → UTC, and the resolved
identifier is reported by `GET /api/me`.

## Reading grids that grew

Every grid is small on the day it ships. The ones that stop working are the ones
nobody decided anything about: page 4,000 of an offset-paginated table asks the
database to fetch and discard 80,000 rows, and the footer's `COUNT(*)` walks the
relation on top of that.

`#[GridScale]` is where a resource states which of those costs it will pay. API
Platform provides the mechanisms; this declares the intent and publishes it as
`x-grid-scale`, so the frontend paginates the way the backend expects.

```php
#[ApiResource(
    order: ['id' => 'DESC'],
    paginationPartial: true,
    paginationViaCursor: [['field' => 'id', 'direction' => 'DESC']],
)]
#[ApiFilter(RangeFilter::class, properties: ['id'])]
#[ApiFilter(OrderFilter::class, properties: ['id' => 'DESC'])]
#[GridScale(cursorField: 'id', exactCount: false, inlineExportLimit: 5000)]
class StockMovement { … }
```

All five lines are load-bearing. API Platform builds the next-page link as
`?id[lt]=…`, which is **ignored** without the RangeFilter — and without a
declared `order`, the cursor walks rows in whatever sequence the database felt
like. Either omission makes every page return the same rows, silently. The
bundle refuses to boot rather than let that ship.

Sorting by any other column is refused with a 400: a cursor walks one ordered
field, so another order makes pages repeat and skip rows. Ignoring the sort would
show the user an order they did not ask for; obeying it would show them a wrong
page.

`exactCount: false` (or `paginationPartial`) drops the `COUNT(*)`. The footer
still gets a number — `X-Estimated-Count`, read from PostgreSQL's planner
statistics in one indexed lookup — for unfiltered collections only. A filtered
count cannot be estimated, and a number that ignored the filter would be worse
than none.

## Queued exports (opt-in)

```yaml
nubit_admin:
    export:
        enabled: true
        queued: true
        directory: '%kernel.project_dir%/var/exports'
        inline_limit: 5000
        queued_format: xlsx           # or csv, which needs no dependency
```

Above the limit — per resource via `#[GridScale]` — an export becomes a job:

| Route | Purpose |
| --- | --- |
| `POST /api/exports/{resource}` | Queue one, carrying the grid's own query |
| `GET /api/exports` | What you have asked for |
| `GET /api/exports/{id}` | Status |
| `GET /api/exports/{id}/file` | The bytes, streamed. `202` while it runs |

Route `Nubit\AdminBundle\Export\Message\RunExport` to a transport. With the
notification module on, the requester is told when it finishes.

**Queued exports are XLSX, streamed.** They go through
[openspout/openspout](https://github.com/openspout/openspout), which appends each
row to the sheet as it arrives — measured at 4 MB of peak growth for 50,000 rows.
PhpSpreadsheet, which the inline export uses for its styling, totals and
validation, builds the entire workbook in memory before writing a byte, so it
cannot be the queued writer at any size that matters.

```bash
composer require openspout/openspout
```

The trade is features: no formulas, no data validation, no totals row. Those stay
on the inline export, which is a presentation artifact with a bounded row count;
this one is a data dump, and one that opens is worth more than a beautiful one
that never finishes. Set `queued_format: csv` for a writer that needs no
dependency at all.

Rows are streamed with `toIterable()` and detached as they go, so memory stays
flat regardless of size.

The requester's **row scope is reapplied in the worker**. A worker has no
session, and an export that dropped scope would hand a warehouse supervisor the
whole company in a spreadsheet — asynchronously, with nobody watching. If the
account no longer exists, the job fails rather than widening.

## Identity lifecycle (opt-in)

```yaml
nubit_admin:
    identity:
        enabled: true
        issuer: 'Acme ERP'                 # shown in the authenticator app
        user_class: App\Entity\User        # required: reset and invitations write to it
        user_identifier_property: email
        totp:
            required_for_all: false
            required_for_roles: ['ROLE_ADMIN']
        password_reset: { lifetime_minutes: 30, max_attempts: 5, window_seconds: 900 }
        invitations: { lifetime_days: 7 }
```

Add the public routes to `access_control` — whoever needs them is by definition
unable to sign in:

```yaml
- { path: '^/api/auth/password', roles: PUBLIC_ACCESS }
- { path: '^/api/invitations/[^/]+$', roles: PUBLIC_ACCESS }
- { path: '^/api/invitations/[^/]+/accept$', roles: PUBLIC_ACCESS }
```

**Second factor.** `POST /api/auth/totp` starts enrolment and returns the secret,
an `otpauth://` URI and ten recovery codes — the only time any of them is
readable. `POST /api/auth/totp/confirm` puts it in force; until then, scanning a
QR and closing the tab cannot lock anyone out. Sign-in then takes a `totpCode`
alongside the password; without one the login answers 401 so the client can
prompt.

A code is single-use: a TOTP code stays valid for its whole window, so an
observed one would otherwise be replayable for a minute and a half. Recovery
codes are stored hashed and consumed when used. `DELETE /api/auth/totp` and
regenerating recovery codes require `{ "code": "..." }` — a stolen access
cookie is not enough to turn the second factor off.

**Password recovery.** `POST /api/auth/password/forgot` always answers 204,
whether or not the address exists — anything else turns the endpoint into a way
to test who works at the customer. Requests are counted per identity *and* per
IP. The token is hashed, short-lived and single-use, asking again invalidates the
previous one, and completing a reset revokes every session.

Delivery is an event, not a mailer call: listen for
`Nubit\AdminBundle\Identity\Event\PasswordResetRequested` and send it however
the product sends things.

**Invitations.** `POST /api/invitations` with an email and roles requires
`ROLE_ADMIN`. The roles ride on the token, so the account exists with the right
authority from its first second. `UserInvited` carries the plaintext token for
delivery. Reset and invitation passwords must be at least 8 characters, same as
change-password.

**API keys.** `POST /api/api-keys` returns the key once; afterwards only the
prefix is visible. A caller lists, rotates and revokes **their own** keys;
administrators see every key. Creating a key for another username is an admin
action. A key authenticates **as a principal**, so permissions, row scope and
the audit trail keep working with no special case — an integration is a user
that never types a password. Present it as `X-Api-Key`, and register
`ApiKeyAuthenticator` alongside `JWTAuthenticator` in the firewall:

```yaml
custom_authenticators:
    - Nubit\AdminBundle\Auth\JWTAuthenticator
    - Nubit\AdminBundle\Identity\ApiKeyAuthenticator
```

`POST /api/api-keys/{id}/rotate` issues a replacement and revokes the old one in
one step, because done separately that is how an integration ends up either
broken or still holding a credential somebody thought was gone.

**Sessions.** `GET /api/auth/sessions` lists what is open — device, address, last
use — and `DELETE /api/auth/sessions/{id}` closes one. Revocation is scoped to
the owner: a session id is a small integer, and revoking by id alone would let
anyone sign anyone else out by counting upwards.

For anything the default user gateway cannot express, alias
`IdentityUserGatewayInterface` and write the three methods it names.

## Granular permissions (opt-in)

```yaml
nubit_admin:
    authorization:
        enabled: true
        enforce_by_default: true      # derive security: for operations that declare none
        super_roles: ['ROLE_SUPER_ADMIN']
```

Needs `symfony/expression-language` — the module derives `security:` expressions,
and refuses to compile without it rather than failing on the first request.

Permissions are `resource.action` and are **derived from the operations a
resource already declares**. Adding a `Delete()` creates `invoice.delete`;
removing the operation removes the permission. Nothing is maintained by hand,
because a hand-kept list drifts in the dangerous direction: an operation nobody
wrote a permission for stays reachable by everyone.

```php
#[ApiResource]                       // → invoice.read, invoice.create, invoice.update, invoice.delete
#[Authorized(actions: ['approve'], limited: ['approve' => 'total'])]
class Invoice { … }
```

`bin/console nubit:permissions:list` prints the catalogue (`--json` for tooling).

**Deny by default.** With `enforce_by_default`, every operation that declares no
`security:` gets the expression its permission implies. An explicit `security:`
always wins — inference fills the gap left by whoever did not think about
authorization, it never overrules whoever did.

**Roles are data.** The `Role` entity is an `ApiResource`, so the administration
screen is the CRUD engine reading the same contract as everything else:

```json
{
  "name": "ROLE_WAREHOUSE_SUPERVISOR",
  "label": "Warehouse supervisor",
  "permissions": ["movement.read", "movement.create", "movement.approve"],
  "limits": { "movement.approve": { "amount": "5000.00", "currency": "EUR" } }
}
```

`ROLE_*` stays the identity, so an application already built on Symfony roles
keeps working and adopts granularity where it needs it.

**Row scope** answers "which of *our* data is yours", which tenancy does not:

```php
#[RowScoped(field: 'warehouse', claim: 'warehouses')]
class StockMovement { … }
```

`claim` names an accessor on the user (`getWarehouses()`). Null means unscoped —
a manager. An empty list means scoped to nothing, because an account nobody
finished setting up is far more common than a deliberate grant of everything.
The restriction is applied inside the query, for collections **and** items:
restricting only the list leaves every hidden row one guessed identifier away.

**Limits** are checked in the voter, against the `Money` the record carries:

```php
$this->denyAccessUnlessGranted('invoice.approve', $invoice);
```

Comparing across currencies is refused rather than converted. A user holding a
permission through several roles gets the most permissive limit — adding a role
should feel like adding authority.

`GET /api/me` publishes the effective `permissions` and `limits`. That decides
what the UI offers, never what the API allows: the same permissions are enforced
in the voter, so a client that ignores the list gets a 403.

## Issued documents (opt-in)

```yaml
nubit_admin:
    documents:
        enabled: true
        async: false                  # true → render through Messenger
        weasyprint_binary: weasyprint
        storage: { local_directory: '%kernel.project_dir%/var/documents' }
```

An issued document is a **record**, not a rendering. Reprinting returns the
stored bytes; a template change six months from now must not rewrite invoices
that are already in someone else's hands. A correction emits a *new* document
referencing the one it replaces, and both stay readable.

```php
#[ApiResource]
#[Printable(template: InvoiceTemplate::class, numberProperty: 'number')]
class Invoice { … }
```

```php
final class InvoiceTemplate implements DocumentTemplateInterface
{
    public function render(object $resource, DocumentRenderContext $context): string
    {
        // Return HTML. The context carries the document number, the issue
        // instant and the display timezone, so the same template renders
        // identically from a request, a worker and a test.
    }
}
```

Templates are autoconfigured through `DocumentTemplateInterface` — no tag needed.

| Route | Purpose |
| --- | --- |
| `POST /api/documents/{resource}/{id}` | Issue. Idempotent: a second call returns the same document. |
| `POST /api/documents/{resource}/{id}?reissue=1` | Emit a correction superseding the current copy. |
| `GET /api/documents/{id}/file` | The exact issued bytes. `202` while a queued render is pending. |
| `GET /api/documents/{resource}/{id}` | Every copy ever issued, newest first. |

`{resource}` is the published resource segment (`invoices`), never a class name:
accepting a class name from a URL would let a caller name any class in the
application.

Each row stores a SHA-256 of the bytes, so a later reader can prove the archived
file is the file that was issued.

**Rendering** goes through `DocumentRendererInterface`. WeasyPrint is the bundled
implementation; replace that one service to render through Gotenberg, a headless
browser or a print service, and every issuing rule stays intact.

With `async: true`, issuing returns a `pending` document and a Messenger worker
completes it — route `Nubit\AdminBundle\Document\Message\RenderDocument` to a
transport. A redelivered message never re-renders a document that is already
ready.

The resource publishes `x-printable`, so `@nubitio/crud`'s `PrintButton` renders
without further configuration.

## Spreadsheet import (opt-in)

```yaml
nubit_admin:
    imports:
        enabled: true
        directory: '%kernel.project_dir%/var/imports'
        default_currency: EUR
```

```php
#[ApiResource]
#[Importable(fields: ['sku', 'name', 'price'], naturalKey: ['sku'], required: ['sku', 'name'])]
class Product { … }
```

Uploading **never writes business data**. The file is analysed and a report says
what applying would do — which rows insert, which update, and exactly what is
wrong with the ones that would fail, by the line number the user sees in their
spreadsheet. Only then can it be applied, in one transaction.

| Route | Purpose |
| --- | --- |
| `POST /api/imports/{resource}` | Upload (multipart field `file`) and dry-run. |
| `GET /api/imports/{id}` | The report. |
| `PATCH /api/imports/{id}` | Correct the column mapping and re-run the dry run. |
| `POST /api/imports/{id}/confirm` | Apply. Refused while any row is invalid. |

The **natural key** is what makes a corrected file safe to re-upload: without it,
fixing one row and uploading again duplicates every row that was already fine.

CSV (delimiter detected, BOM stripped) and XLSX (read-only, streamed) are read
out of the box. Values are coerced strictly — a cell that does not clearly mean
what the column needs becomes a row error rather than a zero or an epoch date.
`31/02/2026` is rejected rather than rolled into March.

Numbers deserve a note. `1.234,56` and `1,234.56` are the same amount written for
different readers and both are handled, but `1,234` is genuinely ambiguous and
reading it wrong moves an amount by a factor of a thousand. In `auto` it is
**refused with an actionable message**; send `numberFormat: dot|comma` to state
the file's convention.

Relations are out of scope in this version: a column naming a supplier still
needs application code.

The resource publishes `x-importable`, which `@nubitio/crud`'s `ImportPanel`
renders from.

## Embedded lines (master-detail forms)

Line entities that belong to a parent document use `#[EmbeddedLines]` on the
Doctrine class — the bundle registers `GET /api/{lines}` returning a **plain JSON
array** for SmartCrud `formDetail` reload (no Hydra envelope, no custom controller).

```php
#[EmbeddedLines(
    parentProperty: 'document',
    normalizationGroups: ['document:read'],
)]
#[ORM\Entity]
class SalesDocumentLine { ... }
```

Import embedded line routes in addition to the bundle routes:

```yaml
nubit_embedded_lines:
    resource: '@NubitAdminBundle/config/embedded_lines_routes.yaml'
```

On the parent processor, extend `AbstractEmbeddedLinesProcessor` to bind lines
before persist. Frontend:

```ts
formDetail: {
  propertyName: 'lines',
  url: embeddedLinesUrl('/api/sales_document_lines', 'document'),
  fields: [...],
}
```

## Runtime config (`GET /api/runtime-config`, opt-in)

Separate from `/api/me`: UI flags, defaults, capabilities, onboarding state — **free-form JSON**
defined by the application. Enable the route, implement the provider, alias it:

```yaml
# config/packages/nubit_admin.yaml
nubit_admin:
    runtime_config: true
```

```php
// src/Runtime/AppRuntimeConfigProvider.php
final readonly class AppRuntimeConfigProvider implements RuntimeConfigProviderInterface
{
    public function getConfig(): array
    {
        return [
            'ui' => ['showBranchPicker' => false],
            'defaults' => ['currency' => 'USD'],
        ];
    }
}
```

```yaml
# config/services.yaml
Nubit\AdminBundle\Runtime\RuntimeConfigProviderInterface: '@App\Runtime\AppRuntimeConfigProvider'
```

On the React side, `useRuntimeConfig()` from `@nubitio/react-admin` fetches the payload
(`RuntimeConfig` is `Record<string, unknown>` — type it per app). Disabled by default so
internal skeletons work with zero config.

## Mobile apps: push devices, attestation and telemetry (opt-in)

Routes only a phone calls. They follow the contract of
[`nubit-mobile`](https://github.com/nubitio/nubit-mobile) (`push`, `network` and `telemetry-otlp`), and all are off by default.

```yaml
# config/packages/nubit_admin.yaml
nubit_admin:
    push_devices:
        enabled: true
    client_telemetry:
        enabled: true
        endpoint: 'http://otel-collector:4318'
        headers: { 'X-Api-Key': '%env(OTEL_API_KEY)%' }
```

### Push devices

`POST /api/push-devices` registers where to notify the signed-in user; `DELETE /api/push-devices/{installationId}`
forgets it when they sign out. Both answer `204` and are safe to repeat. Enabling it adds the
`nubit_push_device` table (generate a migration).

```json
{ "installationId": "3f2c…", "token": "…", "provider": "fcm", "platform": "android", "app": "com.example.app" }
```

The bundle keeps the list; **sending is yours**. Ask `PushDeviceRegistry` whom to send to and tell it
when the provider reports a dead token:

```php
foreach ($this->devices->devicesOf($user->getUserIdentifier(), app: 'com.example.app') as $device) {
    $sent = $this->fcm->send($device->getToken(), $message);
    if ($sent->tokenIsUnregistered()) {
        $this->devices->forgetToken($device->getProvider(), $device->getToken());
    }
}
```

- An installation belongs to one user at a time: the next person who signs in on that phone takes it over.
- A token belongs to one installation: registering it again elsewhere removes the older row.
- A user can only forget their own installation, and no route lists devices or returns a token.
- **Known limit:** someone who signs out with no connection stays registered until the phone registers again,
  the provider reports the token dead, or `bin/console nubit:push-devices:purge` removes it for not having
  registered in `retention_days` (schedule it daily).

### Device attestation at sign-in

Lets the server ask a phone to prove it is the real app on a real device before a password sign-in.
The app asks for a single-use nonce, has the platform sign it, and sends the statement with the credentials:

```
POST /api/auth/attestation-nonce        → { "nonce": "9f…", "expiresIn": 120 }
POST /api/auth/login                     { "username": "…", "password": "…",
                                           "attestation": { "nonce": "9f…", "platform": "android", "statement": "<PEM chain>" } }
```

```yaml
nubit_admin:
    device_attestation:
        enabled: true
        mode: report                      # start here; switch to enforce once the logs are clean
        android:
            packages: ['com.example.app']
            cert_sha256: ['%env(APP_SIGNING_CERT_SHA256)%']
```

```yaml
# config/packages/security.yaml — the nonce is asked for before anybody is signed in
access_control:
    - { path: ^/api/auth/attestation-nonce$, roles: PUBLIC_ACCESS }
```

Android statements are Key Attestation certificate chains, verified by the
[`takya`](https://github.com/nubitio/takya) CLI (`takya verify-attestation`), which must be installed on the server.
For another verifier or platform, leave `android.packages` empty and alias your own
`DeviceAttestationVerifierInterface`.

- `report` logs every sign-in whose phone is not trusted (with the verifier's findings) and lets it through;
  `enforce` answers `401` with `Device attestation failed.`. Either way the verdict is on the request as the
  `_nubit_device_attestation` attribute.
- A nonce is good once and for `nonce_ttl_seconds`. It lives in `cache.app`, which therefore has to be shared by
  every server behind the login.
- It is checked before the password, so a refused phone learns nothing about the password.
- **What it does not do:** it only applies to sign-ins that declare one of `platforms` in `X-Client-Type`. A
  client that declares nothing is treated as the web. `enforce` stops a repackaged or instrumented app; refusing
  everything that is not the app is a decision for your application. Refresh and bearer requests are not attested.
- Without `android.revocation_list` (a copy of Google's attestation status list that you keep fresh) revoked
  keys are not detected.

### Telemetry from the apps

`POST /api/telemetry/v1/traces` and `/api/telemetry/v1/logs` take OTLP/JSON from a signed-in app and forward it to
your collector, so the collector's address and credentials never ship inside an app. Needs `symfony/http-client`.

- Every resource is stamped with `nubit.telemetry.source = client` and, when there is one, `tenant.id` — from the
  session, replacing whatever the app sent under those names. `enduser.id` is added only with `identify_users: true`.
- Limits: `max_body_bytes`, `max_records` per request and `max_requests_per_minute` per user (`413`, `413`, `429`).
- A collector that is down answers the app `503` with `Retry-After` and logs a warning; it is never a `500`.
- To keep the telemetry somewhere else, leave `endpoint` unset and alias your own `ClientTelemetrySinkInterface`.

## Idempotent writes (`Idempotency-Key`, opt-in)

A client that never got the answer to a `POST` cannot know whether the write happened, so it sends it
again — and without this, "again" is a second sale. Mobile apps that queue writes offline send every
one of them with an `Idempotency-Key` header for that reason.

```yaml
# config/packages/nubit_admin.yaml
nubit_admin:
    idempotency:
        enabled: true
```

Then generate a Doctrine migration (it adds `nubit_idempotency_key`) and schedule
`bin/console nubit:idempotency:purge` daily.

What a client gets, for `POST`, `PUT`, `PATCH` and `DELETE` requests of a signed-in user:

| Situation | Answer |
|---|---|
| First request with a key | Handled as usual. A 2xx answer is kept for `ttl_seconds`. |
| Same key, same request, already answered | The first answer again (status, body, `Content-Type`, `Location`, `ETag`) plus `Idempotency-Replayed: true`. Nothing runs. |
| Same key, same request, first one still running | `409` with `Retry-After`. |
| Same key, different body or query | `422` (`/errors/idempotency-key-reused`). |
| Key that is not 1–255 printable ASCII characters | `400`. |

What it does not do, on purpose:

- **Only a 2xx is kept.** A request that was refused (validation, permission, conflict, a 5xx) frees
  its key, so the retry runs again and can succeed.
- **A key is private** to one user, one host, one method and one path. The same key from another user
  or on another tenant subdomain is a different key. Requests without a signed-in user are left alone.
- **An answer that cannot be kept is not kept**: streamed and file responses, and bodies over
  `max_body_bytes`. A retry of those runs again.
- **A request that never answers** (a worker killed mid-request) holds its key for `lock_seconds`;
  after that the retry takes over. Keep it above your longest request.

The table lives in the application's database; with a database or a schema per tenant, in each
tenant's. The store is `IdempotencyStoreInterface` (`nubitio/api-platform`): alias your own
implementation to keep the keys elsewhere.

## Configuration (defaults shown)

```yaml
# config/packages/nubit_admin.yaml
nubit_admin:
    app_profile: internal   # internal | saas | hybrid
    auth:
        secret: '%env(APP_SECRET)%'   # >= 32 bytes (HS256); prefer a dedicated secret
        previous_secrets: []          # replaced secrets, still accepted for verification
        access_token_ttl: 3600
        refresh_token_ttl: 1209600    # 14 days
        refresh_token_grace: 0        # seconds a just-replaced refresh token can be exchanged again
        revoke_access_tokens_with_session: true  # an access token ends with its session
        cookie_secure: true
        csrf_protection: true         # require X-CSRF-Token on cookie-authenticated mutations
    time:
        default_timezone: 'UTC'       # reported by GET /api/me
        enforce_utc: true             # write *and read* datetime_immutable in UTC
    grid:
        approximate_count: false      # estimate the total instead of COUNT(*)
        approximate_count_threshold: 100000
    identity:
        enabled: false                # TOTP, password reset, invitations, API keys, sessions
        issuer: 'Nubit'
        user_class: null
        user_identifier_property: email
    authorization:
        enabled: false                # resource.action permissions, roles, row scope
        enforce_by_default: true
        super_roles: ['ROLE_SUPER_ADMIN']
        exempt_resources: []
    documents:
        enabled: false                # PDF issuing for #[Printable] resources
        async: false
        directory: documents
        weasyprint_binary: weasyprint
    imports:
        enabled: false                # spreadsheet import for #[Importable] resources
        directory: '%kernel.project_dir%/var/imports'
        default_currency: EUR
    api:
        translated_docs: true
        docs_locale: '%env(default::APP_API_LOCALE)%'
    mercure:
        enabled: false                # true → mercureAuthorization cookie on login/refresh
        secret: '%env(MERCURE_JWT_SECRET)%'
        topics: ['*']
        hub_path: /.well-known/mercure
        fail_safe: true               # dead hub never turns a successful write into a 500
    audit:
        enabled: false                # true → audit trail (see below)
        ignored_fields: [createdAt, updatedAt, password]
        purge_retention_days: 365
    analytics:
        enabled: false                # typed events → transactional Doctrine outbox
        redaction_hmac_key: ''        # use an env secret; empty drops confidential hashes
        deduplication_capacity: 10000 # bounded per-process fast-path
        batch_size: 100
        maximum_retry_delay: 3600
        retention_days: 30
        delivery_endpoint: ''        # HTTPS webhook; empty keeps fail-closed provider
        delivery_token: ''           # use an env secret
        delivery_timeout: 5.0
        allow_insecure_http: false    # local tests only
    media:
        enabled: false                # true → media library (see below)
        storage:
            filesystem: null          # FilesystemOperator service id (e.g. S3); null → local
            local_directory: '%kernel.project_dir%/var/uploads'
        directory: media              # sub-directory inside the storage
        purge_retention_days: 30
    export:
        enabled: false                # true → "xlsx" format, per resource via #[Exportable] (see below)
    oidc:
        enabled: false                # true → /api/auth/oidc/{provider}/… (see below)
        providers: {}                 # keyed by provider name
    notification:
        enabled: false                # true → NotificationDispatcherInterface (see below)
        from_address: ''              # "From" for the built-in email channel
        in_app:
            enabled: false            # true → Notification entity + GET /api/notifications
    backup:
        enabled: false                # true → pg_dump runner + nubit:tenant:backup (see below)
        storage:
            filesystem: null          # FilesystemOperator service id; null → local
            local_directory: '%kernel.project_dir%/var/backups'
        pg_dump_binary: pg_dump
        timeout_seconds: 300
    push_devices:
        enabled: false                # true → POST /api/push-devices, DELETE /api/push-devices/{installationId}
        providers: [fcm, apns]        # what the application can send through
        retention_days: 270           # nubit:push-devices:purge
    device_attestation:
        enabled: false                # true → POST /api/auth/attestation-nonce + check at sign-in
        mode: report                  # report | enforce
        platforms: [android]          # X-Client-Type values that are asked for a statement
        nonce_ttl_seconds: 120
        nonce_requests_per_minute: 30 # per IP; 0 disables
        android:
            packages: []              # with cert_sha256: verify with the takya CLI
            cert_sha256: []
            min_security_level: tee   # strongbox | tee | software
            takya_binary: takya
            revocation_list: null     # path to a copy of Google's attestation status list
            allow_unlocked: false
            timeout_seconds: 10.0
    client_telemetry:
        enabled: false                # true → POST /api/telemetry/v1/{traces,logs}
        endpoint: null                # OTLP/HTTP collector; null → alias ClientTelemetrySinkInterface
        headers: {}
        timeout_seconds: 3.0
        max_body_bytes: 262144
        max_records: 512
        max_requests_per_minute: 60   # per user; 0 disables
        identify_users: false         # true → stamp enduser.id
    idempotency:
        enabled: false                # true → Idempotency-Key on writes (see above)
        ttl_seconds: 86400            # how long an answer is kept
        lock_seconds: 60              # how long a running request holds its key
        max_body_bytes: 1048576       # larger answers are not kept
    runtime_config: false             # true → GET /api/runtime-config
    soft_delete: true                 # nubit_soft_delete Doctrine filter
    single_tenant_defaults: true
```

## Analytics outbox (opt-in)

Enable `nubit_admin.analytics.enabled`, generate a Doctrine migration, and publish typed
events through `AnalyticsPublisher`. The bundle maps `nubit_analytics_outbox`; its provider
calls `persist()` but deliberately does not call `flush()`, so the event commits atomically
with the business change:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

Call the publisher before the application's normal flush. Use a stable event ID. The table
has a unique constraint as the durable idempotency boundary. Payloads are sanitized before
persistence; exception text and original DTOs are never stored. Product/marketing consent
and the final delivery provider remain application extension points.

Alias `AnalyticsDeliveryProviderInterface` to the vendor adapter and route the ID-only
message asynchronously:

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        routing:
            Nubit\AdminBundle\Analytics\Message\DeliverAnalyticsOutbox: async
```

Run `nubit:analytics:dispatch-outbox` on a short schedule. Concurrent workers lock each row;
duplicate messages become no-ops after delivery. Provider failures are committed with an
exponential next-attempt time before being rethrown to Messenger. The built-in unavailable
provider fails closed until the application replaces the interface alias.
Schedule `nubit:analytics:purge-outbox` daily to remove delivered rows past retention;
undelivered rows are never purged by this command.

Alternatively set `delivery_endpoint` to use the built-in webhook adapter. It sends a
vendor-neutral JSON envelope with a bearer token, accepts HTTPS by default, never reads or
stores provider response bodies, and reports only the HTTP status on failure. A small gateway
can translate this envelope to PostHog, Segment or an internal warehouse API.

## Audit trail (opt-in)

`audit.enabled: true` records field-level before/after diffs for entities
marked `#[Nubit\ApiPlatform\Attribute\Auditable]` (creates, updates, deletes —
captured from the Doctrine change set, written to `nubit_audit_log` in the
same request, attributed to the authenticated user). Serve them to the
`AuditTrailPanel` in `@nubitio/react-admin`:

```php
#[Auditable]                       // or #[Auditable(resource: 'products')]
#[ORM\Entity]
class Product { ... }
```

```ts
defineResource('/api/products', {
  auditTrail: { enabled: true, apiUrl: (id) => `/api/audit-trail/product/${id}` },
})
```

`GET /api/audit-trail/{resource}/{id}` returns newest-first entries in the
panel shape: `[{ id, timestamp, user, action, changes: { field: { before, after } } }]`.
Relations collapse to their id; `ignored_fields` are excluded from diffs;
collection contents are not audited. Create the table with a migration and
schedule `bin/console nubit:audit:purge`.

## Media library (opt-in)

`media.enabled: true` exposes a ready-made upload pipeline matching
`fileField()` / `imageField()` in `@nubitio/react-admin` (instant upload —
the form submits only the media IRI):

- `POST /api/media` — traditional `multipart/form-data` upload (field `file`),
  returns `{ id, path, originalName, mimeType, size }` where `path` is the
  resolved public URL.
- `GET /api/media/{id}` / `DELETE /api/media/{id}` — delete is a **soft**
  delete; files are removed later by `bin/console nubit:media:purge`
  (schedule it — instant uploads orphan files when forms are abandoned).
- `GET /api/media/{id}/file` — default streaming endpoint, works for any
  Flysystem storage behind the same `/api` firewall.

Storage is **local disk by default** (zero config). For S3 (or anything
Flysystem speaks), point `media.storage.filesystem` at a `FilesystemOperator`
service — e.g. with [oneup/flysystem-bundle](https://github.com/1up-lab/OneupFlysystemBundle):

```yaml
nubit_admin:
    media:
        enabled: true
        storage:
            filesystem: 'oneup_flysystem.default_filesystem_filesystem'
```

To serve direct S3/CDN URLs instead of streaming through PHP, implement
`Nubit\AdminBundle\Media\MediaUrlResolverInterface` and alias it in
`services.yaml`. Create the table with a migration (`doctrine:migrations:diff`
picks up `nubit_media` once enabled). Reference uploads from your entities as
a plain `ManyToOne` to `Nubit\AdminBundle\Media\Entity\Media`.

## Spreadsheet export (opt-in)

`export.enabled: true` registers `xlsx` as an API Platform **format** and
installs the machinery. Resources then opt in one at a time:

```php
use Nubit\ApiPlatform\Attribute\Exportable;

#[ApiResource]
#[ApiFilter(DataGridFilter::class)]
#[Exportable]
class Product { /* … */ }
```

```bash
curl -b cookies 'https://api.example.com/api/products.xlsx' -o products.xlsx
# or: -H 'Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
```

An export streams **every row matching the query, with pagination removed** —
a far wider read than the paginated grid the same user sees. That is why the
attribute is required rather than assumed: a resource holding payment
schedules or personal data should not gain a whole-table dump because a
sibling resource needed a spreadsheet. Without `#[Exportable]` the format is
removed from the resource's operations, so API Platform answers **406 Not
Acceptable** and the OpenAPI document does not advertise it.

Unlisted, the attribute covers the resource's `GET` operations only. Pass
`operations:` to narrow it further:

```php
#[Exportable(operations: ['_api_/products{._format}_get_collection'])]  // collection only
```

Operation `security:` expressions still apply — the export is the same
operation, answered in another format.

The encoder serializes whatever the normal normalizer chain already produced,
so groups, `x-crud` hints and computed properties apply unchanged: a
collection becomes one row per item, an item becomes a one-row workbook.
Anything else (an empty result, a scalar) encodes as an empty workbook rather
than failing. A `Content-Disposition` filename is added automatically
(`products-2026-08-20.xlsx`) so browsers download instead of rendering bytes.

Requires **`phpoffice/phpspreadsheet` with `ext-zip` and `ext-gd`** — the
package is a `suggest`, so enabling the feature without it throws at container
build with a message naming what to install.

Frontend counterpart: `permissions: { canExport: true }` on `defineResource`
renders the grid's Export button, which exports every row matching the current
filters and sort (pagination dropped), not the page on screen. The two gates
are independent and both default to off — the button hides an endpoint the
user could still call, so `#[Exportable]` is the one that actually restricts
access.

For hand-built exports with column control, totals rows and cell validation,
use `Nubit\Platform\Export\XlsExporter` and friends directly instead.

## SSO / OpenID Connect (opt-in)

`oidc.enabled: true` adds an authorization-code + PKCE login against any
OpenID Connect-compliant IdP (Okta, Entra ID, Google Workspace, Auth0,
Keycloak…). Integration is by **issuer discovery**, so there is no
provider-specific SDK:

```yaml
nubit_admin:
    oidc:
        enabled: true
        providers:
            okta:
                issuer: 'https://example.okta.com'       # {issuer}/.well-known/openid-configuration must resolve
                client_id: '%env(OKTA_CLIENT_ID)%'
                client_secret: '%env(OKTA_CLIENT_SECRET)%'
                scopes: ['openid', 'email', 'profile']   # default
                redirect_uri: 'https://api.example.com/api/auth/oidc/okta/callback'
                post_login_redirect_uri: 'https://app.example.com/'
```

Two things the bundle deliberately does not decide for you:

```yaml
# config/packages/security.yaml — add the authenticator to the API firewall
firewalls:
    api:
        custom_authenticators:
            - Nubit\AdminBundle\Auth\Oidc\OidcAuthenticator

# config/services.yaml — provisioning policy is app-owned (this bundle does
# not know your User class, same as TokenClaimsProviderInterface)
Nubit\AdminBundle\Auth\Oidc\OidcUserResolverInterface:
    alias: App\Security\OidcUserResolver
```

`resolve(array $claims, OidcProviderConfig $provider): UserInterface` decides
everything policy-shaped: look up by `sub`/`email`, JIT-provision on first
login, reject unknown users, map IdP groups to roles. Throw
`OidcAuthenticationException` to refuse.

- Login starts at `GET /api/auth/oidc/{provider}/redirect` — a **top-level
  browser navigation**, not an XHR. `GET /api/auth/oidc/{provider}/callback`
  is handled by the authenticator; both routes need `PUBLIC_ACCESS`.
- `state`/`nonce`/PKCE verifier round-trip in an HMAC-signed `OIDC_FLOW`
  cookie (10 min TTL, `SameSite=Lax` — `Strict` would be dropped on the way
  back from the IdP and break every login). There is no server-side session.
- On success the callback issues the **same token pair as password login**, so
  from `GET /api/me` onward an SSO session is indistinguishable from a normal
  one. Failures redirect to `post_login_redirect_uri` with `?error=oidc_failed`
  and log the real reason — the query string never carries it.
- ID tokens are verified against the provider's JWKS by `kid` (the token
  header's `alg` is never trusted) plus `iss`, `aud`, `nonce` and `azp`: a
  multi-audience token with no `azp`, or one naming another client, is
  rejected.
- Needs `symfony/http-client` (discovery, JWKS, token exchange) and
  `symfony/cache` (caches discovery + JWKS for an hour).

## Notifications (opt-in)

`notification.enabled: true` registers a channel-agnostic dispatcher. Domain
code describes *what happened*; channels decide how it is delivered:

```php
use Nubit\Platform\Notification\Contract\NotificationDispatcherInterface;
use Nubit\Platform\Notification\NotificationMessage;

$dispatcher->dispatch(new NotificationMessage(
    recipient: $user->getUserIdentifier(),   // a plain identifier string, not a User FK
    subject: 'Invoice INV-0042 confirmed',
    body: 'The invoice was confirmed and is awaiting payment.',
    channels: ['email', 'in_app'],           // [] means every registered channel
    context: ['html' => $renderedHtml],      // channel-specific extras
));
```

Dispatch goes through **Messenger**, so a slow mail server never blocks the
request. Route `NotificationMessage` to a transport in `messenger.yaml` to
make it genuinely async — it runs synchronously otherwise.

- **`email`** — needs `symfony/mailer` and `notification.from_address`. Reads
  `context['html']` for a HTML part. The channel is skipped entirely when no
  mailer service is available — whether because `symfony/mailer` isn't
  installed or because `framework.mailer` was never configured — so in-app-only
  setups don't need one.
- **`in_app`** (`notification.in_app.enabled: true`) — maps `nubit_notification`
  and exposes it as an `#[ApiResource]`: `GET /api/notifications` (`mercure: true`)
  and `PATCH /api/notifications/{id}` with `{ "read": true }`. Run
  `doctrine:migrations:diff` after enabling. Visibility is enforced by a
  Doctrine filter (`nubit_notification_recipient`) whose parameter comes from
  the authenticated token, not the request — there is no `recipient` filter to
  bypass.
- **Custom channels** — implement `NotificationChannelInterface`
  (`getIdentifier()` + `send()`); it is autoconfigured onto
  `nubit.admin.notification_channel`. Slack, SMS and push belong here.

Frontend counterpart: `useNotifications()` and `<NotificationPanel>` in
`@nubitio/admin`.

## Tenant backups (opt-in)

`backup.enabled: true` registers a PostgreSQL `TenantBackupRunnerInterface`
plus `bin/console nubit:tenant:backup <tenant> [--type=full] [--dry-run]`:

```yaml
nubit_admin:
    backup:
        enabled: true
        storage:
            filesystem: null          # FilesystemOperator service id; overrides local_directory
            local_directory: '%kernel.project_dir%/var/backups'
        pg_dump_binary: pg_dump       # must be on PATH
        timeout_seconds: 300
```

`pg_dump --format=custom`, with credentials read from the Doctrine connection
rather than re-parsed from `DATABASE_URL`, invoked through `Process` with an
argument array (never a shell string) and the password passed via `PGPASSWORD`
so it never appears in `ps aux`. Dumps are written through Flysystem, so
"local disk vs S3" is only which filesystem you point it at.

Scope is deliberately narrow: PostgreSQL only (it throws on any other driver
instead of writing a partial dump), and there is no backup-history table — the
returned `id` is a timestamp. Implement `TenantBackupRunnerInterface` yourself
for other engines or for a queryable history.

## Security audit

`bin/console nubit:security:audit` lists every POST/PUT/PATCH/DELETE operation
with no `security:` expression. Routes under `/api` already require `ROLE_USER`
via `access_control`, so an unguarded operation is not world-open — it is
reachable by *any authenticated user*, whatever their role. That is the right
default for most reads and a common accident on writes. `--strict` exits
non-zero, which makes it usable as a CI gate. Always registered; no config.

### Guarding the bundle's own routes

API Platform operations take a `security:` expression. The routes the bundle registers itself — media
upload, the audit trail, issued documents, spreadsheet imports and queued exports — are plain
controllers, so by default they ask only for the firewall's `ROLE_USER`: any signed-in user can use
them. Each module has one `security` key that takes a Symfony expression, so the application can say
who may, with the permissions it already has:

```yaml
nubit_admin:
    media:
        upload_security: "is_granted('catalog.edit') or is_granted('settings.edit')"
    audit:
        read_security: "is_granted('catalog.edit')"
```

| Key | Guards | `subject` holds |
| --- | --- | --- |
| `media.upload_security` | `POST /api/media` | — |
| `audit.read_security` | `GET /api/audit-trail/{resource}/{id}` | `resource`, `id` |
| `documents.security` | issue, history and download of issued documents | `resource`, `id` or `document` |
| `imports.security` | start, show, remap and confirm an import | `resource` or `session` |
| `export.queued_security` | request, list, show and download queued exports | `resource` or `job` |

The expression is evaluated by Symfony's expression voter, so `user`, `is_granted()` and `role_names`
are available, plus `subject` (an array, e.g. `subject['resource'] == 'product'`). `null` — the
default — changes nothing, and it stacks with the checks the controllers already make (owner scope,
`ROLE_ADMIN`, the `authorization` module): the expression only adds a gate in front. A configured
expression needs `symfony/expression-language`; without it the container refuses to compile instead of
failing on the first request.

## Clients

**Web (`@nubitio/core`)** — works out of the box: login stores HttpOnly cookies; `CoreProvider` auto-refreshes via `auth/refresh`.

**Android / API** — send `response_mode: "json"` on login (or the `X-Client-Type: android` header on every auth call):

```json
POST /api/auth/login
{ "username": "user@example.com", "password": "...", "response_mode": "json" }
→ { "user": {...}, "token": "...", "refreshToken": "...", "expiresAt": 1789... }
```

Refresh with `{ "refreshToken": "..." }` in the body; send `Authorization: Bearer <token>` on every request.

## Extension points

| Hook | Purpose |
| --- | --- |
| `MeResponseBuilderInterface` | Shape `GET /api/me` (session profile for `@nubitio/react-admin`) — alias your implementation to add branch, currency, or domain context |
| `RuntimeConfigProviderInterface` | Shape `GET /api/runtime-config` (UI flags, defaults, capabilities) — alias your implementation; enable with `runtime_config: true` |
| `TokenClaimsProviderInterface` | Add claims (user id, role, branch, tenant) to JWTs and shape the login response `user` payload — alias your implementation over the default |
| `LoginResponseDecoratorInterface` | Attach extra cookies to the web login/refresh response (e.g. a Mercure subscriber JWT) — autoconfigured by interface |
| `RefreshTokenStoreInterface` | Swap the Doctrine store for Redis/other |
| `OidcUserResolverInterface` | Map verified ID token claims to an app user (lookup, JIT provisioning, role mapping) — **required** when `oidc.enabled` |
| `NotificationChannelInterface` | Extra delivery channels (Slack, SMS, push) — autoconfigured by interface |
| `TenantBackupRunnerInterface` | Replace the PostgreSQL/`pg_dump` runner for other engines or a queryable history |
| `MediaUrlResolverInterface` | Emit direct S3/CDN URLs for media instead of the streaming route |
| `GridVirtualFieldInterface` | Grid fields without ORM mapping — autoconfigured by interface |
| `Nubit\Platform` tenant/feature/quota aliases | Override for multi-tenant SaaS |

## License

MIT
