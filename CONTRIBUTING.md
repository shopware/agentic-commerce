# Contributing

This repository is a Shopware plugin, not Shopware core. Keep changes compatible with Shopware
`6.5.x`, `6.6.x`, and the latest/trunk line from one codebase. Do not duplicate administration
modules, controllers, transport logic, or UCP runtime code per Shopware version. Use shared code
plus explicit feature detection.

[docs/local-development.md](docs/local-development.md) sets up the Shopware lanes, and
[docs/qa.md](docs/qa.md) lists the test suites. The rules below apply to every change, whoever or
whatever writes it. [AGENTS.md](AGENTS.md) adds what is specific to coding agents.

## Scope

This repository is intentionally scoped to commerce-facing agent integrations. It is not a generic
AI playground, chat assistant, or experimentation bucket. Code added here must help external agents
discover, understand, or transact with a Shopware storefront in a controlled merchant-owned way.

UCP, native agentic discovery and the product feeds should share sales-channel awareness, admin UX
patterns, compatibility handling, and test infrastructure where possible. They should not duplicate
Store API or UCP gateway logic just because they expose different agent-facing entry points.

## Where Changes Belong

Keep protocol and Shopware responsibilities separated. This plugin directly requires the
`ucp-php-sdk/symfony-bundle` Composer package, which in turn requires SDK core. The plugin should
not copy SDK protocol behavior or push Shopware-specific decisions into the SDK.

| Layer                        | Owns                                                                                                                                                                                                                                                        | Should not own                                                                                                            |
| ---------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `ucp-php-sdk`                | Protocol models, transport controllers, profile building, capability contracts, payment handler contracts, request/response envelopes, shared exception mapping, signing/idempotency/replay/profile-cache abstractions, A2A/MCP/embedded transport shaping. | Shopware repositories, Store API calls, storefront rendering details, sales-channel admin UX, Shopware version detection. |
| `SwagAgenticCommerce` plugin | Shopware adapters/gateways, sales-channel scoped config, Administration UX, lane-aware feature exposure, storefront embedded rendering, native discovery contributions, product-feed integration, demo/QA scripts.                                          | New protocol semantics, duplicated transport controllers, generic SDK storage contracts, protocol error formats.          |
| `shopware/shopware` core     | Shared platform primitives that benefit more than this plugin, for example a generic Store API MCP endpoint or native agentic discovery infrastructure.                                                                                                     | Plugin-only UCP admin behavior, PSP-specific tokenization handlers, local QA/demo shortcuts.                              |

Default rule: if multiple merchants/frameworks could reuse it, start in the SDK. If it depends on
Shopware runtime state, sales channels, Store API, Administration, or storefront rendering, finish
it in the plugin. Touch core only when the primitive is generally useful outside this plugin line.

## Shopware Plugin Context

- Shopware uses a custom Data Abstraction Layer. Do not add Doctrine ORM, Doctrine annotations, or
  ORM-style repositories.
- Use DAL `Criteria` and `EntityRepository` for Shopware entity access.
- Prefer Shopware extension mechanisms that already exist: events, subscribers, routes, DAL
  entities, Twig blocks/templates, and service decoration only when event timing is not enough.
- Keep public plugin contracts explicit. REST/Admin/Store API routes, DAL entities, template
  context, and documented SDK/UCP behavior are the BC surface. Controllers, subscribers, loaders,
  renderers, and discovery services should be internal unless they are intended extension points.
- Follow `docs/public-api-boundaries.md` for PHP API scope. Classes, interfaces, and traits in
  internal-by-default namespaces must carry `@internal`; keep package annotations out of scope
  unless a task explicitly asks for them.
- Keep services unit-testable without external systems. Translate framework objects (`Request`, IO,
  database, filesystem, HTTP) at the edge before calling application services.
- Prefer public readonly properties for simple transparent value objects. Do not add DTOs only to
  model a private handoff inside one class.

## Validation

Use the repository scripts when dependencies are available:

```bash
composer cs
composer phpstan
composer rector
composer test              # unit suite (mocks, no kernel)
composer test:integration  # DB-backed integration suite (real connection, e.g. migrations)
composer test:functional   # functional suite, boots a real test kernel + Symfony browser
```

The scripts delegate through `bin/run.php`, which can resolve tooling from this plugin checkout or
from a linked Shopware lane. If no local tooling or Shopware lane exists, run the narrowest fallback
checks, such as `php -l` on touched PHP files, and explain what was not runnable.

For PHP changes, run the smallest relevant test suite first. Broaden to static analysis, integration
tests, or lane smoke checks when the touched code affects shared runtime behavior, persistence,
routes, or administration assets.

### Test layering

