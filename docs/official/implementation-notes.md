# Implementation Notes

Framework- and infrastructure-level guidance for building this system. It says how the system is built, not what it must do.

---

## C — OCC (Optimistic Concurrency Control) Recommendations

`version` columns currently exist only on `blood_service_facilities` and `bsf_verified`. Recommended additions:

| Table | Rationale |
|---|---|
| `profiles` | Concurrent corrections/block-status changes by different admins. |
| `donors` | Concurrent deferral-status updates by staff at different facilities. |
| `blood_units` | Multiple staff actions (screening cascade, transfer initiation, backdated correction, issuance) could race on the same unit — higher-stakes given the number of distinct correction/transition paths in R4.2. |
| `donation_attempts` | Multiple stage updates in quick succession during a single visit. |
| `blood_requests` / `blood_request_units` | Multiple facilities coordinating fulfillment of the same request could conflict — multiple donors can attempt toward the same request simultaneously. |
| `donor_accounts` | Lower risk, but self-deactivation racing an admin suspension is a real, if rare, case. |
| `facility_personnel` | Two administrators editing, merging or blocking the same entry. (Built: the version is read when the modal opens and checked on submit.) |
| `blood_drives` | A schedule/venue edit racing a concurrent first link (R5.3) — losing this race leaves a linked record validated against a `[start, end]` window that then silently changed underneath it. |

Not recommended: `contacts`, `audits`, `blood_unit_timeline`, `donation_attempt_timeline`, `unmask_requests`, `bsf_scarcity_thresholds` — single-writer-at-a-time by design, purely append-only, or a low-conflict configuration table, where OCC adds overhead without a real conflict to guard against.

---

## D — Laravel Implementation Notes

