# Parent mobile linking

System role: `parent` (Родитель / Ата-ана), without staff permissions.
Phone OTP verification assigns this role when an active child has a contact with
the account phone that is unclaimed or already linked to the account. Successful
child linking also assigns it, preserving all existing roles. Auth responses expose
it in `user.roles`. The role alone does not grant access to a child: existing phone
verification and explicit linking checks still apply. Parent registration uses the
mobile OTP flow, not the staff web registration form.

Deploy: run `php artisan migrate --force`. Migration
`2026_12_03_120000_add_parent_role` creates the role and assigns it to accounts
already referenced by `parents.user_id`. WhatsApp OTP delivery requires the
server-side configuration described in [mobile-auth.md](mobile-auth.md#otp-status).

All protected endpoints below require `Authorization: Bearer <token>` and `Accept: application/json`.
Sign in and verify the account phone through the existing phone OTP flow first.
Endpoints are limited to 30 requests per minute.

1. `POST /api/mobile/v1/parents/check-phone` with `{"phone":"+77001234567"}`.
   Only the account's OTP-verified phone is allowed. Returns `found` and `parents`
   (contact IDs and names). No match: `{"found":false,"parents":[]}`.
2. `POST /api/mobile/v1/parents/check-student-iin` with `{"iin":"160101500001"}`.
   Returns `found`, `student` (`id`, `full_name`) and `parent_id` for the matching
   contact. A match requires an existing contact for this child with the verified
   phone. No match: `{"found":false,"student":null,"parent_id":null}`.
3. `POST /api/mobile/v1/parents/link-student` with `{"parent_id":1,"student_id":21}`.
   Returns `{"linked":true,"parent_id":1,"student_id":21}`. Repeat requests are safe.
   Try each contact ID from step 1 if the phone occurs on several child records;
   mismatched pairs return 404 without changing any existing relationship.

New nullable field: `parents.user_id` references the authenticated `users.id`.
The existing `parents.student_id` identifies the child and is never reassigned by
these APIs. One account can claim multiple contact rows for multiple children.
No parent contact or student is created by these endpoints. A school must first
record the parent's phone on that student's form. Archived children and records
claimed by another account cannot be found or linked. Errors: 401 unauthenticated,
403 phone not verified or foreign phone, 404 invalid link, 422 validation, 429 limit.

## Current parent and children

`GET /api/mobile/v1/parents/me` (no request body). Requires the same Bearer token
and OTP-verified phone. Returns `parent` (`user_id`, `full_name`, nullable `iin`,
`phone`) and `children` with student identity, class, school and photo URL.
Each child also includes `parent_id` identifying the linked contact record.
Only explicitly linked active students matching the account phone are returned,
without duplicates. Before linking, `children` is an empty array. Parent name and
IIN come from the first non-empty linked contacts by ID; name falls back to the
account name. Other account IDs supplied in query parameters do not change scope.
Full response examples are in `/api/openapi.json` under `/parents/me`.

## Public phone check before OTP

`POST /api/mobile/v1/parents/phone-exists` needs no token.
Request: `{"phone":"+7 (700) 123-45-67"}`.
Response: exactly `{"found":true}` or `{"found":false}`.
Checks contacts of active (non-archived) children, including contacts already
linked to an account. Does not disclose names, IDs or children. Does not create
an account, send a code or issue a token. Limit: 10 requests per minute per IP,
including invalid requests; 429 includes Retry-After. Invalid phones return 422.

Flow: phone-exists -> auth/phone/request-otp -> auth/phone/verify-otp -> token ->
parents/check-phone (obtain parent_id) -> parents/check-student-iin ->
parents/link-student -> parents/me.
The protected check-phone endpoint and its response remain unchanged.
`auth/phone/request-otp` sends a WhatsApp authentication template to the parent's
phone. With WhatsApp configured, the response does not expose the code. Only
local/testing without complete provider configuration returns `debug_code`.