Cover behavior at the lowest layer that can express it, and prefer a PHP test over an acceptance
check whenever the behavior fits one — PHP tests are readable, debuggable, and run without a
deployed HTTP stack:

1. **`unit`** (`tests/Unit`, `composer test`) — pure logic with mocks; no kernel. Mock-only
   collaboration tests (no kernel boot) live here too — a test that only wires mocks is a unit test
   regardless of how many collaborators it stubs.
2. **`integration`** (`tests/Integration`, `composer test:integration`) — DB-backed tests that use a
   real Doctrine connection through the kernel (e.g. the migration tests). Reserve this tier for
   tests that genuinely touch the database/kernel; mock-only tests belong in `unit`. It gates in CI
   on **every** `shopware-matrix` lane (`CI_SMOKE_RUN_PHPUNIT=1`).
3. **`functional`** (`tests/Functional`, `composer test:functional`) — boots a real Shopware test
   kernel and drives UCP runtime routes end-to-end through a real Symfony `KernelBrowser` (the full
   HttpKernel request/response cycle, kernel events included), against `APP_URL` — the test
   database's default storefront sales-channel domain — exactly as Shopware's own functional tests
   do. This is the **preferred** home for route/request-context/capability behavior that used to be
   asserted by shell smoke. It already covers the request-context guards (missing UCP-Agent → 422,
   OAuth metadata → 501) and the **catalog/cart/checkout capability flows** — including completing a
   checkout into a **real Shopware order** and reading it back via its persisted context token.
   Requires the booting bootstrap (`SHOPWARE_PROJECT_DIR` unset + `APP_ENV=test`). Like core, the
   suite assumes a booted kernel (no per-test skip-guards) — run it via `composer test:functional`
   against a configured lane (e.g. the `shopware-6-6-branch-web` container), never under the
   fast-path bootstrap. It gates in CI on **every** `shopware-matrix` lane
   (`CI_SMOKE_RUN_PHPUNIT=1`).

   The flow tests share `UcpFlowTestBehaviour`, which reproduces the SDK request-context handshake
   offline: it sets the sales-channel config a UCP-active channel needs (`active`,
   `signaturePolicy=log`, `continueUrlTemplate`), seeds a product with the core `ProductBuilder`
   fixture, and hands the merchant's own capability-bearing `PlatformProfile` (built via
   `ProfileBuilderInterface` with `enabledCapabilities`) to a test `AgentProfileFetcherInterface`.
   The stub (not the SDK profile cache) is required: the real fetcher runs an SSRF URL-safety check
   that rejects the lane's `*.localhost` host. The override is wired the way core overrides services
   for tests — a `test`-environment-only service swap (`TestAgentProfileFetcherCompilerPass`
   replaces the SDK's `HttpAgentProfileFetcher` with `Ucp\Test\StaticAgentProfileFetcher`), so the
   test just calls `setProfile()` on it; no kernel reboot is needed.

   **Runs on the lane's own phpunit, not the plugin's.** The suite uses Shopware core's test base
   classes (`IntegrationTestBehaviour`), which are coupled to the lane's phpunit major — 6.5 pins
   9.x (the removed `getName()`), 6.6 10.x, trunk 11.x — so a single pinned phpunit cannot span all
   lanes. `bin/run.php` prefers the platform phpunit binary when inside a lane, and
   `tests/bootstrap.php` registers the plugin's `src` + `Tests` namespaces on the platform
   autoloader, so the suite runs on whatever phpunit the lane ships. ci-smoke installs Shopware's
   dev deps (the smoke stack is `--no-dev`) to make that binary available. This is distinct from the
   **unit/mock** suites, which deliberately run on the plugin's pinned `.tools` phpunit (fast,
   lane-independent) — do not remove that pin (the PHP-8.1 lane runs against 6.5/phpunit-9, where
   our attribute-based tests would otherwise break).

4. **`acceptance`** (`tests/acceptance`, see [its README](tests/acceptance/README.md)) — Playwright
   against a running shop on every CI lane (on pull requests trunk only; the others with the
   `run/acceptance-full` label or when the pull request changes `src` or `composer.json`), with an
   RFC 9421 signing agent and a real browser. It is the home for what a booted kernel does not
   observe: signed requests over HTTP, the outbound signed order webhook on the wire, the embedded
   checkout framed by another origin, the rendered discovery files and the Administration tab.
   Prefer a `functional` test when the behaviour fits one. A known spec deviation is a red spec in
   the non-gating `UcpKnownBlocked` project, never a pinned result.

### Shell scripts and lint tooling

The `bin/` scripts provision lanes and gate builds; they assert no plugin behaviour. They share
`bin/lib/lane.sh`, the container helpers (`web`, `db_query`, …) that operate on the sourcing
script's `compose` array and `container_runtime`.