### D.1 — Default migrations: replace, don't merge
- Delete Laravel's default `users` migration content; recreate `users` matching the schema exactly: `profile_id`, `password`, `require_pw_change`, `status`, `termsconditions_consented`, `verified_at`, timestamps, plus `remember_token` (nullable string) — see D.3.
- Remove the `password_reset_tokens` table entirely — not used; see D.4.
- Keep unchanged: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`. These are framework infrastructure with no overlap with the business schema.

### D.2 — Custom authentication flow
- Login cannot use `Auth::attempt(['email' => ..., 'password' => ...])` directly, since identity is resolved via `contacts`, not a `users.email` column, and a password match alone doesn't grant access.
- Custom login controller flow:
  - Look up the account via `contacts` by the submitted contact string.
  - Verify password via `Hash::check()` against `users.password`.
  - Evaluate `challenge_required` (R1.7).
  - Only call `Auth::login($user)` (web) or issue a Sanctum personal access token (mobile) once step 3 clears — immediately, or after OTP resolves successfully.
- The `User` Eloquent model still implements Laravel's `Authenticatable` contract normally (extends `Illuminate\Foundation\Auth\User`) — only the controller logic deciding *when* to call `Auth::login()` is custom.

### D.3 — Remember Me
- `remember_token` is added to `users` and used via Laravel's standard remember-cookie mechanism.
- This mechanism can silently re-authenticate a session without ever running `challenge_required`, since Laravel treats it as session continuation, not a new login attempt — this is why R1.6's continuous device-trust middleware (D.5) is required as a companion control, not optional.
- A stolen/replayed remember cookie from an untrusted device is still blocked by the middleware regardless of Laravel's own session validity.

### D.4 — Password reset
- No Laravel password broker, no `password_reset_tokens` table.
- Custom reset controller reuses the exact `contacts.claim_otp`/`claim_otp_expiry` mechanism and eligibility rules from R1.9.

### D.5 — Continuous device-trust middleware
- Applied to every authenticated route (web and Sanctum/API).
- Reads a client-supplied `device_id` (header or non-session cookie, distinct from Laravel's session cookie).
- Checks `user_trusted_devices` for `(user_id, device_id)`.
- Result cached per `(user_id, device_id)`, short TTL (a few minutes), to avoid a database hit on every request.
- Missing/untrusted → invalidate session (web: `Auth::logout()` + session invalidation) or revoke token (mobile: delete the Sanctum token) → force back through login, which re-runs `challenge_required` and issues an OTP challenge.

### D.6 — Sanctum (mobile/API)
- Web uses the default cookie/session guard.
- Flutter mobile uses Sanctum personal access tokens, issued at the point a device is trusted (R1.6's success step).
- Sanctum's default `personal_access_tokens` table is extended with a `device_id` column (not present by default) so a specific device's token(s) can be identified and revoked independently of other devices on the same account.
- Device revocation (R1.13) deletes the `user_trusted_devices` row and the matching `personal_access_tokens` row(s) by `device_id`, in the same action.

### D.7 — Notification contact-channel delivery
- Contact-channel delivery (SMS/email) is dispatched via Laravel's queued jobs, reusing existing `jobs`/`job_batches`/`failed_jobs` infrastructure for retry/failure tracking — no separate delivery-status table needed (R6.1).

### D.8 — Barcode scanning (R8.1)
- A USB or Bluetooth barcode scanner is a keyboard. It types the code and sends Enter, so each scan window is one text field submitted on Enter — no scanner SDK, no HID handling, and no separate code path from the manual fallback R8.1 requires anyway.
- Codes are rendered as server-side inline SVG by `chillerlan/php-qrcode` (a direct composer dependency, output type SVG with `outputBase64 => false`). No build step, no public asset, no client-side render.

### D.9 — Donor notification inbox and bell
- The donor panel registers its `Notifications` page using the shared `NotificationFeed`, and the same `CustomDatabaseNotifications` bell used by the other panels.
- `NotificationAudience::forDonorPanel()` applies the approved donor audience filter and account gates to reads, unread counts, and read/unread mutations. Admin and facility panels retain their existing audience behavior.
- `NotificationDestination` resolves where a notification leads on each panel, at click time with the viewer's own access (request matches through `OpenRequestResource`, units through `UnitPageLocator`), rather than querying for each rendered notification. The bell calls `openNotification` with the audience ID; it reloads that ID through the signed-in user's filtered audience query, marks it read and redirects.
- Existing donor middleware remains persistent for Livewire requests. The scoped query also hides bell content on exempt gate pages while Terms, password change, or reactivation remains outstanding.
- The donor bell hides its Clear action and notification close buttons; server-side clear/remove handlers also refuse deletion in the donor panel. This preserves R6.3's receipt-based quiet period without adding another state table.
- The custom database-notification data adapter supplies `duration: persistent`. Without it, Filament defaults to a six-second timeout and emits `notificationClosed`, which can delete staff recipient rows while leaving the shared notification event in the database. The fix prevents automatic expiry; it does not reconstruct previously deleted recipient rows.

### D.10 — Breadcrumbs in the admin and facility panels
- Every page reads **sidebar group > sidebar item > record or page**, from one trait (`HasGroupedBreadcrumbs`), not from Filament's default (plural label, then "List" or "View"). The group is plain text and is left out when it has the item's name (`Users > Maria Cruz`); an item with no group starts at itself. A page that is not in the sidebar says where it sits by overriding `parentBreadcrumbs()` (Register account under Users).
- A resource with a view page and no record title defines `breadcrumbRecordTitle()`, so the record is named without changing the page's heading. A new resource page uses the trait; the rule is not repeated per page.

### D.11 — Time zone
- The system works in Manila time only (`APP_TIMEZONE`, default `Asia/Manila`): stored times, every time shown to a user, and the schedules (the 5 PM reminder runs in it). There is no per-viewer time zone. Times are shown by one rule (`When`: Today at, Tomorrow at, otherwise the date and time, 12-hour).

### D.12 — A confirmation before an action that cannot be taken back
- An action needs a confirmation when it cannot be taken back, tells someone outside the screen, or grants access or writes a clinical record, **and** its form does not already stop to say so (a required reason, a typed name, a proof, or a question that states the consequence). Lookups, notes and settings that can be switched back need none.
- A modal or slide-over action is made a wizard (`->steps()`): its fields are the first step and `ConfirmStep::make($facts)` is the last: a heading and lines listing what was entered, as labelled lines with the figures in bold, and nothing about what follows from it. The steps are not listed above the form (`ConfirmStep::withoutHeader()`), and the action's button sits on the last step. A page wizard ends on a Review step instead (Record donation attempt, Change target, Create account, Reserve blood unit) or a confirmation modal (Record crossmatch result).
- Applied to Record next donation stage, Record screening result, Record processing, Split into aliquots and Add access. The sweep behind the rule is `docs/agent-generated/confirmation-sweep-2026-11-03.md`.

### D.13 — Unfinished create forms
- A multi-step create page uses `KeepsFormDraft`: `restoreDraft()` in `mount()` in place of `form->fill()`, `savingDraft($step)` (or `saveDraft()` inside a step's own `afterValidation`) for each step that has a Next, `forgetDraft()` after a successful submit, `discardDraftAction()` among the header actions, and `draftFields()`, an allowlist. `cleanDraft()` takes out what is no longer valid and returns the words for the notice.
- An action's slide-over uses `KeepsActionDraft` (Record next stage): `restoreActionDraft()` where the form is filled when the action opens, `saveActionDraft()` from the first step's `afterValidation`, closing the slide-over caught in `unmountAction()`, and `discardActionDraftAction()` inside the step (a wizard action has no footer actions). The page names the draft after the record and the stage the form was opened for (`actionDraftKey()`, null once the record has moved on, which is how a form closed after its own write keeps nothing); `DonationAttempt` deletes the attempt's drafts when its status changes. The lifetime is `FormDrafts::CLINICAL_HOURS`.
- A single-page create page (a Filament create page) uses `AutosavesFormDraft`: it overrides `fillForm()` to restore, `afterCreate()` to forget, adds Discard draft to the header and puts `resources/views/filament/forms/draft-autosave.blade.php` above the form. The script asks `keepDraft()` (renderless, no validation) after 15 seconds and then every 30 while the form's state differs from what it last sent, and shows nothing. The administrator's drafts are scoped `admin`, a facility's `bsf:<id>`.
- `CreateBloodRequest` is a wizard whose picker works on a `RequestShape` (facility, blood type and Rh, patient, open slots per component) in place of a saved request: `BatchRequestRules::unitRefusalFor`, `ReservableUnitFinder::page` (a patient id) and `RequestStock` read it; a saved request makes its own with `RequestShape::fromRequest`. `RequestStock` is the publish rule: `RequestActionReasons::publish` (the button) and `PublishBloodRequestAction` (the server) both ask it.
- The table is `form_drafts` (one row per user, `bsf:<facility>` scope and form key), the data an encrypted array, replaced at each Next; `form-drafts:prune` deletes the rows past seven days. It is not OCC: a draft belongs to one person, and the last Next wins if they have two tabs open.
