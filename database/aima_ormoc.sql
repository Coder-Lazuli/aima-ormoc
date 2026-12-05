CREATE TABLE `users` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `profile_id` int UNIQUE NOT NULL,
  `password` text NOT NULL,
  `require_pw_change` bool NOT NULL DEFAULT 1 COMMENT 'after user logging in for the first time; retired for accounts that chose their own password from an activation link or reset link. Only the seeded first app admin (password from .env) and the older facility registration flow still set it',
  `activation_pending` bool NOT NULL DEFAULT 0 COMMENT 'true until the owner sets a first password from the password reset link (R1.17, R1.21); the stored password is a random unusable hash until then',
  `remember_token` varchar(255),
  `status` ENUM ('UNVERIFIED', 'VERIFIED') NOT NULL DEFAULT 'UNVERIFIED' COMMENT 'mirrors whether the person has a verified contact (R1.21); recalculated from contacts, never set on its own',
  `termsconditions_consented` bool NOT NULL DEFAULT 0,
  `verified_at` timestamp,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `contacts` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `contact` varchar(255) UNIQUE COMMENT 'cannot be updated',
  `kind` ENUM ('EMAIL', 'PHONE_NUMBER') NOT NULL,
  `claim_otp` varchar(255) COMMENT 'for verifying contact ownership during admin/staff registration or user adding contact themselves',
  `claim_otp_expiry` timestamp COMMENT 'server can only send another otp after this expires',
  `claiming_user_id` int COMMENT '?> in case user claim gets revoked by a verified user.     >? nullable when this contact has never been claimed by any user (donor-only claims are tracked separately)',
  `user_claimed_at` timestamp,
  `verified_at` timestamp,
  `otp_resend_count` int NOT NULL DEFAULT 0 COMMENT 'resets after another user claims contact; flag if unverified user loses claim to contact',
  `failed_attempts` int NOT NULL DEFAULT 0 COMMENT 'for user guessing the otp',
  `notify` bool NOT NULL DEFAULT 1 COMMENT 'automatic turn to 1 once agreed to terms and conditions',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `donor_claimed_contacts` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `contact_id` int NOT NULL,
  `donor_id` int NOT NULL COMMENT '?> since donor''s claim can be removed',
  `claimed_on` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `user_trusted_devices` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `device_id` varchar(255) NOT NULL COMMENT 'client-generated UUID, stored persistently on device/browser',
  `platform` ENUM ('WEB', 'ANDROID', 'IOS') NOT NULL,
  `label` varchar(255) COMMENT 'e.g. "Chrome on Windows", "iPhone 14" — for user-facing device list',
  `trusted_at` datetime NOT NULL COMMENT 'when this device last passed OTP',
  `last_logged_in_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `user_push_tokens` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `device_id` varchar(255) NOT NULL COMMENT 'the trusted device (user_trusted_devices.device_id) the token was sent from',
  `token` varchar(512) NOT NULL COMMENT 'the push service''s address for the phone; replaced when the phone sends a new one',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `last_seen_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `user_web_push_subscriptions` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `panel` ENUM ('donor', 'facility', 'admin') NOT NULL COMMENT 'the panel the person turned push on in; the notices of its list are the ones pushed',
  `device_id` varchar(255) NOT NULL COMMENT 'the browser (the device_id cookie, user_trusted_devices.device_id) the subscription was made in',
  `endpoint` text NOT NULL COMMENT 'the push service''s address for this browser, on one of its own hosts; the server posts here',
  `endpoint_hash` char(64) NOT NULL COMMENT 'sha256 of the endpoint, to find the rows of one browser',
  `p256dh` varchar(128) NOT NULL COMMENT 'the browser''s public key, for encrypting the push',
  `auth` varchar(64) NOT NULL COMMENT 'the browser''s authentication secret, for encrypting the push',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `last_seen_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `form_drafts` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `scope` varchar(64) NOT NULL COMMENT 'where the person was working, e.g. bsf:12 (the facility), so a person who works at two facilities has a draft at each',
  `form_key` varchar(64) NOT NULL COMMENT 'which form, e.g. create-batch',
  `data` longtext NOT NULL COMMENT 'the entry, encrypted; only the fields the form lists as keepable, never typed details of a person who is not on record',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP) ON UPDATE CURRENT_TIMESTAMP,
  `expires_at` datetime NOT NULL COMMENT 'seven days after the last Next; the prune command deletes the row after it'
);

CREATE TABLE `login_otp_challenges` (
  `id` int PRIMARY KEY AUTO_INCREMENT COMMENT 'Enforced separately as a partial unique index (not expressible in DBML syntax):     CREATE UNIQUE INDEX login_otp_challenges_active_unique     ON login_otp_challenges (user_id, contact_id, device_id) WHERE resolved_at IS NULL;',
  `user_id` int NOT NULL,
  `contact_id` int NOT NULL COMMENT 'verified contact the code was sent to',
  `device_id` varchar(255) NOT NULL,
  `otp` varchar(255) NOT NULL,
  `otp_expiry` datetime NOT NULL,
  `resend_count` int NOT NULL DEFAULT 0,
  `failed_attempts` int NOT NULL DEFAULT 0 COMMENT 'for user guessing the otp',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `resolved_at` timestamp
);

CREATE TABLE `account_tokens` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `contact_id` int NOT NULL COMMENT 'the contact the link was sent to; must still be claimed by user_id when the link is used',
  `token_hash` char(64) UNIQUE NOT NULL COMMENT 'SHA-256 of the token; the token itself is never stored',
  `code_hash` varchar(255) COMMENT 'hash of the 6-digit code sent to a mobile number; NULL for a link',
  `failed_attempts` int NOT NULL DEFAULT 0 COMMENT 'wrong guesses at the code; the code dies at the limit',
  `expires_at` datetime NOT NULL,
  `used_at` timestamp,
  `created_by` int COMMENT 'staff member who sent it; NULL for self-service and system',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `app_admin_accounts` (
  `id` uuid PRIMARY KEY,
  `user_id` int UNIQUE NOT NULL,
  `suspended` bool NOT NULL DEFAULT 0,
  `created_by` uuid,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `provinces_registered` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `name` varchar(255) UNIQUE NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `citiesmunicipalities_registered` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `province_id` int NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `barangays_registered` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `citymunicipality_id` int NOT NULL,
  `name` varchar(255) NOT NULL,
  `latitude` decimal(9,6) NOT NULL,
  `longitude` decimal(9,6) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `profiles` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `profile_img` varchar(255),
  `last_name` varchar(255),
  `first_name` varchar(255),
  `middle_name` varchar(100),
  `suffix` varchar(20),
  `sex` ENUM ('MALE', 'FEMALE') NOT NULL,
  `birthdate` date,
  `barangay_id` int NOT NULL,
  `block_status` ENUM ('ACTIVE', 'BLOCKED') NOT NULL DEFAULT 'ACTIVE',
  `block_requested_at` timestamp,
  `blocked_by` uuid,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `donor_accounts` (
  `id` uuid PRIMARY KEY,
  `user_id` int UNIQUE NOT NULL,
  `active_status` ENUM ('ACTIVE', 'DEACTIVATED', 'SUSPENDED') NOT NULL DEFAULT 'ACTIVE',
  `created_by` int NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC; self deactivation vs admin suspension race'
);

CREATE TABLE `consented_livetracking_donor_accs` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donor_acc_id` uuid UNIQUE NOT NULL,
  `consented_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `consented_donor_live_barangay_locs` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `consented_donor_acc_id` int UNIQUE NOT NULL,
  `live_barangay_id` int NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `donors` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `profile_id` int UNIQUE NOT NULL,
  `blood_type` ENUM ('A', 'B', 'AB', 'O'),
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE'),
  `deferral_status` ENUM ('TEMPORARY', 'INDEFINITE', 'PERMANENT'),
  `deferral_source_attempt_id` int,
  `deferred_until` date COMMENT 'set for TEMPORARY and only for it',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC',
  CONSTRAINT `donors_deferral_date_check` CHECK ((COALESCE(`deferral_status`, 'NONE') = 'TEMPORARY') = (`deferred_until` IS NOT NULL))
);

CREATE TABLE `blood_service_facilities` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `full_name` varchar(255) NOT NULL,
  `display_name` varchar(255) NOT NULL COMMENT 'one name space for verified and unverified facilities alike; uniqueness is carried by the keys below',
  `name_key` varchar(255) UNIQUE COMMENT 'the display name with case, accents, punctuation and spacing ignored; NULL once an unverified facility has been verified, which releases the name',
  `full_name_key` varchar(255) UNIQUE COMMENT 'the same for the full name; NULL once an unverified facility has been verified',
  `created_by` int NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `bsf_unverified` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `bsf_id` int UNIQUE NOT NULL,
  `created_by` int NOT NULL,
  `created_by_bsf_verified_id` int COMMENT 'the verified facility whose staff registered it; the only staff who may correct its name, and only while no other facility refers to it',
  `promoted_to_bsf_verified_id` int COMMENT 'set when an app administrator verifies it; the verified facility is a new one and this row is frozen, with the records that refer to it unchanged',
  `promoted_at` timestamp,
  `promoted_by` int,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `bsf_verified` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `bsf_id` int UNIQUE NOT NULL,
  `kind` ENUM ('BLOOD_BANK', 'BLOOD_STATION') NOT NULL,
  `status` ENUM ('ACTIVE', 'SUSPENDED', 'DECOMMISSIONED') NOT NULL DEFAULT 'ACTIVE',
  `scarcity_configured` bool NOT NULL DEFAULT 0 COMMENT 'off at creation and seeding; a facility administrator confirms the scarcity thresholds and public settings once on first login',
  `logo_img` varchar(255),
  `slug` varchar(255) UNIQUE NOT NULL,
  `barangay_id` int NOT NULL,
  `latitude` decimal(9,6) NOT NULL,
  `longitude` decimal(9,6) NOT NULL,
  `complete_address` varchar(255) NOT NULL COMMENT 'filled from geocoder result',
  `work_days_and_hrs` JSON NOT NULL,
  `donation_days_and_hrs` JSON COMMENT 'nullable for blood stations',
  `created_by` uuid NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `bsf_contacts` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `bsf_verified_id` int NOT NULL,
  `contact` varchar(255) UNIQUE COMMENT 'cannot be updated',
  `kind` ENUM ('EMAIL', 'PHONE_NUMBER'),
  `verified_at` timestamp,
  `otp` varchar(255),
  `otp_expiry` timestamp,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `bsf_scarcity_thresholds` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `bsf_verified_id` int NOT NULL,
  `type` ENUM ('A', 'B', 'AB', 'O') NOT NULL,
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE') NOT NULL,
  `component` ENUM ('WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA') NOT NULL,
  `threshold` int NOT NULL DEFAULT 0,
  `updated_by` uuid COMMENT 'only BSF ADMIN; NULL until first configuration since provisioning happens before any staff account exists',
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `bsf_scarcity_settings` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `bsf_verified_id` int UNIQUE NOT NULL,
  `is_quantity_public_view` bool NOT NULL DEFAULT 0 COMMENT 'show the exact count above the threshold; at or below it the count is always shown',
  `public_alerts_whole_blood` bool NOT NULL DEFAULT 1 COMMENT 'one flag per component, not per blood type; off means the public tier never raises a scarcity alert for it. Blood banks must keep all four on',
  `public_alerts_packed_rbc` bool NOT NULL DEFAULT 1,
  `public_alerts_platelets` bool NOT NULL DEFAULT 1,
  `public_alerts_fresh_frozen_plasma` bool NOT NULL DEFAULT 1,
  `updated_by` uuid COMMENT 'only BSF ADMIN; NULL until first configuration',
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `bsf_staff_accounts` (
  `id` uuid PRIMARY KEY,
  `user_id` int UNIQUE NOT NULL,
  `bsf_verified_id` int NOT NULL,
  `role` ENUM ('STAFF', 'ADMINISTRATOR') NOT NULL DEFAULT 'STAFF',
  `suspended` bool NOT NULL DEFAULT 0,
  `created_by` int NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `notifications` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `type` int NOT NULL,
  `notification` JSON NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `notification_types` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `code` varchar(255) UNIQUE NOT NULL COMMENT 'BLOOD_REQUEST_MATCH, DEVICE_TRUSTED, DRIVE_REMINDER, etc.',
  `category` ENUM ('SECURITY', 'OPERATIONAL') NOT NULL,
  `description` text,
  `active` bool NOT NULL DEFAULT 1
);

CREATE TABLE `notification_audience` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `notification_id` int NOT NULL COMMENT 'e.g., one notif for all staff of a bsf',
  `role` ENUM ('APP_ADMINISTRATOR', 'BLOOD_BANK_ADMINISTRATOR', 'BLOOD_BANK_STAFF', 'BLOOD_STATION_ADMINISTRATOR', 'BLOOD_STATION_STAFF', 'DONOR', 'ALL') NOT NULL COMMENT 'some notifications only for when user log in as donor for example  ',
  `read` bool NOT NULL DEFAULT 0,
  `dismissed_at` timestamp
);

CREATE TABLE `donor_operational_notif_break` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donor_acc_id` uuid UNIQUE NOT NULL,
  `break_until` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `donor_notification_preferences` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donor_acc_id` uuid NOT NULL,
  `group` ENUM ('ELIGIBILITY', 'BLOOD_REQUESTS', 'DRIVE_ANNOUNCEMENTS', 'DRIVE_CHANGES') NOT NULL COMMENT 'only opt-outs are stored; a group with no row is on',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE UNIQUE INDEX `donor_notification_preferences_donor_acc_id_group_unique` ON `donor_notification_preferences` (`donor_acc_id`, `group`);

CREATE TABLE `blood_units` (
  `serial_number` uuid PRIMARY KEY,
  `external_serial_number` varchar(64) UNIQUE COMMENT 'nullable; a plain serial number the unit arrived with, instead of a DIN and product code',
  `external_din` varchar(64) COMMENT 'nullable; the DIN printed on the unit''s own ISBT 128 label, when it arrived with one',
  `external_product_code` varchar(32) COMMENT 'nullable; the product code from the same label. Components of one donation share the DIN and differ only here, so the pair is unique, never the DIN alone',
  `type` ENUM ('A', 'B', 'AB', 'O') NOT NULL,
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE') NOT NULL,
  `component` ENUM ('WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA') NOT NULL DEFAULT 'WHOLE_BLOOD',
  `anticoagulant` ENUM ('CPDA_1', 'CPD', 'ACD') NOT NULL,
  `additive_solution` ENUM ('SAGM', 'AS_1', 'AS_3', 'AS_5', 'NONE') COMMENT 'nullable; packed RBC only: the solution the red cells are kept in, NONE when there is none',
  `malaria` bool,
  `syphilis_tpha` bool,
  `hbsag` bool,
  `hiv_ag_ab` bool,
  `anti_hcv` bool,
  `final_screened_by` varchar(255),
  `final_screened_at` timestamp,
  `collection` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `expiration` datetime NOT NULL,
  `max_approx_volume_ml` int NOT NULL,
  `current_approx_volume_ml` int NOT NULL,
  `min_temp_c` int NOT NULL,
  `max_temp_c` int NOT NULL,
  `donor_id` int,
  `status` ENUM ('PROCESSING', 'PROCESSED_TO_COMPONENT', 'QUARANTINED', 'STORED', 'ISSUED', 'ISSUED_UNRETURNED', 'TO_DISCARD', 'DISCARDED', 'IN_TRANSIT', 'TRANSFERRED_OUT_OF_SYS') NOT NULL,
  `root_id` uuid NOT NULL COMMENT 'the original collected whole blood unit this one traces back to;     self-referencing (root points to itself) for units with no parent',
  `derivation_type` ENUM ('COMPONENT_PROCESSING', 'ALIQUOT'),
  `parent_id` uuid,
  `source_bsf_id` int NOT NULL COMMENT 'source bsf before it''s added to the system.',
  `kept_by_verified_bsf` int NOT NULL,
  `batch_id` uuid COMMENT 'the batch this unit is in, NULL when in none; the batch holds the target and the receiving facility',
  `request_id` uuid COMMENT 'request_id NOT NULL AND request_unit_id NULL means status = PROCESSING',
  `request_unit_id` int UNIQUE COMMENT 'the request slot this unit is linked to; NULL when it is in none',
  `added_by` uuid NOT NULL,
  `added_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `blood_unit_timeline` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_id` uuid NOT NULL,
  `request_id` uuid,
  `request_unit_id` int,
  `patient_id` int COMMENT 'R4.2.5: the patient a crossmatch result is about (required on a PASSED/FAILED_CROSSMATCHING row); the request is only the one it was recorded against. Cleared when the patient is deleted',
  `batch_id` uuid,
  `action` ENUM ('ADDED', 'COLLECTED', 'PROCESSED_TO_COMPONENT', 'PROCESSED_FROM_WHOLE_BLOOD', 'PASSED_SCREENING', 'FAILED_SCREENING', 'STORED', 'ALIQUOTED_FROM_PARENT', 'ALIQUOTED', 'PASSED_CROSSMATCHING', 'FAILED_CROSSMATCHING', 'ISSUED', 'RETURNED_UNOPENED', 'RESERVED', 'RESERVATION_CLEARED', 'EXPIRED', 'DISCARDED', 'TRANSFERRED', 'MOVED') NOT NULL DEFAULT 'COLLECTED',
  `recorded_by` uuid,
  `bsf_verified_id_at_time` int NOT NULL COMMENT 'facility that held custody when this row was recorded —     set from blood_units.kept_by_verified_bsf at insert time, never modified afterward',
  `description` text NOT NULL COMMENT 'system-generated summary of the event',
  `notes` text COMMENT 'user/staff-provided rationale, when applicable',
  `voided_at` timestamp,
  `voided_by` uuid,
  `occured_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP) COMMENT 'may not always be the same time as when the user records it',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `blood_unit_custody_snapshots` (
  `id` bigint PRIMARY KEY AUTO_INCREMENT,
  `blood_id` uuid NOT NULL,
  `bsf_verified_id` int NOT NULL COMMENT 'the facility that held the unit and let it go',
  `released_at` timestamp NOT NULL COMMENT 'when the unit was handed to the courier',
  `parent_id` uuid,
  `derivation_type` ENUM ('COMPONENT_PROCESSING', 'ALIQUOT'),
  `type` ENUM ('A', 'B', 'AB', 'O') NOT NULL,
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE') NOT NULL,
  `component` ENUM ('WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA') NOT NULL,
  `anticoagulant` ENUM ('CPDA_1', 'CPD', 'ACD') NOT NULL,
  `additive_solution` ENUM ('SAGM', 'AS_1', 'AS_3', 'AS_5', 'NONE'),
  `collection` timestamp,
  `expiration` datetime NOT NULL,
  `max_approx_volume_ml` int NOT NULL,
  `current_approx_volume_ml` int NOT NULL,
  `min_temp_c` int,
  `max_temp_c` int,
  `external_serial_number` varchar(64),
  `external_din` varchar(64),
  `external_product_code` varchar(32),
  `source_bsf_id` int NOT NULL,
  `status` varchar(32) NOT NULL COMMENT 'the status the unit had in this facility just before it was handed over',
  `malaria` bool,
  `syphilis_tpha` bool,
  `hbsag` bool,
  `hiv_ag_ab` bool,
  `anti_hcv` bool,
  `final_screened_by` varchar(255),
  `final_screened_at` timestamp,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE INDEX `blood_unit_custody_snapshots_facility_unit_index` ON `blood_unit_custody_snapshots` (`bsf_verified_id`, `blood_id`);

CREATE TABLE `blood_batches` (
  `id` uuid PRIMARY KEY,
  `from_verified_bsf_id` int NOT NULL COMMENT 'the sender: the facility that holds the units while the batch is open or in transit',
  `target_kind` ENUM ('FACILITY', 'REQUEST') NOT NULL COMMENT 'FACILITY: set aside for the facility''s stock; REQUEST: for a blood request, one slot each',
  `destination_bsf_id` int NOT NULL COMMENT 'the receiving facility (verified or unverified); for a REQUEST target, the one that made the request',
  `request_id` uuid COMMENT 'REQUEST target only',
  `status` ENUM ('OPEN', 'IN_TRANSIT', 'CLOSED', 'CANCELLED') NOT NULL DEFAULT 'OPEN' COMMENT 'OPEN: before the courier; CLOSED: every unit received, returned or rejected, or handed outside the network; CANCELLED: emptied before dispatch',
  `created_by` uuid NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `dispatched_at` timestamp COMMENT 'when the courier took it; the sender cannot change the batch after',
  `dispatched_by` uuid,
  `closed_at` timestamp,
  `updated_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC',
  CONSTRAINT `blood_batches_target_check` CHECK ((`target_kind` = 'REQUEST') = (`request_id` IS NOT NULL))
);

CREATE INDEX `blood_batches_sender_status_index` ON `blood_batches` (`from_verified_bsf_id`, `status`);

CREATE INDEX `blood_batches_destination_status_index` ON `blood_batches` (`destination_bsf_id`, `status`);

CREATE INDEX `blood_batches_request_index` ON `blood_batches` (`request_id`);

CREATE TABLE `blood_batch_timeline` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_batch_id` uuid NOT NULL,
  `action` ENUM ('CREATED', 'UNITS_ADDED', 'UNITS_REMOVED', 'DISPATCHED', 'RETURNED', 'CLOSED', 'CANCELLED') NOT NULL,
  `recorded_by` uuid,
  `description` text NOT NULL COMMENT 'system-generated summary of the event',
  `notes` text COMMENT 'staff-provided note, when applicable',
  `details` json COMMENT 'for example how many units were added',
  `occured_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP) COMMENT 'may not always be the same time as when the user records it',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE INDEX `blood_batch_timeline_occured_at_index` ON `blood_batch_timeline` (`occured_at`);

CREATE INDEX `blood_batch_timeline_batch_time_index` ON `blood_batch_timeline` (`blood_batch_id`, `occured_at`);

CREATE TABLE `facility_decommissions` (
  `id` bigint PRIMARY KEY AUTO_INCREMENT,
  `bsf_verified_id` int NOT NULL,
  `started_by` uuid NOT NULL,
  `status` ENUM ('RUNNING', 'FAILED', 'COMPLETED') NOT NULL DEFAULT 'RUNNING',
  `step` varchar(32) COMMENT 'the step the run is on, or stopped at',
  `totals` json COMMENT 'what each step has settled so far',
  `last_error` text,
  `started_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `finished_at` timestamp,
  `unfinished_for_bsf_verified_id` bigint GENERATED ALWAYS AS (CASE WHEN `status` IN ('RUNNING', 'FAILED') THEN `bsf_verified_id` END) VIRTUAL
);

CREATE UNIQUE INDEX `facility_decommissions_one_unfinished_unique` ON `facility_decommissions` (`unfinished_for_bsf_verified_id`);

CREATE TABLE `patients` (
  `id` int PRIMARY KEY AUTO_INCREMENT COMMENT 'the patients a facility names on its own blood requests; never shared with another facility',
  `bsf_verified_id` int NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `first_name` varchar(255) NOT NULL,
  `middle_name` varchar(100),
  `suffix` varchar(20) COMMENT 'generational only, as on a profile',
  `sex` ENUM ('MALE', 'FEMALE') NOT NULL,
  `birthdate` date NOT NULL,
  `blood_type` ENUM ('A', 'B', 'AB', 'O') COMMENT 'the type of the latest request that names them (R5.6); a patient has one blood type, so a new request of another type waits until an open one is closed',
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE'),
  `name` varchar(255) NOT NULL COMMENT 'first, middle, last and suffix as one line, derived on save: what the list sorts and searches and the requests show',
  `identity_key` varchar(255) NOT NULL COMMENT 'the four name parts, the sex and the birthdate, derived on save; the same key at a facility is the same patient',
  `blocked_at` timestamp COMMENT 'blocked: no longer offered or accepted for a new request; never deleted while a request names them',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE UNIQUE INDEX `patients_bsf_verified_id_identity_key_unique` ON `patients` (`bsf_verified_id`, `identity_key`);

CREATE TABLE `blood_requests` (
  `id` uuid PRIMARY KEY,
  `is_emergency` bool NOT NULL DEFAULT 0,
  `status` ENUM ('PENDING', 'UNITS_ASSIGNED', 'UNITS_ON_SITE', 'DONE', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
  `patient_name` varchar(255) COMMENT 'the patient\'s name as one line (the list\'s, or typed for a paper request); cleared 10 years after the request is last updated',
  `patient_id` int COMMENT 'the patient on the facility patient list; NULL for a paper request, whose patient is only typed, and once the name is cleared',
  `physician` varchar(255) COMMENT 'who ordered it; required when a request is made, and cleared with the patient name after 10 years',
  `physician_personnel_id` int COMMENT 'the person on the facility personnel list; NULL for a paper request, whose physician is only typed here',
  `blood_type` ENUM ('A', 'B', 'AB', 'O') NOT NULL,
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE') NOT NULL,
  `published_at` timestamp COMMENT 'can only publish if status = PENDING',
  `published_by` uuid,
  `from_unverified_bsf_id` int COMMENT 'NOT NULL means unverified BSF request',
  `from_verified_bsf_id` int NOT NULL,
  `requested_by` uuid NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `blood_request_units` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_request_id` uuid NOT NULL,
  `component` ENUM ('WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA') NOT NULL COMMENT 'a request for multiple components',
  `status` ENUM ('PENDING', 'SCREENING_UNIT', 'READY_FOR_PICKUP', 'TRANSFERRED_OUT_OF_SYS', 'IN_TRANSIT', 'ON_SITE', 'ISSUED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
  `handling_bsf_verified_id` int,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP) COMMENT 'allow for future feature to add units of existing request',
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `request_unit_timeline` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_request_id` uuid NOT NULL,
  `request_unit_id` int COMMENT 'NULL for an event of the request itself',
  `action` ENUM ('REQUEST_MADE', 'SCREENING_UNIT', 'MARKED_READY_FOR_PICKUP', 'SENT_FOR_TRANSIT', 'MARKED_ON_SITE', 'ISSUED', 'SENDER_CANCELLED', 'REQUESTER_CANCELLED', 'DONOR_FAILED', 'UNIT_REJECTED', 'REQUESTER_DECLINED', 'PUBLISHED', 'EMERGENCY_MARKED', 'EMERGENCY_CLEARED', 'PATIENT_CORRECTED', 'BLOOD_TYPE_CHANGED') NOT NULL DEFAULT 'REQUEST_MADE',
  `recorded_by` uuid COMMENT 'NULL when the system recorded it, e.g. an expiry or an automatic release',
  `description` text NOT NULL,
  `notes` text,
  `occured_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `blood_drives` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `venue_name` varchar(255) NOT NULL,
  `venue_latitude` decimal(9,6) NOT NULL,
  `venue_longitude` decimal(9,6) NOT NULL,
  `complete_address` varchar(255) NOT NULL COMMENT 'filled from geocoder result',
  `start` datetime NOT NULL,
  `end` datetime NOT NULL,
  `organization_partners` json COMMENT 'now a field instead of a dedicated table',
  `banner_path` varchar(255) COMMENT 'optional cover photo, a path on the public disk',
  `headed_by_verified_bsf` int NOT NULL,
  `created_by` uuid NOT NULL COMMENT 'must be ADMIN',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `cancelled_at` timestamp,
  `cancelled_by` uuid COMMENT 'must be ADMIN',
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE TABLE `blood_drive_bsf_partners` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_drive_id` int NOT NULL,
  `partner_bsf_id` int NOT NULL,
  `invited_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `accepted_at` timestamp COMMENT 'declined and withdrawn invitations are removed from the table'
);

CREATE TABLE `blood_drive_timeline` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `blood_drive_id` int NOT NULL,
  `action` ENUM ('CREATED', 'POSTPONED', 'VENUE_CHANGED', 'ORG_PARTNERS_UPDATED', 'BANNER_CHANGED', 'BSF_INVITED', 'INVITATION_CANCELLED', 'INVITED_BSF_ACCEPTED', 'INVITED_BSF_DECLINED', 'INVITED_BSF_WITHDRAWN', 'CANCELLED', 'CANCELLATION_REVERTED') NOT NULL DEFAULT 'CREATED',
  `description` text NOT NULL COMMENT 'system generated',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `recorded_by` uuid COMMENT 'for ADMINs only; none when the system recorded it (a decommission, R3.1)',
  `partner_bsf_id` int
);

CREATE TABLE `blood_drive_willing_donors` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donor_acc_id` uuid NOT NULL,
  `blood_drive_id` int NOT NULL,
  `marked_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `facility_personnel` (
  `id` int PRIMARY KEY AUTO_INCREMENT COMMENT 'the physicians and other personnel a facility names; most have no account',
  `bsf_verified_id` int NOT NULL,
  `kind` ENUM ('OTHER', 'PHYSICIAN') NOT NULL DEFAULT 'OTHER' COMMENT 'which list: a physician is who a blood request names as having ordered it, everyone else is other personnel',
  `last_name` varchar(255) NOT NULL,
  `first_name` varchar(255),
  `middle_name` varchar(100),
  `suffix` varchar(20) COMMENT 'generational only, as on a profile',
  `name` varchar(255) NOT NULL COMMENT 'first, middle, last and suffix as one line, derived on save: what the lists sort and search and the records show',
  `identity_key` varchar(255) NOT NULL COMMENT 'the four name parts lower-cased, derived on save; what makes two spellings of one name the same person',
  `bsf_staff_account_id` uuid UNIQUE COMMENT 'set when this person has an account; the account then supplies the name',
  `blocked_at` timestamp COMMENT 'blocked: no longer suggested or accepted; never deleted while a record names them',
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC'
);

CREATE UNIQUE INDEX `facility_personnel_bsf_verified_id_identity_key_unique` ON `facility_personnel` (`bsf_verified_id`, `identity_key`);
CREATE TABLE `donation_attempts` (
  `id` int PRIMARY KEY AUTO_INCREMENT COMMENT 'one active attempt per donor is enforced by the unique index on active_key below',
  `donor_id` int NOT NULL,
  `from_blood_drive_id` int COMMENT 'NULL means the donation happened in the facility & not from drive',
  `blood_bank_id` int NOT NULL,
  `request_id` uuid COMMENT 'NULL means walk-in',
  `walkin_intended_bsf_id` int COMMENT 'NULL means blood_bank_id',
  `walkin_collection_path` ENUM ('PROCESSING', 'QUARANTINED'),
  `walkin_blood_type` ENUM ('A', 'B', 'AB', 'O'),
  `walkin_rh_factor` ENUM ('POSITIVE', 'NEGATIVE'),
  `parental_consent` bool NOT NULL DEFAULT 0 COMMENT 'a parent consented, recorded at intake for a donor aged 16 or 17; never edited',
  `status` ENUM ('WAITING_INTERVIEW', 'WAITING_EXAMINATION', 'WAITING_CHECKUP', 'WAITING_INITIAL_SCREENING', 'WAITING_PHLEBOTOMY', 'DEFERRED', 'DONOR_CANCELLED', 'BLOOD_BANK_CANCELLED', 'DONATED') NOT NULL DEFAULT 'WAITING_INTERVIEW',
  `interviewed_by` varchar(255),
  `interviewed_by_personnel_id` int,
  `blood_pressure_mmhg` varchar(255),
  `temperature_c` decimal(4,1),
  `pulse_rate_bpm` int,
  `weight_kg` decimal(5,2),
  `examined_by` varchar(255),
  `examined_by_personnel_id` int,
  `checked_up_by` varchar(255),
  `checked_up_by_personnel_id` int,
  `blood_type` ENUM ('A', 'B', 'AB', 'O'),
  `rh_factor` ENUM ('POSITIVE', 'NEGATIVE'),
  `hemoglobin` varchar(255),
  `screened_by` varchar(255),
  `screened_by_personnel_id` int,
  `collected_blood_id` uuid UNIQUE,
  `collected_by` varchar(255),
  `collected_by_personnel_id` int,
  `outcome_notes` text,
  `collected_unit_timeline_id` int UNIQUE,
  `started_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP) COMMENT 'when the attempt actually began;     may be entered after the fact, so this can differ from created_at',
  `ended_at` timestamp,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_by` uuid NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `updated_by` uuid NOT NULL,
  `version` int NOT NULL DEFAULT 1 COMMENT 'OCC',
  `active_key` bigint COMMENT 'stored: donor_id while ended_at IS NULL, NULL once ended; MySQL has no partial index, so this carries the unique key'
);

CREATE TABLE `donation_attempt_timeline` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donation_attempt_id` int NOT NULL,
  `action` ENUM ('APPLIED', 'CHANGE_TO_WALK_IN', 'CHANGE_TO_REQUESTED', 'REQUEST_CHANGED', 'PASSED_INTERVIEW', 'PASSED_PHYSICAL_EXAMINATION', 'PASSED_CHECKUP', 'PASSED_INITIAL_SCREENING', 'DONATED', 'DEFERRED', 'DEFERRAL_LIFTED', 'DONOR_CANCELLED', 'BLOOD_BANK_CANCELLED', 'SCREENING_REVEALED', 'STAGE_CORRECTED', 'SCREENING_RESULT_RECORDED') NOT NULL DEFAULT 'APPLIED',
  `description` text NOT NULL COMMENT 'system generated',
  `details` json,
  `deferral_timeline_voided_at` timestamp,
  `deferral_timeline_voided_by` uuid COMMENT 'must be ADMINISTRATOR',
  `deferral_lift_reason` text,
  `recorded_by` uuid COMMENT 'NULL for a system entry: a block ended the attempt (R2.2)',
  `occured_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `audits` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `actor_id` int COMMENT 'null when is_system = 1',
  `actor_role` ENUM ('APP_ADMINISTRATOR', 'BLOOD_BANK_ADMINISTRATOR', 'BLOOD_BANK_STAFF', 'BLOOD_STATION_ADMINISTRATOR', 'BLOOD_STATION_STAFF', 'DONOR', 'ALL') COMMENT 'hat the actor was wearing; null when is_system = 1',
  `is_system` bool NOT NULL DEFAULT 0 COMMENT 'true for automated/system-triggered events',
  `subject_type` varchar(255) COMMENT 'table the subject belongs to, e.g. donors, blood_service_facilities, contacts',
  `subject_id` int COMMENT 'paired with subject_type; nullable if no single entity applies',
  `action_id` int NOT NULL,
  `description` text,
  `details` JSON,
  `created_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

CREATE TABLE `audit_action_types` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `code` varchar(255) UNIQUE NOT NULL COMMENT 'CONTACT_VERIFIED, FACILITY_UPDATED, DEVICE_TRUSTED, etc.',
  `category` varchar(255) COMMENT 'account, security, facility, contact — for grouping in a UI',
  `description` text,
  `active` bool NOT NULL DEFAULT 1,
  `contains_personal_info` bool NOT NULL DEFAULT 1
);

CREATE TABLE `unmask_requests` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `audit_id` int NOT NULL,
  `requested_by` uuid NOT NULL,
  `justification` text NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `expires_at` datetime NOT NULL COMMENT '15-minute window'
);

CREATE TABLE `screening_reveals` (
  `id` int PRIMARY KEY AUTO_INCREMENT,
  `donation_attempt_id` int NOT NULL,
  `revealed_by` uuid NOT NULL,
  `reason` text NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT (CURRENT_TIMESTAMP),
  `expires_at` datetime NOT NULL COMMENT '15-minute window'
);

CREATE UNIQUE INDEX `donor_claimed_contacts_index_0` ON `donor_claimed_contacts` (`contact_id`, `donor_id`);

CREATE UNIQUE INDEX `user_trusted_devices_index_1` ON `user_trusted_devices` (`user_id`, `device_id`);

CREATE UNIQUE INDEX `user_push_tokens_user_id_device_id_unique` ON `user_push_tokens` (`user_id`, `device_id`);

CREATE UNIQUE INDEX `user_push_tokens_token_unique` ON `user_push_tokens` (`token`);

CREATE UNIQUE INDEX `form_drafts_user_id_scope_form_key_unique` ON `form_drafts` (`user_id`, `scope`, `form_key`);

CREATE INDEX `form_drafts_expires_at_index` ON `form_drafts` (`expires_at`);

CREATE UNIQUE INDEX `user_web_push_subscriptions_user_id_device_id_panel_unique` ON `user_web_push_subscriptions` (`user_id`, `device_id`, `panel`);

CREATE INDEX `user_web_push_subscriptions_endpoint_hash_index` ON `user_web_push_subscriptions` (`endpoint_hash`);

CREATE INDEX `account_tokens_index_2` ON `account_tokens` (`user_id`, `used_at`);

CREATE UNIQUE INDEX `citiesmunicipalities_registered_index_3` ON `citiesmunicipalities_registered` (`province_id`, `name`);

CREATE UNIQUE INDEX `barangays_registered_index_4` ON `barangays_registered` (`citymunicipality_id`, `name`);

CREATE UNIQUE INDEX `profiles_index_5` ON `profiles` (`last_name`, `first_name`, `middle_name`, `suffix`, `sex`, `birthdate`);

CREATE UNIQUE INDEX `bsf_scarcity_thresholds_index_6` ON `bsf_scarcity_thresholds` (`bsf_verified_id`, `type`, `rh_factor`, `component`);

CREATE UNIQUE INDEX `donation_attempts_one_active_per_donor` ON `donation_attempts` (`active_key`);

CREATE UNIQUE INDEX `blood_units_external_label_unique` ON `blood_units` (`external_din`, `external_product_code`);

CREATE INDEX `blood_units_status_expiration_index` ON `blood_units` (`status`, `expiration`);

CREATE INDEX `blood_units_custodian_status_expiration_index` ON `blood_units` (`kept_by_verified_bsf`, `status`, `expiration`);

CREATE INDEX `blood_unit_timeline_unit_facility_time_index` ON `blood_unit_timeline` (`blood_id`, `bsf_verified_id_at_time`, `occured_at`);

CREATE INDEX `blood_unit_timeline_facility_time_index` ON `blood_unit_timeline` (`bsf_verified_id_at_time`, `occured_at`);

CREATE INDEX `blood_drive_timeline_created_at_index` ON `blood_drive_timeline` (`created_at`);

CREATE INDEX `blood_requests_facility_status_emergency_index` ON `blood_requests` (`from_verified_bsf_id`, `status`, `is_emergency`);

CREATE INDEX `request_unit_timeline_occured_at_index` ON `request_unit_timeline` (`occured_at`);

CREATE INDEX `donation_attempts_bank_status_ended_index` ON `donation_attempts` (`blood_bank_id`, `status`, `ended_at`);

CREATE INDEX `donation_attempt_timeline_occured_at_index` ON `donation_attempt_timeline` (`occured_at`);

CREATE UNIQUE INDEX `notification_audience_index_7` ON `notification_audience` (`notification_id`, `user_id`);

CREATE UNIQUE INDEX `blood_drive_bsf_partners_index_8` ON `blood_drive_bsf_partners` (`blood_drive_id`, `partner_bsf_id`);

CREATE UNIQUE INDEX `blood_drive_willing_donors_index_9` ON `blood_drive_willing_donors` (`donor_acc_id`, `blood_drive_id`);

CREATE INDEX `audits_index_10` ON `audits` (`subject_type`, `subject_id`);

CREATE INDEX `audits_index_11` ON `audits` (`actor_id`);

CREATE INDEX `audits_index_12` ON `audits` (`action_id`);

ALTER TABLE `contacts` COMMENT = 'future suggestion: tackling contact recycling through monthly optional otp';

ALTER TABLE `donor_claimed_contacts` COMMENT = 'once a user associated with a donor record is registered, all contacts that the donor   claimed that the user did not used in registration will be automatically claimed by the user';

ALTER TABLE `login_otp_challenges` COMMENT = 'for logging in a new device; after verifying, check if the contact is still unverified and mark it as verified';

ALTER TABLE `account_tokens` COMMENT = 'the single-use password reset link, for choosing a first password and for resetting one; 24 hours while the person has no password yet, 15 minutes after; opening a link only shows the form, the submit consumes it';

ALTER TABLE `consented_livetracking_donor_accs` COMMENT = 'delete upon consent withdrawal';

ALTER TABLE `consented_donor_live_barangay_locs` COMMENT = 'remove from record if they withdrew consent;   it stores only the snapped barangay; raw coordinates are never persisted.';

ALTER TABLE `bsf_unverified` COMMENT = 'for recorded BSF without system access; cannot be updated only removed';

ALTER TABLE `bsf_scarcity_thresholds` COMMENT = 'created alongside with verified BSF creation';

ALTER TABLE `bsf_scarcity_settings` COMMENT = 'the facility-wide half of the scarcity configuration; one row, created alongside the thresholds at verified BSF creation';

ALTER TABLE `users` ADD FOREIGN KEY (`profile_id`) REFERENCES `profiles` (`id`);

ALTER TABLE `contacts` ADD FOREIGN KEY (`claiming_user_id`) REFERENCES `users` (`id`);

ALTER TABLE `donor_claimed_contacts` ADD FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`);

ALTER TABLE `donor_claimed_contacts` ADD FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`);