- `bin/ci-smoke.sh` installs Shopware and the plugin and checks the SDK storage schema. With
  `CI_SMOKE_RUN_PHPUNIT=1` (set on every `shopware-matrix` lane) it installs Shopware's dev deps and
  runs the integration and functional suites on the lane's own phpunit.
- `bin/ci-admin-smoke.sh` and `bin/ci-storefront-smoke.sh` build the Administration and the
  Storefront per lane and check that the built shell is served.

Lint every shell script with `shellcheck -x bin/*.sh bin/lib/*.sh` (the CI `shell-lint` job;
`.shellcheckrc` disables `SC2016` for jq filters). `-x` follows the `# shellcheck source=`
directives so the sourced modules are validated in context.

### Composer advisory reporting

Compatibility lanes may need to resolve historical Shopware dependencies with known advisories. Keep
Composer's security blocking disabled for these disposable CI containers, but preserve visibility
through the centralized reporting flow:

- The blocking `plugin-dependencies` job captures the plugin's direct dependency report: it is the
  one PHP job that resolves the plugin from Packagist the way a merchant's `composer require` does.
  `php-quality` resolves Shopware from the lane checkout, so its audit would cover a relabelled
  branch. The four `shopware-matrix` lanes (`6.5.x`, `6.6.x`, `6.7.14.x`, and `trunk`) capture the
  dependencies resolved in each installed Shopware environment.
- Those five sources upload normalized JSON as uniquely named `composer-audit-*` artifacts with
  short retention. Composer versions that emit no JSON for a clean audit must still produce an empty
  report.
- The non-blocking `composer-security-report` job downloads those artifacts, deduplicates advisory
  IDs, and writes exactly one workflow warning and one job summary for the run.
- Do not add Composer advisory annotations or summaries to `php-quality`, `admin-matrix`,
  `storefront-matrix`, MySQL, or individual smoke jobs. A nonzero `composer audit` status can also
  represent abandoned packages; inspect the JSON `advisories` data instead of treating the exit code
  as proof of a security advisory.
- Keep `composer-security-report` non-blocking (job-level `continue-on-error`). Missing, malformed,
  or known-vulnerable compatibility reports must remain visible without failing `validation-gate`.

Do not reuse a complete installed Shopware tree across these jobs. Lanes use different Shopware
versions and administration build modes, and the tests mutate dependencies, assets, databases, and
caches. Composer's download cache can be optimized separately without coupling otherwise isolated
compatibility jobs.

### Coverage floor

The `coverage` job in `ci.yml` turns red when the PHP unit or Admin Jest line coverage drops more
than 0.3 percentage points below its floor in `.github/coverage-floor.json`, or when a pull
request's changed lines are covered less than `patchFailUnder` percent. The job is advisory and does
not block `validation-gate`. The tables, including uncovered line numbers per changed file, are on
the run's Summary page. Check a suite locally:

```bash
npm run test:admin
python3 bin/ci-coverage-floor.py check .github/coverage-floor.json \
  php=coverage/php/clover.xml admin=tests/jest/administration/coverage/cobertura-coverage.xml
```

The PHP figure leaves out what `<source>` in `phpunit.xml.dist` excludes: migrations, data-only
entities and the service and route configuration in `src/Resources/config`.

Generate the PHP report with PCOV through the `Unit coverage` command in `php.yml`. Floors only move
up: a weekly bot pull request raises them. Lower a floor only deliberately, with the reason in the
pull request.

## Administration Build Matrix

The administration build system differs by lane:

| Lane                     | Required admin build validation |
| ------------------------ | ------------------------------- |
| `6.5.x`                  | webpack only                    |
| `6.6.x`                  | webpack and Vite                |
| `trunk` / current `6.7+` | Vite only                       |

Use `bin/ci-admin-smoke.sh <shopware-dir> <mode>` for build validation:

```bash
bin/ci-admin-smoke.sh /path/to/shopware-6-5-branch webpack
bin/ci-admin-smoke.sh /path/to/shopware-6-6-branch webpack
bin/ci-admin-smoke.sh /path/to/shopware-6-6-branch vite
bin/ci-admin-smoke.sh /path/to/shopware-trunk vite
```

A green lane build does **not** mean the released ZIP works. Lane builds compile the administration
with that lane's own toolchain (webpack or Vite) from source. The ZIP instead ships a single
pre-compiled bundle produced by shopware-cli's **esbuild**
(`build.zip.assets.enable_es_build_for_admin` in `.shopware-extension.yml`), written to
`Resources/public/administration/js/swag-agentic-commerce.js` with a `.vite/entrypoints.json`
pointing at it — the one layout both discovery paths accept:

