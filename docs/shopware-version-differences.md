# Shopware Lane Differences

This file documents the practical differences between the supported Shopware lanes so we do not
rediscover the same issues during `6.5`, `6.6`, and `trunk` validation.

The goal is not to describe every Shopware difference. It is a working list of the differences that
already affected `SwagAgenticCommerce` development, administration builds, browser validation, or
local lane tooling.

## Quick Matrix

| Topic                                      | `6.5.x`                              | `6.6.x`                                  | `trunk`                                                      |
| ------------------------------------------ | ------------------------------------ | ---------------------------------------- | ------------------------------------------------------------ |
| Admin build mode                           | `webpack`                            | `webpack` and `vite`                     | `vite`                                                       |
| Settings group for UCP                     | `shop`                               | `shop` fallback unless `commerce` exists | `commerce`                                                   |
| Admin card implementation                  | legacy `sw-card` is common           | mixed                                    | Meteor `mt-card` is common                                   |
| Plugin admin public output used at runtime | legacy `static/*` plus loader bridge | can hit both legacy and Vite paths       | Vite assets                                                  |
| Discovery support                          | unavailable                          | unavailable                              | available only when the trunk bridge exists                  |
| MCP transport                              | never                                | never                                    | from 6.7.12, see [MCP Tool Visibility](#mcp-tool-visibility) |
| URL field reports a cleared value          | no                                   | from `6.6.9.0`                           | yes                                                          |
| Local PHP runtime                          | `8.2`                                | `8.3`                                    | `8.4`                                                        |

## MCP Tool Visibility

The MCP transport is offered when core's `StoreApiMcpServerController` exists (first in
`v6.7.12.0`), and on 6.7.12 and 6.7.13 only with the `MCP_SERVER` feature flag active.
`/.well-known/ucp` advertises it on exactly those lines, which the `UcpProtocol` acceptance project
(`mcp.spec.ts`) asserts.

The UCP MCP tools belong to the `ucp` toolset, not to core's `discovery` group, whose tools are
listed on every Store API session. What the first `tools/list` of a fresh session contains:

| Shopware               | `/ucp/mcp`              | `/store-api/_mcp`         | Mechanism                                    | Evidence                        |
| ---------------------- | ----------------------- | ------------------------- | -------------------------------------------- | ------------------------------- |
| 6.5.x, 6.6.x, < 6.7.12 | no MCP transport        | no Store API MCP endpoint | none                                         | source                          |
| 6.7.12 to 6.7.13       | every tool              | every tool                | no progressive disclosure in core            | source                          |
| 6.7.14.x               | UCP and discovery tools | UCP and discovery tools   | `AdvertiseUcpToolsWithoutToolsetPinningPass` | CI `shopware-matrix (6.7.14.x)` |
| 6.7.15 and later       | UCP and discovery tools | discovery tools only      | `/ucp/mcp` pins `?toolsets=ucp`              | CI `shopware-matrix (trunk)`    |

- The pin is used when core defines `McpToolsetRegistry::ALL_TOOLSETS` (from 6.7.15.0); otherwise
  the compiler pass adds the UCP tools to core's default list.
- Core reads `?toolsets=` only from the main request, so the pin goes on the `/ucp/mcp` request
  before the internal sub-request to `/store-api/_mcp`.
- A plain Store API client on 6.7.15 or later reaches the UCP tools with `?toolsets=ucp` or
  `shopware-toolset-enable`.
- On `/store-api/_mcp` the UCP tools use the sales channel of `sw-access-key`, not the one the host
  belongs to. `/ucp/mcp` resolves the host first and passes on that sales channel's key.
- When the host is not a domain of that sales channel, one of its domains supplies the base URI,
  language and currency: the domain flagged `is_external_storefront` (Headless channels, from
  6.7.14.0), then the domain in the language and currency of `sw-language-id` and `sw-currency-id`
  (else of the channel defaults), then the oldest. The host of the request is never used, because on
  a Composable Frontends shop it is the API's host, not the shop's.
- A sales channel without a domain, typically a Headless one, is served there only with a profile
  domain (`bin/console ucp:config:set --sales-channel=<id> --profile-domain=<shop URL>`). It then
  supplies the base URI, the profile URL, order links and the OAuth issuer (identity linking needs
  it on https), and language and currency are the channel defaults. Without a profile domain the
  tools answer `endpoint_not_found` with a message that asks for one.
- The other UCP routes of such a channel answer on the host of its profile domain, which the
  frontend has to forward to Shopware: `/.well-known/ucp` and `/.well-known/ucp/<version>`, the REST
  endpoints `/ucp/v1/...` and `/ucp/<version>/v1/...`, `/ucp/mcp`, and the A2A, embedded and OAuth
  routes (`/.well-known/agent-card.json`, `/.well-known/oauth-authorization-server`,
  `/.well-known/oauth-protected-resource`, `/ucp/...`) of the transports and capabilities it
  enables. The forwarded request must reach Shopware with `Host` set to the profile domain's host,
  or with `X-Forwarded-Host` (and `X-Forwarded-Proto`) from a proxy Symfony trusts
  (`framework.trusted_proxies`, `trusted_headers`): RFC 9421 signatures cover `@authority` and
  `@target-uri`, and the webhooks the channel sends name `<profile domain>/.well-known/ucp`, which
  an agent platform fetches to verify them. Such a profile domain has no path: the forwarded paths
  are routed as they are.
