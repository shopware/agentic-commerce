# Public API Boundaries

The plugin's BC surface is behavior, not most PHP implementation classes.

Public contracts:

- REST, Admin API, Store API, A2A, embedded, and MCP route behavior.
- MCP tool names and payload schemas.
- DAL entity names, fields, associations, and template context keys.
- Documented UCP/SDK behavior.
- `Swag\AgenticCommerce\Ucp\Checkout\Payment\AbstractCompletionPaymentApplier`. The shipped
  `RegisteredHandlerCompletionPayment` switches the checkout to the payment method that the SDK
  payment handler named by the instrument resolves, and refuses when there is none; the class exists
  so a deployment can replace that with one that settles the instrument the agent presented. Alias
  `AbstractCompletionPaymentApplier` to your own service, or decorate it and delegate through
  `getDecorated()`. An abstract class rather than an interface, per
  `adr/2020-11-25-decoration-pattern.md`, so a parameter can be added later without breaking every
  implementation at once. See `docs/completion-payment.md`.
- The request key `AbstractCompletionPaymentApplier::REQUEST_KEY` (`ucpPaymentInstrument`) and the
  shape of its value: `handlerId`, `type`, `credential` and `billingAddress`, in camelCase. A
  payment handler reads the agent's instrument there when the order is placed and when it is paid.
- `Swag\AgenticCommerce\Content\ProductExport\Provider\AbstractAgenticCommerceProductExportProvider`
  plus the `swag_agentic_commerce.product_export.provider` service tag for product-export provider
  extensions. A third party extends the class, implements `getTechnicalName()` and
  `buildProviderContext()`, and tags its service with that tag;
  `AgenticCommerceProductExportProviderRegistry` picks it up via `tagged_iterator`.
- `Swag\AgenticCommerce\Ucp\Identity\AbstractUcpOAuthScopeProvider` plus the
  `swag_agentic_commerce.ucp.oauth_scope_provider` service tag for UCP OAuth scopes. A third party
  extends the class, returns its scopes from `getScopes()`, and tags its service;
  `UcpOAuthScopeRegistry` merges them with the scopes this plugin's own capabilities answer for.
  Registered scopes are advertised in `scopes_supported` on
  `/.well-known/oauth-authorization-server` and are grantable in an authorization request; an
  authorization request for an unregistered scope is still answered with `invalid_scope`. The
  extension authorizes its own routes -- the scope string is carried on the token, nothing else is
  granted by registering it.

Internal by default:

Every class, interface, trait, and enum under `src/` carries `@internal`, except the base classes
listed above. Test classes under `tests/` carry `@internal` too, so the BC checker does not capture
them. Do not replace this with a per-namespace list; such a list silently omits namespaces added
later.

If a PHP class should become a public extension point, document its contract here before removing
`@internal`.
