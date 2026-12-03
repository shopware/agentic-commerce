# SDK v1 migration — decisions log

Plugin-side counterpart to the SDK's `docs/v1-decisions-log.md`. Every choice made while porting the
plugin to UCP PHP SDK v1 is recorded here with its reason, so it is not reopened later. Newest
entries go at the bottom of each section.

Ground rules every entry follows:

- The pinned UCP spec decides what the plugin offers. The SDK is not changed to bend the spec to
  Shopware's needs.
- The SDK changes only when that makes the plugin cleaner or simpler. Otherwise the plugin solves it
  with the SDK's public API.
- Code that does not compile against v1 yet stays listed in
  `src/Resources/config/sdk_v1_pending.php` until its slice ports it.

## Process

| #   | Decision                                                                                                                                                                                                                                                                                                                                                  | Reason                                                                                                   |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| M1  | The migration lands as slices into `feature/sdk-v1`: the beta pin with its stopgaps ([#403](https://github.com/shopware/agentic-commerce/pull/403)), catalog, cart and discount ([#402](https://github.com/shopware/agentic-commerce/pull/402)), admin and profile, commands and signing keys, MCP, then checkout, order, payment, customer and identity. | Small reviewable PRs; each slice removes its paths from the pending list.                                |
| M2  | Slice branches merge earlier slice branches rather than being rebased.                                                                                                                                                                                                                                                                                    | Review history is preserved; conflicts are limited to the shared pending lists.                          |
| M3  | The checkout/order/payment/customer/identity slice is split in three: identity linking first, then checkout with payment, customer, the checkout MCP tools and embedded, then order with webhooks, `get_order` and permalink.                                                                                                                             | Identity linking is independent of the rest and small; the other two are each still one reviewable unit. |

## Build and CI

| #   | Decision                                                                                                                                                 | Reason                                                                                                                        |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| B1  | Pending source files are excluded from coverage in `phpunit.xml.dist` `<source>`, next to the excluded pending tests. The coverage floor is not lowered. | Their tests are excluded, so the 85 files (2895 statements) counted as uncovered and pulled the figure from 83.80% to 51.15%. |
| B2  | Pending code is kept out of class preloading, and `TestAgentProfileFetcherCompilerPass` is unregistered until its fetcher compiles against v1.           | Loading a class that does not compile against the bundled SDK kills the plugin update.                                        |
| B3  | The zip install check accepts `404 endpoint_not_found` from discovery.                                                                                   | A fresh install has no sales channel serving UCP; v1 answers that with `endpoint_not_found`.                                  |

## Admin and profile

| #   | Decision                                                                                                                                                                                          | Reason                                                                                                                                                           |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A1  | `CapabilityFilteringProfileContributor`, `UcpExtensionAvailability` and `ProfileDraftConfig` are deleted.                                                                                         | v1 removed `ProfileContributorInterface`, and the SDK profile builder now publishes only enabled capabilities of registered modules and only enabled transports. |
| A2  | The admin profile preview renders through the SDK's `ProfileBuilderInterface` and the primary pack's profile codec, from a runtime config built by `ShopwareRuntimeConfigResolver::forChannel()`. | Same document the discovery endpoint serves, without a second profile renderer in the plugin.                                                                    |
| A3  | `GET` and `DELETE /api/_admin/ucp/platform-profiles` are removed.                                                                                                                                 | v1's `PlatformProfileCacheRepositoryInterface` cannot list entries, and nothing in the administration or the acceptance suite calls either route.                |
| A4  | The version negotiation log drops the `profile_host` field.                                                                                                                                       | v1's `VersionNegotiationObservedEvent` carries no agent profile. Not worth an SDK change on its own.                                                             |

## Commands and signing keys

| #   | Decision                                                                                                                                                                       | Reason                                                                                                                                                        |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| C1  | The plugin's signing-key commands decorate the SDK's `SigningKey*Command` services and pass `--sales-channel` on as the tenant. `ReplaceSdkSigningKeyCommandsPass` is deleted. | v1 makes the SDK commands `final`. Decoration removes the inner command's tag, so there is no duplicate name, and the build fails if the SDK drops a service. |
| C2  | Command options follow the SDK: `--alg`, the kid as an argument for retire and delete, and `--grace-seconds` for retire.                                                       | One command surface across the SDK and the plugin; the acceptance helper follows it.                                                                          |
| C3  | The `ucp:setup --dev` hint and the README show the v1 `ucp:dev:request <method> <path>` form.                                                                                  | v1's `DevRequestCommand` has no `--base-uri` and no operation argument.                                                                                       |