- The Storefront refuses every path but an API one on a host that is no sales channel domain.
  `ProfileDomainRequestTransformer` lets the UCP routes above through on a profile domain and keeps
  every other path refused. A sales channel domain always wins over a profile domain, and a profile
  domain two sales channels configure is served for neither; `ucp:config:validate` reports both
  conflicts as errors.
- A sales channel in maintenance stays in maintenance on its profile domain. On a domain the
  Storefront answers every route without `allow_maintenance`, the UCP ones included, with `307` to
  `/maintenance`, a path a profile domain does not serve. On a profile domain the UCP routes answer
  `503 service_unavailable` with `Cache-Control: no-store` instead, and an address on the channel's
  maintenance allowlist is served as on a domain. The request carries the same maintenance
  attributes as on a domain, `sw-maintenance-ip-allowlist` only where the Shopware version defines
  it (from 6.7.13) and `sw-maintenance-ip-whitelist` always, so the HTTP cache treats it alike.

## Rules We Must Keep

- Always validate both:
  - admin build succeeds
  - admin UI actually loads in the browser
- Always validate both:
  - storefront build succeeds
  - storefront UI actually loads in the browser
- Keep all Shopware-line-specific branches commented in code.
- Run the three lanes next to each other. Do not switch a single active lane.
- Keep Shopware, plugin, and SDK checkouts two-way synced per lane.

## Administration Differences

### 6.5.x

- `6.5` still uses the legacy administration pipeline heavily.
- The plugin is discovered through a legacy entrypoint under:
  - `src/Resources/public/administration/js/swag-agentic-commerce.js`
- The runtime can still consume legacy built assets from:
  - `src/Resources/public/static/*`
- If those legacy static files are stale, the browser can show old labels, old Twig overrides, or
  old module registration behavior even when the source under
  `src/Resources/app/administration/src/*` is already correct.
- `6.5` does not expose the newer `commerce` settings group in the same way as `trunk`. UCP must
  fall back to `shop`.
- A green webpack build alone does not prove the module is correct on `6.5`. The `UcpAdmin`
  acceptance project checks it in a browser.
- The local storefront dependency install can fail on arm64 because Puppeteer tries to download
  Chromium during `npm install`.
- For `6.5` storefront dependency installation, set:
  - `PUPPETEER_SKIP_DOWNLOAD=1`
  - `PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=1`

### 6.6.x

- `6.6` is the transition lane.
- Both administration build paths must be considered valid targets:
  - `webpack`
  - `vite`
- UCP settings placement still needs the `shop` fallback unless the lane exposes the `commerce`
  group.
- A module can build in one mode and break in the other. The 6.6 acceptance lane builds with the
  lane's default tool only, so a change that depends on the build mode needs a browser check in the
  other mode too.

### trunk

- `trunk` is the cleanest reference lane for current administration behavior.
- UCP belongs under the `commerce` settings group.
- Meteor `mt-card` layout behavior is common here, so spacing fixes must target both `sw-card` and
  `mt-card`.
- `trunk` is usually the most truthful lane for current UX work.

## Sales Channel Page Differences

- The UCP shortcut on the native sales-channel detail page must be appended to the API section, not
  the whole page.
- The correct override block is:
  - `sw_sales_channel_detail_base_options_api`
- Do not override the root sales-channel detail block. That can hide the native Shopware
  configuration tabs and leave only our shortcut card visible.
- The shortcut title should stay:
  - `Agent access`
- The action should stay:
  - `Configure UCP`

## Version Label Differences

- Shopware core's own left sidebar developer version label is not ours.
- It can still show raw values like:
  - `6.5.9999999.9999999 Developer Version`
- Our UCP module must format the version summary itself.
- For dev branches that contain placeholder numbers like `9999999`, the UCP page should show:
  - `6.5-dev`
  - `6.6-dev`
  - `6.7-dev`
- Do not treat the core sidebar label as proof that our formatting is wrong. Check the UCP overview
  card itself.

## UCP SDK Listener Safety

- The SDK request listener must only touch UCP routes.
- The SDK exception listener must only format UCP-route exceptions.
- If the exception listener is global, unrelated Shopware failures such as `/admin` can degrade into
  raw UCP JSON documents instead of normal admin error handling.
- This already happened on `6.5`, so this is now a regression-sensitive rule.

## Local Lane Runtime Traps

### JWT key permissions

- On local lanes, `/admin` can fail with `500` if:
  - `config/jwt/public.pem`
  - `config/jwt/private.pem` are too permissive.
- Local fix inside the lane container:
  - `chmod 600 /var/www/html/config/jwt/*.pem`