| Lane             | Reads                                   | Injected as     |
| ---------------- | --------------------------------------- | --------------- |
| `6.5.x`, `6.6.x` | `administration/js/<technical-name>.js` | classic script  |
| `6.7+`           | `administration/.vite/entrypoints.json` | `type="module"` |

That is why the bundle must stay IIFE: a webpack bundle dies in module scope (`this` is
`undefined`). Packaging is therefore validated separately, by the `zip-artifact` CI job running
`bin/ci-assert-zip-admin-bundle.sh`. Run it locally against any zip before shipping. Changes under
`src/Resources/app/administration/` must stay esbuild-compatible: no bare (`node_modules`) imports,
no `.vue` SFCs, and no Vite-only import suffixes such as `?raw`. The product-feed templates are Twig
kept in `.js` modules that export the template as a string: they must reach Shopware byte-exact (the
OpenAI feed is JSONL, so newlines are significant), and an imported `.twig` file gets its whitespace
collapsed by Shopware's Twig loader.

The script handles the important differences:

- `6.5.x` rejects Vite and relaxes local Node engine checks for webpack validation.
- `6.6.x` can run both paths; the script toggles `ADMIN_VITE` in `var/config_js_features.json` and
  restores it afterward.
- `trunk` rejects webpack and uses Vite.
- A successful JavaScript build alone is not enough: the `UcpAdmin` acceptance project checks the
  Administration tab in a browser on every lane.

## Administration Compatibility Rules

- Keep UCP under the `shop` settings group on `6.5.x`/`6.6.x` unless the `commerce` group exists.
  `trunk` uses `commerce`.
- Legacy `sw-card` and newer Meteor `mt-card` wrappers differ. Layout fixes must work for both.
- `6.5.x` can still consume legacy static administration assets. If the browser shows stale labels
  or layout, check installed assets under `public/bundles/swagagenticcommerce/` before changing
  source code.
- Do not copy or sync `var/plugins.json` manually. It is generated per Shopware lane by
  `bundle:dump`; if UCP is missing from the admin shell, rerun the lane admin smoke instead of
  reusing metadata from another lane.
- Treat `src/Resources/public/` and `public/bundles/swagagenticcommerce/` as generated admin output.
  The lane sync helper ignores these paths and the admin smoke script cleans them before each build
  to avoid webpack/Vite cross-lane pollution.
- Admin UI changes run the `UcpAdmin` acceptance project on 6.5, 6.6 and 6.7.14.x. CI starts those
  lanes on its own for a pull request that changes the Administration.

## Runtime Compatibility Rules

- Sales-channel UCP config lives in the plugin table `swag_agentic_commerce_ucp_config`.
  `SystemConfig` is only a legacy fallback and read-through backfill path; do not add new UCP
  settings there.
- Gate sales-channel features through `AbstractSalesChannelTypeResolver`, never on a denylist of
  feed types and never on `SalesChannelTypeClassification::forTypeId()` directly: the enum's
  built-in map is the resolver's default and an unresolved type stays `Other`. Unknown types are
  excluded by construction, so neither version probing nor another vendor's type id belongs here.
  Both classes are `@internal`; opening the seam is a deliberate later step.
- Keep REST, A2A, embedded, and MCP on the shared SDK operation/capability layer. Shopware-specific
  MCP code is limited to the `/ucp/mcp` proxy and Store API MCP tool registrations.
- Customer-facing runtime flows must use Store API route boundaries wherever they exist. This is a
  hard rule for UCP adapters/gateways and especially catalog, cart, checkout, customer, identity,
  and order flows. Inject the relevant Store API route abstraction instead of using DAL
  repositories, manually creating customers, or mutating sales-channel context state by hand. Direct
  repositories are only acceptable for plugin-owned configuration, admin/internal metadata,
  compatibility discovery, or a documented exception where no Store API route exists.
- MCP write tools must expose object payload schemas (`payload` plus `id` where needed), not
  JSON-string payload arguments.
- Embedded pages require configured `embeddedAllowedOrigins`: an unconfigured sales channel is
  refused with a controlled `403`, and so is a request whose `Origin` is present but not
  allowlisted. An absent `Origin` is not a denial signal -- browsers omit the header on the iframe
  and top-level GET navigations the embedded surface is loaded by -- so such a request proceeds and
  its preflight receives no `Access-Control-Allow-Origin` grant. CSP frame ancestors come from
  `embeddedFrameAncestors`.
- Feature-detect Shopware capabilities instead of comparing versions unless a version check is the
  only stable signal.
- Keep migrations safe across all supported lanes. Do not assume newer core tables, constants,
  entity definitions, services, or administration APIs exist.

