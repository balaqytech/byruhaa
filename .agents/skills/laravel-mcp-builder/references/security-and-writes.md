# Authorization, writes and release safeguards

## Remote MCP
Review the installed server's OAuth discovery, client registration, PKCE, resource/audience, scopes, expiry/revocation, HTTPS and exact client redirect configuration against the supported protocol versions. Verify invalid/expired/mismatched tokens are rejected without leaking details. Test OAuth with a real client; a working login form alone is not proof. Local stdio is a separate threat model and should not be confused with remote OAuth.

The authenticated identity comes from verified transport/session credentials, not from an assistant-provided user ID. Recheck every record's access after validation and on execution; a super admin's ability to use a tool does not prove ordinary users are safe. Use project-native Tool registration predicates when supported but retain in-handler policies.

## Sensitive writes
For operations with meaningful side effects:
1. Preview from canonical app state (target, scope, expected revision, amount/currency and consequences).
2. Obtain user confirmation in the approved client/application workflow. Never claim an unverified text flag is equivalent to a user approval.
3. Bind a short-lived opaque preview/confirmation to the authenticated principal, operation and immutable normalized payload. On execution reauthorize; reject mismatch or stale state. Use existing transactional action and a server-side idempotency key. Same logical request returns same outcome; reuse with a different payload rejects.
4. Persist a redacted audit record; deliver actual domain events after commit. Avoid double dispatch; use existing queue/outbox patterns. If external outcome is uncertain, reconcile before any retry.

For payments and refunds preserve original payment references, already refunded amounts, currency and reconciliation, and use the existing finance approval/review flow. A model may propose a refund but cannot bypass that flow. No new raw SQL or direct ledger changes. Do not expose a payment link or token belonging to another customer. No change to live records during evaluation without explicit authorization.

## Release checks
- Existing project policy, supported package versions, no unapproved installs.
- API contracts and MCP discovery/auth tested with scoped accounts.
- Output schemas and error recovery verified; logs never include credentials.
- Dry-run/idempotency/rollback or manual remediation verified for side effects.
- Deployment settings documented; test vs production distinct.
