# SDK v1 phase 3: stable SDK, merge and release

Phases 0 to 2 ported the plugin to UCP PHP SDK v1 on the integration branch `feature/sdk-v1`. Phase
3 takes it to a release: SDK `1.0.0` is tagged, the plugin pins it, `feature/sdk-v1` merges into
`main`, and the plugin ships as `2.0.0`. This page lists the steps in the order they have to happen
and why. The bar is decision M6 in [sdk-v1-decisions-log.md](sdk-v1-decisions-log.md).

Every merge into `main`, every SDK tag and every Store publish needs the maintainer's go-ahead.

## Where it stands

M6 has three conditions. As of 2026-12-09:

| Condition                                    | State                                                                                                                                                                                         |
| -------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Nothing parked for SDK v1 any more           | Met. F11 deleted `sdk_v1_pending.php`, `services_sdk_v1_pending.php` and their consumers.                                                                                                     |
| Acceptance green on every supported Shopware | Met on SDK `1.0.0-beta12`: 6.5.8, 6.6.x, 6.7.14.x and trunk in the CI of https://github.com/shopware/agentic-commerce/pull/468.                                                               |
| Conformance agent grades the plugin A        | Met for both served versions, 2026-08-25 and 2026-04-08, with the per-version MCP route of T7 (agent commit `58daea2`, signature policy `strict`). It has to be run again on the `1.0.0` pin. |

[`v2.0.0-beta.2`](https://github.com/shopware/agentic-commerce/releases/tag/v2.0.0-beta.2) is the
pre-release of this state, built from `feature/sdk-v1` on SDK `1.0.0-beta12` (see
[Pre-releases for testing](releasing.md#pre-releases-for-testing)). `v2.0.0-beta.1` was never
published: its install test expected the tag's spelling of the version instead of the one Shopware
records.

## 1. SDK: finish v1

On the SDK's `v1` branch, before `1.0.0`:

- Name the `_ucp_version` route attribute in a constant. The SDK spells it out in
  `DynamicVersionRouteLoader` and its controllers, so the plugin keeps its own copy in
  `UcpMcpProxyController::VERSION_ATTRIBUTE`.
- Offer a way to build the versioned route of a transport the host owns, such as the plugin's MCP
  proxy. The plugin builds it by hand today (T7).

Both are cheaper before `1.0.0`: afterwards, renaming either is a break that the SDK's BC check
blocks (SDK decision A3).

## 2. SDK: tag 1.0.0 from main

Follow the SDK's `docs/release-process.md` (_Before Tagging_): the QA gate, the public API snapshot,
conformance grade A, the changelog, the install commands that still say `0.0.10` (SDK decision RD3),
and the `.bc-allowed-breaks.txt` entries to delete in the tagged commit. The package labels
(`1.0.0`) and the bundle's `^1.0` requirement on core are already in place.

Then, in this order:

1. Merge `v1` into the SDK's `main`:
   https://github.com/agentic-commerce-alliance/ucp-php-sdk/pull/338.
2. Tag `1.0.0` on `main`.

The order matters. The SDK's `split-packages` workflow commits a tag without a hyphen to the `main`
branch of the two mirror repositories, and every push to the SDK's `main` syncs the mirrors' `main`
as well. A `1.0.0` tag cut from `v1` while `main` still holds `0.0.x` would put `1.0.0` on the
mirrors' `main`, and the next push to `main` would commit the `0.0.x` tree on top of it.

Once `v1` is on the SDK's `main`, this repository's `sdk-main-compatibility` job on `main` builds
plugin `1.5` against SDK v1 and fails. It is `continue-on-error`, so it does not block anything; it
turns green when step 4 lands.

## 3. Wait for Packagist

Do not move the pin before Packagist lists `1.0.0` for both `ucp-php-sdk/core` and
`ucp-php-sdk/symfony-bundle` ([The SDK version pin](releasing.md#the-sdk-version-pin), step 1).

## 4. Plugin: the release pull request

One pull request from a branch off `feature/sdk-v1` into `feature/sdk-v1`:

- `composer.json`: both `ucp-php-sdk/*` pins to `1.0.0`, and `version` to `2.0.0`.
- `.github/workflows/php.yml`: `UCP_SDK_REF` back to `main`, as its comment says.
- `CHANGELOG.md` and `CHANGELOG_de-DE.md`: `# next version` becomes `# 2.0.0`; the `^1.5` constraint
  in `README.md` and in the changelogs' Packagist bullet follows the new major
  ([Release](releasing.md)).
- `docs/releasing.md`: the pin it names as current (`0.0.10`).
- `src/Ucp/UcpProtocol.php` stays unless `1.0.0` moves the spec date; `UcpProtocolVersionGuardTest`
  says so if it does.

`bin/ci-composer-install.sh` needs no change: with a stable pin it adds no root requirement (MM12),
and the "Install through Composer" jobs install the plugin as a shop would.

Before merging, run the conformance agent against the pinned `1.0.0` again, on both served versions,
and record the grades in the pull request.

## 5. Plugin: merge into main

Merge `feature/sdk-v1` into `main` with a merge commit, once CI is green on it. `main` has no commit
that `feature/sdk-v1` lacks today; if that changes, merge `main` into `feature/sdk-v1` first (as in
_Merge of main_ in the decisions log).

## 6. Plugin: release 2.0.0

Release from `main` as described in [Release](releasing.md): wait for the `main` CI run, dispatch
`store-release.yml` without `publish`, then with `publish`. The package is already on Packagist, so
the `packagist-publish` job only has to see the new tag.

## Not blocking

- The conformance agent never sends a buyer email or address, so its `checkout.complete` journey is
  blocked on both versions and order retrieval is not exercised by it. That is a gap in the agent,
  not in the plugin; the plugin's acceptance suite covers order retrieval in `rest-journey.spec.ts`
  and `mcp.spec.ts`.