## Boyscouting Scope

- When asked to make a specific cleanup or behavioral change, look for safe opportunities to apply
  the same improvement across the touched file.
- If the same pattern appears in nearby files or a broader low-risk scope, mention that proactively
  and suggest extending the cleanup.
- When adding or touching unit tests, look for low-hanging missing coverage paths in the same domain
  or command surface that can be covered cheaply and locally.
- Keep the scope aligned with the request: avoid unrelated refactors, but do not miss obvious
  consistency fixes that make the codebase simpler.

## Test Structure

- Write test methods as clear executable examples. Keep scenario-specific data, action, and
  assertions visible in the test body.
- Move stable boilerplate such as mock services, the class under test, command testers, and repeated
  collaborators into `setUp()`/`tearDown()` when that lets tests focus on the scenario.
- Prefer PHPUnit mocks/stubs for interfaces. Avoid throwaway anonymous classes inside test methods
  unless the concrete behavior is the subject of the test.
- Avoid reflection-uninitialized final services in tests. Construct real collaborators with mocks or
  extract a narrower interface where that is already part of the production design.
- Keep helpers smaller than the code they replace. Helpers may create entities, files, or value
  objects, but should not hide meaningful scenario wiring or assertions.
- Prefer one focused test method per distinct exception or behavior over broad data providers when
  each case has its own meaning.
- Use named `yield` cases in data providers. Case names should describe the behavior being proven,
  not restate raw input values.
- Do not add `#[CoversClass]`, `#[CoversFunction]`, or `#[CoversNothing]` to integration tests.
- Do not mock DBAL persistence behavior for adapter confidence. SQL/database adapters should have
  integration coverage when persistence behavior matters.

## Bug Fix Root Cause And Scope

- Treat fix suggestions from issues as hypotheses, not instructions to follow blindly. Reason from
  first principles about the actual failure mode before choosing an implementation.
- Prefer the least invasive fix that correctly addresses the root cause.
- Fix issues at the boundary where the root cause actually lives instead of spreading compensating
  changes across unrelated components.
- Match the fix location to the bug scope. A plugin-specific bug belongs in the plugin, while a
  Shopware core bug should be fixed upstream instead of worked around repeatedly here.
- Conversely, keep feature-specific bugs out of broad shared infrastructure when a general change
  could negatively affect other plugin behavior.
- Always do a root cause analysis to identify where the real issue lives.

## Code Shape

These are the rules a review keeps rediscovering. They are measurable on purpose: check the number,
do not argue with the feeling.

### Comment budget

`src/` sits at roughly **0.24 comment lines per code line**. A diff well above that is explaining in
the wrong place. Measure before pushing:

```bash
git diff <base> -- 'src/*.php' | grep '^+' | grep -v '^+++' | sed 's/^+//' | awk '
/^[[:space:]]*(\/\/|\*|\/\*)/ {c++; next} /^[[:space:]]*$/ {next} {code++}
END {printf "%.2f\n", c/code}'
```

- A comment earns its place when it stops a reader from **undoing** something: a constraint not
  visible locally, a rejected alternative, a rule from upstream. "Shared on purpose, because the SDK
  class is final" is worth a line.
- Do not narrate history ("this used to…", "for as long as it has been here"), restate the code, or
  re-explain the bug. The commit message is where the story goes, and git keeps it.
- `@param` and `@return` descriptions are **one line**. A parameter that needs a paragraph means the
  contract belongs in `docs/`, with `@see` pointing there.
- Class docblock on a small abstraction: about five lines, then `@see docs/…`. This repo has a real
  `docs/` tree — use it instead of growing a header.

### Constructor size

Current worst offenders, all service classes, none of them good: `CheckoutCompleter` (13),
`ShopwareCheckoutAdapter` (13), `ShopwareCartGateway` (11). `UcpConfig` is a DTO and does not count.

- **Six collaborators is the ceiling** for a service. At seven, say so in the PR.
- Do not add an argument to a class already over the ceiling without proposing the split first.
  "Just one more logger" is how all three got there.
- A cross-cutting dependency (logger, clock, cache pool) landing on several classes at once is a
  sign the behaviour wants its own collaborator rather than a constructor parameter on each.
- Adding a dependency only to make one method testable usually means that method wants to be its own
  class — `UcpCheckoutCompletionPayment` exists precisely because the SDK executor is `final` and
  the tool could not be mocked.

### Answering reviews

- A review comment is a hypothesis about the code, not an instruction. Verify it against the source
  first, and say so when the premise is wrong.
- Fixing the reported instance is half the job: check whether the same mistake sits in the sibling
  nobody reviewed. The per-parent variant bound and the stale-allowlist bug each had to be fixed
  twice because the first pass only touched the copy that was pointed at.
