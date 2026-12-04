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
| `complete_checkout` | **read-only preview**, see below |

Read-only already, so no `dryRun`: `cart-get`, `catalog-lookup`, `catalog-search`, `checkout-get`,
`order-get`.

## Response shape

Until the `v6.8.0.0` feature flag is active, `UcpMcpToolContext` returns the `{"success": …}`
envelope string. A rolled-back dry run returns the real operation result, flagged:

```json
{ "success": true, "dryRun": true, "data": { "…": "the operation result" } }
```

A commit returns the same envelope with `"dryRun": false`. The flag is always present on a mutating
tool so an agent can never be in doubt about whether it committed. Read-only tools omit it entirely.

A failure carries the UCP error code (`invalid_request`, `not_found`, …), the `type`, the `severity`
and, for validation errors, the `violations`:

```json
{
  "success": false,
  "error": {
    "type": "validation",
    "message": "…",
    "code": "invalid_request",
    "severity": "recoverable",
    "violations": ["…"]
  }
}
```

From Shopware 6.7.16.0 core parses that string into its `McpToolResult`. Clients on protocol
2025-06-18 or later get the data, or the error with its details, as `structuredContent`. The text
block stays the string the tool returned. A `McpToolResult` would not do that yet: core renders the
text of a failed one with only the message and the code, so a client that reads the text alone would
lose `type`, `severity` and `violations`. From the release with
[shopware/shopware#22034](https://github.com/shopware/shopware/pull/22034), core logs a deprecation
notice for every call that returns the string while the kernel runs in debug mode.

With the `v6.8.0.0` feature flag active on 6.7.16.0 or later, the tools return `McpToolResult`,
because the release with [shopware/shopware#22034](https://github.com/shopware/shopware/pull/22034)
refuses the string then. The operation result is the result's `data`; `dryRun` is metadata, which
core sends in the result's `_meta` as `shopware/dryRun`. A failure keeps its UCP error code as the
code, and `type`, `severity` and `violations` as the details:

```php
McpToolResult::success($operationResult, ['dryRun' => true]);
McpToolResult::failure($message, 'invalid_request', ['type' => 'validation', 'severity' => 'recoverable']);
```

## Why `checkout-complete` is different

The other tools run the real operation inside a DBAL transaction that is always rolled back — the
same mechanism as Shopware's `McpToolResponse::executeWithDryRun`. That is sound only for effects a
rollback undoes.

`CheckoutCompleter::complete()` puts an `order.created` webhook into the message queue, and a worker
has the SDK's `DefaultOrderWebhookDispatcher` `POST` it to the merchant's endpoint. A rollback takes
that message back only on a Doctrine transport. On any other transport the worker sends it, and no
database rollback recalls an HTTP request, so a rolled-back "preview" of a completion would tell the
merchant about an order that never existed — on the one tool in the catalogue that can take money.

So `checkout-complete` previews instead of executing: it reads the checkout back through the same
`checkout.get` path `get_checkout` uses, and reports what a commit would do. It supplies that
preview to `UcpMcpToolContext::executeMutating()` as a callback rather than branching before the
call, so it is still the one entry point every mutating tool goes through — see
[Idempotency](#idempotency). The current checkout is the `data`, and the preview sits next to
`dryRun`. With a `McpToolResult` both are its metadata.

```json
{
  "success": true,
  "dryRun": true,
  "preview": {
    "operation": "checkout.complete",
    "committed": false,
    "wouldSucceed": false,
    "blockers": ["Checkout is incomplete: finish it with update_checkout before completing."]
  },
  "data": { "…": "the current checkout" }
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

The catalog and cart tools hand their `tools/call` to the SDK v1 kernel, and a dry run is the same
kernel call inside the rolled-back transaction. The SDK keeps its idempotency records on a
connection of its own, so the rollback does not undo them: a dry run spends its
`meta["idempotency-key"]` like any other call. `dryRun` is one of the call's arguments and the SDK
fingerprints the arguments, so a commit sent with the dry run's key is a different call and is
refused with `idempotency_conflict`. Give the commit its own key. Retrying a dry run with its key
replays the stored preview.

Validation a commit performs still applies, the idempotency key included: the kernel runs the same
stages for both.

The checkout and order tools still run on SDK 0.0.x until they are ported (see
`src/Resources/config/sdk_v1_pending.php`). There a dry run runs **before**
`IdempotencyService::claim()`, and `checkout-complete` hands its read-only preview to
`executeMutating()` so the same check applies to it.

Neither stores the rendered tool result: the SDK keeps the HTTP response its kernel sent, the 0.0.x
record the operation result. A replay is rendered when it is served, so a record replays the same
way whether the tools return the string or a `McpToolResult`.

## Not in this repository

Two acceptance criteria of shopware/agentic-commerce#153 live elsewhere:

- `shopware-store-api-context` is core's
  `Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiContextTool`.
- The Store catalogue snapshot and the `UNSAFE` → `DRY_RUNNABLE` move in `toolclass.py` belong to
  `shopware-mcp-evals`.