ALTER TABLE `user_trusted_devices` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `user_push_tokens` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `user_web_push_subscriptions` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `form_drafts` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `login_otp_challenges` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `login_otp_challenges` ADD FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`);

ALTER TABLE `account_tokens` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `account_tokens` ADD FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`);

ALTER TABLE `account_tokens` ADD FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

ALTER TABLE `app_admin_accounts` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `app_admin_accounts` ADD FOREIGN KEY (`created_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `app_admin_accounts` ADD FOREIGN KEY (`updated_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `citiesmunicipalities_registered` ADD FOREIGN KEY (`province_id`) REFERENCES `provinces_registered` (`id`);

ALTER TABLE `barangays_registered` ADD FOREIGN KEY (`citymunicipality_id`) REFERENCES `citiesmunicipalities_registered` (`id`);

ALTER TABLE `profiles` ADD FOREIGN KEY (`barangay_id`) REFERENCES `barangays_registered` (`id`);

ALTER TABLE `profiles` ADD FOREIGN KEY (`blocked_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `donor_accounts` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `donor_accounts` ADD FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

ALTER TABLE `donor_accounts` ADD FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

ALTER TABLE `consented_livetracking_donor_accs` ADD FOREIGN KEY (`donor_acc_id`) REFERENCES `donor_accounts` (`id`);

ALTER TABLE `consented_donor_live_barangay_locs` ADD FOREIGN KEY (`live_barangay_id`) REFERENCES `barangays_registered` (`id`);

ALTER TABLE `consented_donor_live_barangay_locs` ADD FOREIGN KEY (`consented_donor_acc_id`) REFERENCES `consented_livetracking_donor_accs` (`id`) ON DELETE CASCADE;

ALTER TABLE `donors` ADD FOREIGN KEY (`profile_id`) REFERENCES `profiles` (`id`);

ALTER TABLE `donors` ADD FOREIGN KEY (`deferral_source_attempt_id`) REFERENCES `donation_attempts` (`id`);

ALTER TABLE `blood_service_facilities` ADD FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

ALTER TABLE `blood_service_facilities` ADD FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_unverified` ADD FOREIGN KEY (`bsf_id`) REFERENCES `blood_service_facilities` (`id`);

ALTER TABLE `bsf_unverified` ADD FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_unverified` ADD FOREIGN KEY (`created_by_bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_unverified` ADD FOREIGN KEY (`promoted_to_bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_unverified` ADD FOREIGN KEY (`promoted_by`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_verified` ADD FOREIGN KEY (`bsf_id`) REFERENCES `blood_service_facilities` (`id`);

ALTER TABLE `bsf_verified` ADD FOREIGN KEY (`barangay_id`) REFERENCES `barangays_registered` (`id`);

ALTER TABLE `bsf_verified` ADD FOREIGN KEY (`created_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `bsf_verified` ADD FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_contacts` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_scarcity_thresholds` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_scarcity_thresholds` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `bsf_scarcity_settings` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_scarcity_settings` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `bsf_staff_accounts` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_staff_accounts` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `bsf_staff_accounts` ADD FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

ALTER TABLE `bsf_staff_accounts` ADD FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

ALTER TABLE `notifications` ADD FOREIGN KEY (`type`) REFERENCES `notification_types` (`id`);

ALTER TABLE `notification_audience` ADD FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

ALTER TABLE `notification_audience` ADD FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE;

ALTER TABLE `donor_operational_notif_break` ADD FOREIGN KEY (`donor_acc_id`) REFERENCES `donor_accounts` (`id`);

ALTER TABLE `donor_notification_preferences` ADD FOREIGN KEY (`donor_acc_id`) REFERENCES `donor_accounts` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`root_id`) REFERENCES `blood_units` (`serial_number`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`parent_id`) REFERENCES `blood_units` (`serial_number`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`source_bsf_id`) REFERENCES `blood_service_facilities` (`id`);


ALTER TABLE `blood_units` ADD FOREIGN KEY (`kept_by_verified_bsf`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`request_unit_id`) REFERENCES `blood_request_units` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`added_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`blood_id`) REFERENCES `blood_units` (`serial_number`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`request_unit_id`) REFERENCES `blood_request_units` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE SET NULL;

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`recorded_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`bsf_verified_id_at_time`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`voided_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_unit_custody_snapshots` ADD FOREIGN KEY (`blood_id`) REFERENCES `blood_units` (`serial_number`);

ALTER TABLE `blood_unit_custody_snapshots` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_unit_custody_snapshots` ADD FOREIGN KEY (`source_bsf_id`) REFERENCES `blood_service_facilities` (`id`);

ALTER TABLE `facility_decommissions` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `facility_decommissions` ADD FOREIGN KEY (`started_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`published_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`from_unverified_bsf_id`) REFERENCES `bsf_unverified` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`from_verified_bsf_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`requested_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_request_units` ADD FOREIGN KEY (`blood_request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `blood_request_units` ADD FOREIGN KEY (`handling_bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `request_unit_timeline` ADD FOREIGN KEY (`blood_request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `request_unit_timeline` ADD FOREIGN KEY (`request_unit_id`) REFERENCES `blood_request_units` (`id`);

ALTER TABLE `request_unit_timeline` ADD FOREIGN KEY (`recorded_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_drives` ADD FOREIGN KEY (`headed_by_verified_bsf`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_drives` ADD FOREIGN KEY (`created_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_drives` ADD FOREIGN KEY (`cancelled_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_drive_bsf_partners` ADD FOREIGN KEY (`blood_drive_id`) REFERENCES `blood_drives` (`id`);

ALTER TABLE `blood_drive_bsf_partners` ADD FOREIGN KEY (`partner_bsf_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_drive_timeline` ADD FOREIGN KEY (`blood_drive_id`) REFERENCES `blood_drives` (`id`);

ALTER TABLE `blood_drive_timeline` ADD FOREIGN KEY (`recorded_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_drive_timeline` ADD FOREIGN KEY (`partner_bsf_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_drive_willing_donors` ADD FOREIGN KEY (`donor_acc_id`) REFERENCES `donor_accounts` (`id`);

ALTER TABLE `blood_drive_willing_donors` ADD FOREIGN KEY (`blood_drive_id`) REFERENCES `blood_drives` (`id`);

ALTER TABLE `facility_personnel` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `facility_personnel` ADD FOREIGN KEY (`bsf_staff_account_id`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `facility_personnel` ADD FOREIGN KEY (`created_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`interviewed_by_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`examined_by_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`checked_up_by_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`screened_by_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`collected_by_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`physician_personnel_id`) REFERENCES `facility_personnel` (`id`);

ALTER TABLE `blood_requests` ADD FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`);

ALTER TABLE `patients` ADD FOREIGN KEY (`bsf_verified_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `patients` ADD FOREIGN KEY (`created_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`from_blood_drive_id`) REFERENCES `blood_drives` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`blood_bank_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`walkin_intended_bsf_id`) REFERENCES `blood_service_facilities` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`collected_blood_id`) REFERENCES `blood_units` (`serial_number`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`collected_unit_timeline_id`) REFERENCES `blood_unit_timeline` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`created_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `donation_attempts` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `donation_attempt_timeline` ADD FOREIGN KEY (`donation_attempt_id`) REFERENCES `donation_attempts` (`id`);

ALTER TABLE `donation_attempt_timeline` ADD FOREIGN KEY (`deferral_timeline_voided_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `donation_attempt_timeline` ADD FOREIGN KEY (`recorded_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `audits` ADD FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`);

ALTER TABLE `audits` ADD FOREIGN KEY (`action_id`) REFERENCES `audit_action_types` (`id`);

ALTER TABLE `unmask_requests` ADD FOREIGN KEY (`audit_id`) REFERENCES `audits` (`id`);

ALTER TABLE `unmask_requests` ADD FOREIGN KEY (`requested_by`) REFERENCES `app_admin_accounts` (`id`);

ALTER TABLE `screening_reveals` ADD FOREIGN KEY (`donation_attempt_id`) REFERENCES `donation_attempts` (`id`);

ALTER TABLE `screening_reveals` ADD FOREIGN KEY (`revealed_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_units` ADD FOREIGN KEY (`batch_id`) REFERENCES `blood_batches` (`id`);

ALTER TABLE `blood_unit_timeline` ADD FOREIGN KEY (`batch_id`) REFERENCES `blood_batches` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`from_verified_bsf_id`) REFERENCES `bsf_verified` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`destination_bsf_id`) REFERENCES `blood_service_facilities` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`created_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`dispatched_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_batches` ADD FOREIGN KEY (`updated_by`) REFERENCES `bsf_staff_accounts` (`id`);

ALTER TABLE `blood_batch_timeline` ADD FOREIGN KEY (`blood_batch_id`) REFERENCES `blood_batches` (`id`);

ALTER TABLE `blood_batch_timeline` ADD FOREIGN KEY (`recorded_by`) REFERENCES `bsf_staff_accounts` (`id`);