- Answering a reviewer in prose inside the source file is this plugin's main source of comment
  bloat. Answer in the PR thread; leave a line in the code only if a future reader would otherwise
  revert the change.

## Pull Requests

- Keep PRs focused. Test-only refactors, compatibility fixes, runtime behavior, and administration
  UI work should be separate PRs.
- Use conventional commit style for commit messages and keep PR titles/messages short.
- Preserve review history when updating an existing PR after feedback: add a follow-up commit, and
  amend or force-push only when the review asks for it.
- PR descriptions should summarize what changed and why. Do not add validation sections; CI owns
  validation reporting. The checklist in the PR template is for the author and the reviewer, so tick
  what applies.
- Need an install-ready package for a reviewer? Every PR already has one. The `zip-artifact` job in
  `ci.yml` calls `.github/workflows/package-zip.yml`, which builds, validates and installs it on
  6.5.x/6.6.x/trunk shops without the SDK, then uploads it as the `SwagAgenticCommerce` run artifact
  with the PR number in its label. `package-zip.yml` is the only place the archive is built; Store
  releases and pre-release tags call it too. See [docs/releasing.md](docs/releasing.md) for details.

## Installation And Update

How the extension reaches a shop, and what must stay true for it to keep arriving. This cost a
release and a support round once; do not rediscover it.

**The archive bundles the SDK, and Shopware never runs Composer for it.** 1.4.0 let Shopware run
`composer require shopware/agentic-commerce:<version> --update-with-dependencies` in the web
request. On a shop whose packages were older than `shopware/core` allows, that updated Symfony under
the running request and took the shop down. Since then `bin/ci-bundle-sdk-into-archive.sh` copies
both SDK packages as plain source into `lib/ucp-php-sdk/` and rewrites the archive's
`composer.json`: no SDK in `require`, both SDK packages in `replace` at the bundled version, and
`autoload.psr-4` entries for `lib/`. Shopware adds those entries to the shop's single Composer
`ClassLoader`, so no second autoloader appears. `executeComposerCommands()` returns false when
`lib/ucp-php-sdk` exists. `bin/ci-assert-zip-bundles-sdk.sh` fails the build when the archive loses
any of that.

**The repository manifest stays as it is.** A development checkout has no `lib/`, requires the SDK
from Packagist, and keeps `executeComposerCommands()` true, so the lanes and CI install through
Composer as before. Never commit `lib/` or the compiled Administration in `src/Resources/public/`;
the release workflow adds the latter in the commit it tags. The same manifest is what
`shopware/agentic-commerce` on Packagist serves: Composer installs the plugin into `vendor/`, and
`executeComposerCommands()` is false there too, so core runs no Composer on install, update or
uninstall: the project's `composer.json` manages the package. The `composer-install` job in
`package-zip.yml` proves that path; see _Packagist_ in [docs/releasing.md](docs/releasing.md).

**Never ship a plugin-local `vendor/autoload.php` again.** Shopware never loads it, so it only works
if the plugin loads it, which registers a second Composer `ClassLoader` in the shop, reported by
FroshTools as `2 autoloaders registered` (FriendsOfShopware/FroshTools#469). 1.3.0 shipped that way.
PSR-4 entries in the manifest are the bundling that works.

**Which copy of the SDK runs.** In the archive, the bundled copy, always; a copy of the extension in
`vendor/` has no `lib/` and runs the SDK Composer installed next to it. `BundledClassLoading`
prepends the `lib/` PSR-4 entries to the root loader and points the class map entries of the copies
in the shop's root `vendor/` (the plugin and the SDK that 1.4.0 required, or an SDK a cluster
project required) at the plugin directory and `lib/`. Core can then remove that Composer dependency
at any point without the running process losing a class. The base class loads `BundledClassLoading`
by path, because it runs before the plugin's PSR-4 entries are guaranteed. Keep it free of any other
plugin or SDK class.

**The 1.4.0 requirement in the shop's `composer.json`.** Core removes it during the update from
6.6.10.4 on. On older versions `LeftoverComposerDependencyRemover` does the same from `update()`,
through core's own `CommandExecutor`, and never throws, because an exception from `update()` makes
core deactivate the extension.

**When the SDK is not usable,** the extension contributes **nothing** to the container:
`services.php` and `routes.php` return without registering anything, and `getAdditionalBundles()`
returns none. Half a container is not an option, because `services.php` configures the `ucp_sdk`
extension and many plugin classes implement SDK interfaces. `build()` writes the reason and the fix
to the shop's `var/log/swag-agentic-commerce.log`, and the next usable build bootstraps the SDK
schema.