## MCP

| #   | Decision                                                                                                                                                                                                                                          | Reason                                                                                                                                                                                                                                                                   |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| T1  | Plugin MCP tools run through `UcpKernel::handle()` with the signed main request, so the SDK does signature checks, negotiation, idempotency and schema validation. Tool arguments follow the UCP MCP binding (`meta`, `id`, resource-named body). | Reimplementing that pipeline in the plugin is what the SDK replaces.                                                                                                                                                                                                     |
| T2  | `apply_discount` is dropped.                                                                                                                                                                                                                      | The pinned `mcp.openrpc.json` defines no such tool, and the plugin's own `UcpMcpToolNamesTest` already listed it as outside the spec: discount codes are a `update_cart` / `update_checkout` concern (`discounts.codes`). It predates the binding (first plugin commit). |
| T3  | A dry run spends its idempotency key; the commit needs a new key. Tool descriptions and `docs/mcp-dry-run.md` say so.                                                                                                                             | SDK state lives on its own connection on purpose, so it survives the rolled-back dry run. `dryRun` is part of the fingerprinted call either way.                                                                                                                         |
| T4  | Shopware 4xx exceptions thrown inside providers are wrapped in plugin exceptions implementing `Ucp\Sdk\Error\UcpErrorCodeProviderInterface`.                                                                                                      | Otherwise the SDK maps them to a generic `internal_error`. The interface is public, so no SDK change is needed.                                                                                                                                                          |

## Identity linking

| #   | Decision                                                                                                                                                                                                                                          | Reason                                                                                                                                                                              |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| I1  | `ShopwareIdentityLinkingProvider` and `ShopwareIdentityLinkingAuthorization` replace `IdentityLinkingCapability` and `ShopwareIdentityLinkingAdapter`. The channel's `identity_linking` toggle gates the endpoints through `enabledCapabilities`. | v1 owns PKCE and the single-use authorization code and serves the endpoints; the host decides clients, buyer and tokens.                                                            |
| I2  | The capability declares no `config.scopes`; the scopes stay in `scopes_supported`.                                                                                                                                                                | The spec reads a scope in `config.scopes` as "its operations require user authentication" (identity-linking/index.md:110-117, :710), and no plugin operation checks a bearer token. |
| I3  | The metadata advertises `grant_types_supported: [authorization_code]` and `token_endpoint_auth_methods_supported: [none]`. No refresh token is returned.                                                                                          | The SDK token endpoint refuses `refresh_token`; clients are public, identified by their profile URL and bound by PKCE.                                                              |
| I4  | A redirect URI must share the origin of the HTTPS client id, or be `http://localhost` for a `localhost` client. The v0 "signed profile request" check is dropped.                                                                                 | `/ucp/v1/oauth/*` are plain OAuth requests in v1, not signed UCP requests, so there is no verified profile to compare with.                                                         |
| I5  | The buyer is the customer logged in to the `sw-context-token` session of the same sales channel; anything else is `access_denied`, an unknown scope `invalid_scope`. No interaction redirect.                                                     | A headless channel has no login page to send the buyer to; this is the v0 behaviour.                                                                                                |
| I6  | Tokens are still stored in the plugin's tables, bound to the sales channel. The authorization code methods of `DoctrineDbalUcpOAuthStore` are deleted; the code table is still cleaned up.                                                        | The SDK keeps codes in its own state now; rows left by v0 expire through the existing cleanup task.                                                                                 |

## SDK follow-ups worth making

Only where the plugin gets cleaner. Recorded, not yet raised:

- A public way to get a tenant's published key set (today `PublishedSigningKeysResolver` is
  `@internal`, and the profile preview copies about 20 lines of it).
- The token endpoint refuses `refresh_token`
  (`symfony-bundle/src/Bridge/OAuthAuthorizationFlow.php:75`) while the `OAuthServerMetadata`
  default advertises it (`core/src/Domain/Capability/OAuthServerMetadata.php:32`). Pass refresh
  grants to an optional host hook, and make the default match what the endpoint accepts.
- No RFC 7009 revocation endpoint, which the spec requires of a business
  (identity-linking/index.md:247).
- No hook to validate a bearer token on a request and no `identity_required` answer, although
  businesses must validate tokens on every user-authenticated request
  (identity-linking/index.md:236). Tokens the plugin issues are accepted by nothing; that was
  already true before v1.