- If `/admin` suddenly returns JSON or `500`, check this early.

### Mutagen / container sync

- Lanes run in parallel. There is no active-lane switch in the intended workflow.
- Use `$HOME/scripts/agentic-commerce/ensure-lane-sync {65|66|trunk}` to start a lane and ensure its
  persistent sync sessions are healthy.
- `$HOME/scripts/dev-startup.sh` delegates the three agentic lanes to that helper, so a reboot
  startup must not recreate plugin/SDK sessions as one-way replicas.
- Base Shopware, plugin, and SDK sync sessions must be `two-way-resolved`.
- The two-way sessions are required so container-side fixes, generated assets, public bundle output,
  and formatter output are visible in the host checkouts.
- Base Shopware syncs must still ignore the separately synced runtime checkouts:
  - `/custom/plugins/SwagAgenticCommerce`
  - `/custom/ucp-php-sdk`
- Base Shopware syncs must also ignore installed plugin admin bundles:
  - `/public/bundles/swagagenticcommerce`
- Base Shopware syncs must still ignore heavy runtime dependency/state folders:
  - `/vendor/`
  - `**/node_modules/`
  - `/var/`
- Plugin syncs must ignore generated plugin admin bundles:
  - `/src/Resources/public/`
- `var/plugins.json` is lane-local generated Shopware metadata. Never copy it between lanes or sync
  it from the plugin checkout; rerun `bundle:dump` or the admin smoke script when the admin shell
  does not advertise UCP.
- Do not run multiple lanes against the same container name. Two-way sync is safe only because each
  lane now has its own container target.
- Use `$HOME/scripts/agentic-commerce/sync-status` before blaming a lane. It prints the Mutagen mode
  and container file presence for every lane.

### Compose targeting

- The Compose service is intentionally named `web` in every lane. Service names are project-local;
  the project/container names are what make them unique.
- Prefer the lane helpers when jumping into containers:
  - `$HOME/scripts/agentic-commerce/lane-shell 65`
  - `$HOME/scripts/agentic-commerce/lane-shell 66`
  - `$HOME/scripts/agentic-commerce/lane-shell trunk`
- For one-off commands, use:
  - `$HOME/scripts/agentic-commerce/lane-exec 65 php -v`
- Plain `docker compose exec web bash` also works from a lane directory because the local `.env`
  pins `COMPOSE_FILE=compose.yaml:compose.override.yaml`.
- Do not remove the upstream `docker-compose.yaml` in `6.5`; use explicit compose files instead.

### PHP versions

- Current local runtimes are:
  - `6.5`: PHP `8.2`
  - `6.6`: PHP `8.3`
  - `trunk`: PHP `8.4`
- `ghcr.io/shopware/docker-dev:php8.1-node24-caddy` and
  `ghcr.io/shopware/docker-dev:php8.1-node20-caddy` are not published, so the current `6.5` lane
  cannot switch to PHP `8.1` with the same image family.

### No lane switching or host symlink workflow

- Do not use host symlinks, `docker cp`, or manual rsync to update lane containers.
- The source of truth is the persistent Mutagen session for each lane: Shopware base checkout,
  plugin checkout, and SDK checkout.
- Generated source-independent files are produced inside the lane containers. Dirty Shopware
  checkouts after builds are expected, but plugin admin bundles under `src/Resources/public/` and
  installed UCP bundles under `public/bundles/swagagenticcommerce/` must stay lane-local/disposable.
- If a file looks stale, check `sync-status` before rebuilding or copying anything manually.

## Styling / Layout Differences

- `trunk` and newer administration bundles often render Meteor `mt-card` wrappers with their own
  margins.
- `6.5` and older screens can still use legacy `sw-card` behavior.
- When normalizing page spacing, target both:
  - `.sw-card`
  - `.mt-card`
- The desired layout direction for UCP settings is:
  - one column on every lane
- Do not accept a layout just because it looks fine on `trunk`. Recheck it on `6.5` and `6.6`.

## Validation Checklist Per Lane

For every lane, verify all of these explicitly:

1. `admin build`
   - `6.5`: webpack
   - `6.6`: webpack and vite
   - `trunk`: vite
2. `admin browser`
   - UCP overview opens
   - UCP detail opens
   - native sales-channel detail still works
   - the UCP shortcut is appended after `API access`
3. `storefront build`
4. `storefront browser`
   - homepage loads
   - cart page loads
5. `UCP runtime`
   - `/.well-known/ucp` returns `200`

## If 6.5 Looks Wrong Again

Check these in order:

1. `/admin` returns HTML and not a JSON error document
2. JWT key permissions are `600`
3. the installed legacy plugin assets under
   - `public/bundles/swagagenticcommerce/static/*` are current
4. the installed admin loader under
   - `public/bundles/swagagenticcommerce/administration/js/swag-agentic-commerce.js` is current
5. the browser is not holding a stale SPA tab or stale asset cache

## Maintenance Rule

When we discover a new lane-specific trap, add it here immediately after the fix lands. This file is
the memory for version drift.
