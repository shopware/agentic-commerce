# `dryRun` on the UCP MCP tools

Every mutating UCP MCP tool takes `dryRun: bool`, defaulting to `true`, matching the core admin
write tools (`shopware-entity-upsert`, `shopware-order-state`, …). An agent previews first and
commits explicitly.

This exists so an eval harness can actually _call_ these tools: the safety classification is
mechanical — a tool whose `inputSchema` declares `dryRun` is called with `dryRun: true` forced on,
anything else that mutates is never called and gets graded on tool name alone.

| Tool                | `dryRun: true` behaviour         |
| ------------------- | -------------------------------- |
| `create_cart`       | transaction, rolled back         |
| `update_cart`       | transaction, rolled back         |
| `cancel_cart`       | transaction, rolled back         |
| `create_checkout`   | transaction, rolled back         |
| `update_checkout`   | transaction, rolled back         |
| `cancel_checkout`   | transaction, rolled back         |
| `apply_discount`    | transaction, rolled back         |
| `complete_checkout` | **read-only preview**, see below |

Read-only already, so no `dryRun`: `cart-get`, `catalog-lookup`, `catalog-search`, `checkout-get`,
`order-get`.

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

## Why `checkout-complete` is different

The other tools run the real operation inside a DBAL transaction that is always rolled back — the
same mechanism as Shopware's `McpToolResponse::executeWithDryRun`. That is sound only for effects a
rollback undoes.

`CheckoutCompleter::complete()` synchronously `POST`s an `order.created` webhook to the merchant's
endpoint through the SDK's `DefaultOrderWebhookDispatcher`. No database rollback recalls an HTTP
request, so a rolled-back "preview" of a completion would tell the merchant about an order that
never existed — on the one tool in the catalogue that can take money.

So `checkout-complete` previews instead of executing: it reads the checkout back through the same
`checkout.get` path `get_checkout` uses, and reports what a commit would do. It supplies that
preview to `UcpMcpToolContext::executeMutating()` as a callback rather than branching before the
call, so it is still the one entry point every mutating tool goes through — see
[Idempotency](#idempotency). The current checkout is the `data`, the preview sits next to `dryRun`
in the metadata:

```json
{
  "dryRun": true,
  "preview": {
    "operation": "checkout.complete",
    "committed": false,
    "wouldSucceed": false,
    "blockers": ["Checkout is incomplete: finish it with update_checkout before completing."]
  }
}
```

Blocker derivation lives in `UcpCheckoutCompletionPreview` — split out of the tool because the tool
depends on the final `ShoppingOperationExecutor` and cannot be constructed with a mock.

The payment part of the preview lives in `UcpCheckoutCompletionPaymentCheck`.

A payload that does not carry exactly one payment instrument adds the refusal the UCP SDK answers a
commit with, because the preview never reaches the SDK's check. A single instrument naming a handler
the profile does not advertise adds the refusal of `CompletionPaymentGate`. In both cases the
preview says what a commit would answer with `payment_failed`. A checkout that is already completed
has no such blocker, because a completion replays its order before the gate runs.

An advertised handler whose payment method the sales channel does not offer, or the buyer may not
use because of an availability rule, adds the refusal of the default applier. The preview asks
`RegisteredHandlerPaymentMethodResolver`, which the default applier uses as well, for the payment
method of the handler and its availability in the context of the checkout. It switches nothing. It
checks with the context the checkout has before the guest customer is registered, so a rule that
depends on the buyer's address can still refuse the commit.

A payment method that changes the total of the checkout cannot be told without switching to it, so
the preview does not report it. A commit refuses it unless the checkout was updated with that
instrument first.

A checkout whose payment failed reads `incomplete` with a `payment_failed` message. A commit pays
its order again, so the preview names no status blocker for it. When the message is `unrecoverable`,
the preview says that the order cannot be paid again through the checkout. For a placed order that
can be paid again, the preview reports the refusal of a payment method without _Allow payment change
after checkout_ on the Shopware versions that enforce it, as described in
[completion-payment.md](completion-payment.md). Once an Update Checkout has accepted a new
instrument, the checkout reads `ready_for_complete` and the preview names no blocker for it either.
See [completion-payment.md](completion-payment.md).

## Limits of the rolled-back dry run

Honest scope: the transaction covers **database** state on the plugin's DBAL connection. It does not
cover

- **Redis cart storage.** With `shopware.cart.storage.type: redis` the cart is written outside the
  transaction and a dry run leaves it behind. The plugin cannot detect this: the parameter does not
  exist on 6.5, so reading it would break the container there. Leftover carts expire on their own
  (`shopware.cart.expire_days`), which is why this is documented rather than guarded.
- **Anything a capability sends outbound** — webhooks, mails, messenger messages on a non-Doctrine
  transport. Of the rolled-back tools none currently do this; `checkout-complete`, which does, is
  previewed instead. Keep this in mind when adding a `dryRun` to a new tool: check what it
  dispatches before assuming a rollback is enough.
- **Flows.** Core's helper adds `Context::SKIP_TRIGGER_FLOW` before the write. The UCP capabilities
  build their own `SalesChannelContext` internally and expose no seam for it, so a dry run cannot
  suppress flows. Order placement is the flow-heavy path and it is excluded via the preview above.

## Idempotency

A dry run deliberately runs **before** `IdempotencyService::claim()`. Claiming on a preview would
mean the following real call replayed the rolled-back preview response instead of committing.
Validation that a commit would perform still applies — a dry run with `idempotencyRequired` and no
`Idempotency-Key` header fails exactly as a commit would.

That holds for `checkout-complete` too, which is why its read-only preview is handed to
`executeMutating()` instead of being run ahead of it. Both dry-run shapes sit behind the same check
in the same method, so a tool cannot skip it by previewing differently — a bypass this tool did have
once, on the one tool that can take money. Anything added later with its own preview shape belongs
in that `$preview` callback for the same reason.

The idempotency record stores the operation result, never the rendered tool result. A replay is
wrapped as `McpToolResult::success($stored, ['dryRun' => false])` like the first call, so records
written before the switch to `McpToolResult` replay unchanged.

## Not in this repository

Two acceptance criteria of shopware/agentic-commerce#153 live elsewhere:

- `shopware-store-api-context` is core's
  `Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiContextTool`.
- The Store catalogue snapshot and the `UNSAFE` → `DRY_RUNNABLE` move in `toolclass.py` belong to
  `shopware-mcp-evals`.
