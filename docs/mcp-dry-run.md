# `dryRun` on the UCP MCP tools

Every mutating UCP MCP tool except `complete_checkout` takes `dryRun: bool`. A dry run runs the real
operation and reports its real result without persisting it.

This exists so an eval harness can actually _call_ these tools: the safety classification is
mechanical — a tool whose `inputSchema` declares `dryRun` is called with `dryRun: true` forced on,
anything else that mutates is never called and gets graded on tool name alone.

| Tool                | Default | `dryRun: true` behaviour                                       |
| ------------------- | ------- | -------------------------------------------------------------- |
| `create_cart`       | `true`  | transaction, rolled back                                       |
| `update_cart`       | `true`  | transaction, rolled back                                       |
| `cancel_cart`       | `true`  | transaction, rolled back                                       |
| `create_checkout`   | `false` | transaction, rolled back                                       |
| `update_checkout`   | `false` | transaction, rolled back                                       |
| `cancel_checkout`   | `false` | transaction, rolled back                                       |
| `complete_checkout` | —       | no `dryRun`, see [below](#why-complete_checkout-has-no-dryrun) |

The cart tools default to the preview, matching the core admin write tools
(`shopware-entity-upsert`, `shopware-order-state`, …). The checkout tools commit unless the agent
asks for a dry run, because the UCP checkout MCP binding (`shopping/checkout/mcp.md`, "Tools")
defines each tool as doing what it names — `create_checkout` creates the checkout session — and an
agent that follows the binding sends no `dryRun`. With a default of `true` such an agent could never
create a checkout.

Read-only already, so no `dryRun`: `get_cart`, `lookup_catalog`, `search_catalog`, `get_checkout`,
`get_order`.

## Response shape

On Shopware 6.7.16.0 and later the tools return core's `McpToolResult`. The operation result is the
result's `data`; the dry-run flag is metadata. A rolled-back dry run returns the real operation
result:

```php
McpToolResult::success($operationResult, ['dryRun' => true]);
```

A commit returns the same with `'dryRun' => false`. The flag is always present on a mutating tool so
an agent can never be in doubt about whether it committed. Read-only tools return no metadata.

Core renders that into the MCP `CallToolResult`. For clients on protocol 2025-06-18 or later the
data is the `structuredContent`. Until Shopware 6.8 the text block keeps the legacy envelope, with
the metadata under `_meta`:

```json
{ "success": true, "data": { "…": "the operation result" }, "_meta": { "dryRun": true } }
```

With the 6.8 behaviour active, the metadata moves to the result's `_meta` as `shopware/dryRun`.

A failure is `McpToolResult::failure()` with the UCP error code (`invalid_request`, `not_found`, …)
as its code and `type`, `severity` and, for validation errors, `violations` as its details. Clients
on 2025-06-18 or later get all of them in `structuredContent.error`; the legacy text envelope
carries only `error` (the message) and `code`.

Before 6.7.16.0 core has no `McpToolResult`, so `UcpMcpToolContext` returns the envelope string
itself, with the metadata next to `data` and the error details inside `error`:

```json
{ "success": true, "dryRun": true, "data": { "…": "the operation result" } }
{ "success": false, "error": { "type": "validation", "message": "…", "code": "invalid_request", "severity": "recoverable" } }
```

## Why `complete_checkout` has no `dryRun`

The other tools run the real operation inside a DBAL transaction that is always rolled back — the
same mechanism as Shopware's `McpToolResponse::executeWithDryRun`. That is sound only for effects a
rollback undoes.

Completing a checkout places the order through Shopware's `CartOrderRoute` and runs the payment
through `HandlePaymentMethodRoute`. A payment handler may call its payment service provider, and the
order flows may send the order confirmation mail. No database rollback recalls either, so a
rolled-back "preview" of a completion could charge a buyer or confirm an order that never existed.

Before SDK v1 the tool previewed instead: it read the checkout back and derived blockers in the
plugin (`UcpCheckoutCompletionPreview`, `UcpCheckoutCompletionPaymentCheck`). On SDK v1 every tool
hands the signed `tools/call` to the SDK kernel, which runs the operation it names; it cannot be
asked to read the checkout instead, and the preview repeated the SDK's payment mapping and the
plugin's payment gate in a second place. So the tool has no `dryRun`. An agent reads the checkout
with `get_checkout`, which answers `ready_for_complete` once nothing is missing, and completes it
once the buyer has confirmed. A refused payment instrument places no order: the checkout keeps its
status with a `payment_failed` message.

## Limits of the rolled-back dry run

Honest scope: the transaction covers **database** state on the plugin's DBAL connection. It does not
cover

- **Redis cart storage.** With `shopware.cart.storage.type: redis` the cart is written outside the
  transaction and a dry run leaves it behind. The plugin cannot detect this: the parameter does not
  exist on 6.5, so reading it would break the container there. Leftover carts expire on their own
  (`shopware.cart.expire_days`), which is why this is documented rather than guarded.
- **Anything a capability sends outbound** — webhooks, mails, messenger messages on a non-Doctrine
  transport. Of the rolled-back tools none currently do this; `complete_checkout`, which does, has
  no dry run. Keep this in mind when adding a `dryRun` to a new tool: check what it dispatches
  before assuming a rollback is enough.
- **Flows.** Core's helper adds `Context::SKIP_TRIGGER_FLOW` before the write. The UCP capabilities
  build their own `SalesChannelContext` internally and expose no seam for it, so a dry run cannot
  suppress flows. Order placement is the flow-heavy path, and `complete_checkout` has no dry run.

## Idempotency

The catalog, cart and checkout tools hand their `tools/call` to the SDK v1 kernel, and a dry run is
the same kernel call inside the rolled-back transaction. The SDK keeps its idempotency records on a
connection of its own, so the rollback does not undo them: a dry run spends its
`meta["idempotency-key"]` like any other call. `dryRun` is one of the call's arguments and the SDK
fingerprints the arguments, so a commit sent with the dry run's key is a different call and is
refused with `idempotency_conflict`. Give the commit its own key. Retrying a dry run with its key
replays the stored preview.

Validation a commit performs still applies, the idempotency key included: the kernel runs the same
stages for both.

The order tool still runs on SDK 0.0.x until it is ported (see
`src/Resources/config/sdk_v1_pending.php`).

## Not in this repository

Two acceptance criteria of shopware/agentic-commerce#153 live elsewhere:

- `shopware-store-api-context` is core's
  `Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiContextTool`.
- The Store catalogue snapshot and the `UNSAFE` → `DRY_RUNNABLE` move in `toolclass.py` belong to
  `shopware-mcp-evals`.
