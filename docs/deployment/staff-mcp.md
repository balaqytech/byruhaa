# Staff MCP configuration (protocol 1.5.0)

The single global switch is `MCP_STAFF_ENABLED` (default `false`). HTTPS
and the existing Passport OAuth staff connector, PKCE, resource and token
validation remain mandatory. The switch guards discovery, consent, token
issuance/refresh and MCP requests, including already-issued bearer tokens.

When upgrading from 1.13 or 1.14, remove the obsolete
`MCP_STAFF_MANAGEMENT_ENABLED` and `MCP_STAFF_STORE_ENABLED` environment
variables. They no longer control access. **If the master switch is already
true, all event and store tools become available according to the employee's
current permissions, including for existing OAuth connections.** Audit staff
roles before deploying, or set the master switch false until roles are reviewed.
There is no need to create another OAuth client for the same canonical HTTPS URL.

## Restricting staff access

Use existing Shield permissions and role assignments, not separate MCP
permissions or a client-side instruction. Read-only employees need only the
appropriate View/ViewAny permissions and must not hold Create/Update,
Approve:Booking, Cancel:Booking, Adjust:ProductStock, Prepare:BaristaOrders
or Complete:PickupOrders permissions (including through inherited roles).
Do not assign super_admin to a read-only employee. The two board reads require
their explicit View:BaristaBoard/View:PickupBoard permissions even for
super_admin. Board writes require the corresponding explicit workflow permission.
Discovery now lists only tools permitted by the employee's current grants.
Every call rechecks permission, including retry access to operation receipts.

The ordinary domain validation, expected-state checks, audit and booking
approval idempotency checks remain unchanged. No new payment or refund tools
are exposed.

After adjusting environment configuration on the server, run
`php artisan optimize:clear` then `php artisan optimize`.
When false, protected resource metadata and authenticated MCP requests return
404. When true, verify with an authenticated least-privilege employee.
Use staging/synthetic records for write tests; do not modify real orders or
bookings just to verify connectivity.

## Safe staff writes

Run `php artisan migrate --force` during the normal release upgrade to create
`staff_mcp_operation_receipts` before enabling the connector. There are no new
environment variables or staff permissions.

A client must include a unique `request_key` (8–128 ASCII letters, digits,
period, underscore, colon or hyphen) when creating an event discount, price
tier or payment plan. Other writes accept the key optionally for existing
clients; always sending it is recommended. For the same intended operation,
reuse the same key and identical arguments, including expected state/revision.
A successful receipt is replayed without a duplicate mutation or webhook;
a different command or arguments using that key returns `conflict`. Do not
resolve a conflict by inventing a new key until the operator reviews the new
operation. Receipt ownership survives token refresh, but revoked staff access
never authorizes retrieval of an old receipt. Receipts are retained for the
staff account lifetime; no raw write arguments or OAuth credentials are stored.

Read calls expose opaque `revision` values on event details, discounts,
coupons, event price tiers and payment plans, store categories/products and
product options. Pass that value as `expected_revision` on the supported update
or publication/default-option tool. Existing stock and order expected-state
requirements still apply. A stale revision or state must be resolved by fetching
fresh details and reviewing the new action, not silently overwriting the record.

All advertised tools have documented structured output schemas. Domain errors
have an actionable text response, `isError: true` and content `_meta.code`
(such as `invalid_arguments`, `conflict`, `forbidden`, `not_found`) with a
correlation ID. Unknown or unauthorized tool names may instead be rejected at
the MCP protocol boundary. Operational logging contains duration, outcome,
tool, staff ID and correlation ID, not raw arguments or secrets.

The approved confirmation workflow is client-mediated (e.g. Claude where
supported), without a new mandatory Byruhaa confirmation UI. Tool annotations
and instructions are advisory and cannot prove an external client actually
obtained approval. Configure the client to confirm sensitive writes and test its
behavior with a least-privilege employee on synthetic data; retain existing
staff role controls as the authoritative authorization boundary.