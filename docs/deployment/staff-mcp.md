# Staff MCP configuration (1.15.0)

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
Some read tool names may appear in discovery without data access; their
handler checks the corresponding existing permission at execution.

The ordinary domain validation, expected-state checks, audit and booking
approval idempotency checks remain unchanged. No new payment or refund tools
are exposed.

After adjusting environment configuration on the server, run
`php artisan optimize:clear` then `php artisan optimize`.
When false, protected resource metadata and authenticated MCP requests return
404. When true, verify with an authenticated least-privilege employee.
Use staging/synthetic records for write tests; do not modify real orders or
bookings just to verify connectivity.
