# NG33 - VNPAY Refund Management

## 1. Implementation scope

- Full refund requests for eligible paid VNPAY bookings.
- Customer refund request and status tracking.
- Administrator approval and rejection.
- One refund record per payment.
- Transaction locking and duplicate submission prevention.
- Voucher release on approved cancellation.
- Original payment history preservation.
- Net revenue excludes successful refunds only.

## 2. Database changes

New table: refunds

Relationships:

- Payment has zero or one Refund.
- Refund belongs to Payment.
- Refund belongs to requesting User.
- Refund optionally belongs to approving User.

Refund statuses:

- pending
- processing
- succeeded
- failed
- unknown
- rejected

Original payment status remains paid after refund.

Migration:

backend/database/migrations/2026_12_11_130406_create_refunds_table.php

## 3. API endpoints

| Method | Endpoint | Role |
|---|---|---|
| GET | /my-bookings/{id}/refund | Customer |
| POST | /my-bookings/{id}/refund | Customer |
| GET | /admin/refunds | Admin |
| GET | /admin/refunds/{id} | Admin |
| POST | /admin/refunds/{id}/approve | Admin |
| POST | /admin/refunds/{id}/reject | Admin |

Customer requests and administrator approvals
are disabled in normal application environments.

## 4. Refund Demo environment

The demo uses:

- APP_ENV=refund-demo
- REFUND_DEMO_ENABLED=true
- DB_CONNECTION=mysql
- DB_DATABASE=salonbook_ng33_test
- DB_HOST=127.0.0.1
- SESSION_DRIVER=file
- CACHE_STORE=array
- Local server port 8001

The demo gateway does not send refund requests
to VNPAY and does not transfer money.

Demo payments must use:

https://example.test/ng33-demo

Demo responses use response code DEMO,
gateway status DEMO and DEMO transaction references.

Never activate demo mode on production hosting.
Never copy demo records into the production database.

The test database is disposable. MySQL test runs
using migrate:fresh can remove demo fixtures.

## 5. Verification results

Verified on 2026-12-11:

- Backend regression: 154 passed, 756 assertions.
- 32 optional NG13 MySQL tests skipped in default run.
- Refund MySQL tests: 47 passed, 220 assertions.
- Frontend revenue checks: 12 passed.
- Concurrent refund approval: all 8 checks passed.
- Refund request dry run: passed.
- Customer and Admin browser demo: passed.

The MySQL and regression runs contain overlapping
test cases and must not be counted as unique tests.

### Browser demo scenarios

| Scenario | Amount | Refund | Booking | Payment |
|---|---:|---|---|---|
| Approval | 550000 | succeeded | cancelled | paid |
| Rejection | 850000 | rejected | confirmed | paid |

Demo financial verification:

- Gross received: 1,400,000 VND
- Successful simulated refunds: 550,000 VND
- Net revenue: 850,000 VND

## 6. Production limitations

Actual VNPAY Sandbox refund submission and
refund response handling have not been verified
against a live gateway response.

Refund reconciliation remains incomplete.

Unknown or failed refund requests must not be
automatically submitted again.

Booking cancellation currently occurs during
approval, before the final gateway result.
Failure recovery and business policy require
further review before live activation.

Rejection currently stores an administrator note,
but does not record separate rejected_by or
rejected_at fields.

The demo is not proof of actual bank settlement.

Production customer refund requests and approval
must remain disabled until these issues are resolved.

## 7. Deployment notes

- Back up the production database.
- Apply the refunds migration before activating
  application code that queries the refunds table.
- Keep REFUND_DEMO_ENABLED=false.
- Keep the normal production application environment.
- Do not seed or import demo accounts.
- Do not run migrate:fresh on production.
- No additional refund scheduler is required yet.
- Verify existing payment and booking functionality.