**Updates replace the files under a running process.** Core extracts a new release in place inside
the download or upload request, `plugin:zip-import` or `store:download`. `src/UpdateProtection/`
loads every class of the plugin and of the bundled SDK from `lib/preload-classes.php` before that
happens, keeps the plugin's writing listeners quiet afterwards, and signals the message workers.
Every new class reaches the list through the build; a class that cannot be loaded on a core line is
skipped, and a marker under `var/` keeps a preload that died from blocking the next update. The
lifecycle methods compare the version read at boot with the one on disk and stop when they differ,
unless the preload loaded every class, which is the case `store:download` runs into.

Never let a boot path throw when the SDK is absent, and never add SDK-dependent service definitions,
routes, or bundles outside that guard. Both turn a degraded extension back into a shop answering
`500` on every page, storefront included.

**Symptoms and what they mean.**

| what you see                                                                                  | what happened                                                                               |
| --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| `Unable to load the UCP SDK Symfony bundle from Composer dependencies` in `registerBundles()` | an active extension booted without the SDK, and something threw instead of degrading        |
| `There is no extension able to load the configuration for "ucp_sdk"` from `services.php`      | same, one layer deeper: the container was compiled with SDK-dependent config                |
| FroshTools reporting `2 autoloaders registered`                                               | a bundled `vendor/` came back into the archive                                              |
| `cannot unmarshal array into Go struct field .autoload.psr-4`                                 | `shopware-cli` reads psr-4 values as a string; a JSON array fails every `extension` command |
| install fails with `MissingRequirementException` for `ucp-php-sdk/*`                          | the archive's `composer.json` still requires the SDK; the bundle step did not run           |
| `The files of SwagAgenticCommerce were replaced by version …` from a lifecycle call           | the files changed in the running process without a complete preload, for example an rsync   |

**Core changes do not replace any of this.** shopware/shopware#22734 adds `--minimal-changes` to the
plugin Composer runs, and shopware/shopware#22735 runs them in a working copy of `vendor/`. Neither
changes the in-place extraction, and this extension supports 6.5.8 upwards, so shops without those
changes stay in scope for years. Read them before redesigning any of this, not after.

**Before changing any of this, prove it on a lane.** `bin/test-zip-install.sh` installs a built
archive through the admin upload endpoint on a shop stripped of the extension and the SDK, and
refuses to run if the shop can already resolve the SDK. The `zip-install` job in `package-zip.yml`
runs it on every pull request, on shops that `shopware-cli project create` makes (the production
template, so Symfony comes from `shopware/core`):

- 6.5, 6.6 and 6.7, each with freshly resolved packages and with older ones. The older run takes the
  newest patch that is at least 90 days old and pins the Symfony and Doctrine packages to the
  releases before it, which is what a shop that was last updated then has.
- trunk, with freshly resolved packages.

On each shop the job installs the archive, then updates it from 1.3.0, from 1.4.0 and from the
latest release. On a shop with older packages, 1.4.0 is the starting point through
`composer require shopware/agentic-commerce:1.4.0` on the command line, because installing it
through the Administration is the defect. After every install and update the job fails when a
Composer package outside `shopware/agentic-commerce` and `ucp-php-sdk/*` changed in `composer.lock`
or in `vendor/composer/installed.json`, when `composer.json` still requires the plugin, when a
directory directly under `vendor/` or `vendor/<vendor>/` is empty, or when the storefront, the
Administration or `/.well-known/ucp` does not answer `200`.

`bin/ci-create-shop.sh` and `bin/ci-reset-shop.sh` make and reset the same shop locally. A manual
run of `package-zip.yml` with `archive_under_test` set to a release tag tests that release's archive
instead of the build. With `1.4.0` every run fails, because that archive does not bundle the SDK.
Only the older-packages runs also list moved packages in the job summary, which proves the job
catches what broke shops with that release. `shopware_versions` sets the Shopware version of a line,
for example `{"6.6": "6.6.10.21"}`.

## Releases

Store releases run from `main` HEAD via `.github/workflows/store-release.yml` after that commit has
a green `validation-gate`. In the release PR, bump `composer.json` `version` and rename
`# next version` to `# <version>` in both changelogs. A test package comes from a pre-release tag
such as `v1.3.1-rc.1` instead, which builds through the same workflow and never reaches the Store.
See [docs/releasing.md](docs/releasing.md) for the full flow. Two recurring pitfalls have their own
subsections there — read them before the change, not after CI is green:

