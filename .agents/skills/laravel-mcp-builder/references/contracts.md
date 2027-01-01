# Tool contract checklist

For each tool, record:
- Name / purpose / examples of appropriate and inappropriate use.
- Mode: read, preview, or write. Existing domain action/Query/Service.
- Actor/guard, existing Policy/permission, tenant/branch/record boundary. Check actual installed permission names; don't invent them.
- Input schema with enums, range/length constraints, ISO dates and timezone, validated IDs, limits and default sort. Explicit authorization failures and validation errors.
- Structured output: stable record/reference IDs, result state, totals in integer minor units / currency, pagination cursor, data freshness where relevant. Only necessary PII. Include human-readable concise explanation where supported.
- Tool annotations (readOnly/destructive/idempotent/openWorld hints) matching its actual effects, not authorization.
- Known errors: unauthenticated, forbidden, not-found (avoid record enumeration), invalid state/argument, stale preview/conflict, transient provider failure, rate limiting. Explain safe retry or required next step.
- Existing event/webhook mapping; idempotency key and behavior on duplicate, including rejected/unknown outcome. No new event when nothing changes.
- Examples of real user workflow, expected result and negative test cases; no real secrets or customer data.

## Examples (illustrative; inspect project contracts before use)
- `orders_summary`: authorized branch, state and date interval; return totals grouped by state with source/freshness. No list of personal details needed.
- `booking_cancellation_preview`: booking reference and reason; show authorized current state, seat impact, outstanding payment and proposed refund review (not refund executed).
- `booking_cancel`: opaque preview ID and explicit confirmation, validated against actor/record/revision. Return domain operation ID, cancellation and refund-review status, not a fabricated success.
- `trial_balance`: authorized ledger/period; return debit/credit values and currency, balanced flag, effective dates. Agent explains; domain calculates.
- `event_addon_order_quote`: validate selected participant/order ownership and capacity/prices inside app; output total and expiry; do not reserve or charge if designed as read. A separate transactional checkout does the actual reservation.