- **SDK version pin.** `ucp-php-sdk/symfony-bundle` is required at the exact version it was tested
  against, currently `0.0.10` — **not** a caret (a caret on `0.0.x` already means that exact patch;
  the plugin's original `^0.0.2` never resolved `0.0.3`), **not** a tilde (`~0.0.6` is the open
  `>=0.0.6 <0.1.0` range) and **not** a `>=a <b` window, which still admits a four-component
  `0.0.6.1`. Read the pin out of `composer.json` rather than from here. The SDK serves one UCP
  version per release and switches it outright, so a new SDK release must arrive with a plugin
  release, never on its own; that is what the pin enforces. CI still tests against the moving SDK
  `main` so upcoming breakage is caught early, but `main` only _predicts_ a tag: never merge
  release-bound code that references SDK symbols living only on the SDK `main` branch or an unmerged
  SDK PR — CI passes against `main` while a shop on the published tag fatals with
  `Class "…" not found`. Moving the window means `composer.json`, the two forced `versions` in
  `ci.yml`'s _Configure private SDK path repositories_ step and the two in `bin/ci-smoke.sh`, plus —
  when the spec date moved — `UcpProtocol::VERSION`, which `UcpProtocolVersionGuardTest` holds equal
  to the SDK's `UcpProtocolVersion::current()`. Leave `UCP_SDK_REF` on `main`. See _The SDK version
  pin_ in [docs/releasing.md](docs/releasing.md) and
  [docs/ucp-version-support.md](docs/ucp-version-support.md).
- **Migrations.** The runner never re-runs an applied migration. Never edit the effect of a
  migration already shipped in a tagged release (upgraded shops keep the old schema); add a new
  idempotent forward migration instead. Editing a migration that exists only in the current
  unreleased cycle is fine — verify with `git show <tag>:<migration-path>` that no release tag
  contains it.

### Changelog entries

`CHANGELOG.md` and `CHANGELOG_de-DE.md` are what a merchant reads in the Store, and
`shopware-cli extension get-changelog` turns the top section into the GitHub release body. The
upload to the Store sends the same section as the Store changelog. The 1.5.0 section is the
reference shape for a release, and the 1.3.0 section for a single bullet.

- **Structure.** One `# <version>` H1 per release, newest first, and no `# Changelog` title. The
  store-release preflight greps for `# ${version}`. Under each heading one flat bullet list, with no
  nesting, no `Fixed:`/`Added:` labels and no blank lines between bullets.
- **Groups.** The release PR sorts the bullets of the version under `##` headings by the area a
  merchant or an agent developer recognises, such as _Installation and update_, _Checkout and
  payment_ or _Administration_. Never group by the kind of change (`Added`, `Fixed`). A release with
  only a few bullets needs no groups. A bullet that concerns the whole release, such as leaving the
  beta, stays above the first group. `get-changelog` renders a group heading as `<h2>`. It takes any
  heading up to `###` that reads like a version number as the start of a new version, so a group
  heading never contains one. The German file translates the group headings and keeps their order.
- **Unreleased changes go under `# next version`**, above the newest release, as one flat list
  without groups. The heading is the same English `# next version` in both files; the bullets under
  it are translated as usual. The first change after a release adds the heading; the release PR
  renames it to `# <version>` and adds the groups. Never add a bullet under a version that is
  already released.
- **A bullet is one paragraph, outcome first.** The opening sentence says what the plugin now does,
  in the vocabulary of the shop and the agent. When someone could have been relying on the old
  behaviour, the rest of the paragraph says what it did, what that cost, and what happens instead. A
  self-explanatory change stops after the first sentence — most of 1.1.0 is a single sentence per
  bullet.
- **Name what the reader can check** — `payment.instruments[].billing_address`, `catalog.product`,
  `422`, `ucp_negotiation`, `0.0.7` — in backticks. Not PHP class names, file paths, PR numbers,
  commit scopes or branch names; the commit message is where those belong.
- **Order inside a version or a group:** behaviour an existing shop notices, then new capabilities,
  then compatibility and packaging notes. Groups follow the same order, except that a group about
  installing and updating comes first when the update itself changes what a shop has to expect.
- **The two files carry the same bullets in the same order, one to one.** Translate a bullet; never
  summarize two into one. 1.3.0 had drifted to 19 English against 18 German bullets in a different
  order: the empty-search and unknown-cart changes had been folded into one sentence, so a German
  reader got neither in full. The `docs-lint` CI job fails when the two files differ in their
  version headings, in the number and position of their group headings, or in the number of bullets
  under a heading.
- ASCII `--` for a parenthetical dash, `„…“` for German quotation marks.

## Further References

- [docs/shopware-version-differences.md](docs/shopware-version-differences.md)
- [docs/manual-testing.md](docs/manual-testing.md)
- [docs/full-ucp-parity-plan.md](docs/full-ucp-parity-plan.md)
- [docs/public-api-boundaries.md](docs/public-api-boundaries.md)
