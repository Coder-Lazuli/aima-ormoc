<?php

namespace Database\Seeders;

use App\Models\AuditActionType;
use Illuminate\Database\Seeder;

class AuditActionTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->actionTypes() as $data) {
            AuditActionType::query()->updateOrCreate(['code' => $data['code']], $data);
        }
    }

    /**
     * @return list<array{code: string, category: string, contains_personal_info: bool, description: string}>
     */
    private function actionTypes(): array
    {
        return [
            ['code' => 'ACCOUNT_REGISTERED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A staff member registered a user account in person.'],
            ['code' => 'CONTACT_CLAIMED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A contact was claimed by a user (unverified).'],
            ['code' => 'CONTACT_VERIFIED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A claimed contact was verified via a one-time code.'],
            ['code' => 'CONTACT_UNCLAIMED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A user removed their claim on a contact.'],
            ['code' => 'CONTACT_OVERRIDE_OTP', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A fresh contact claim conflict was overridden by entering the one-time code sent to the contact itself.'],
            ['code' => 'CONTACT_OVERRIDE_STALE', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A stale (older than 24h) contact claim was overridden by staff.'],
            ['code' => 'CONTACT_RELEASED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'An admin released a verified contact so it can be reclaimed.'],
            ['code' => 'DONOR_CONTACT_CLAIMED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'The email or phone number a walk-in donor gave at intake was recorded and claimed by the donor.'],
            ['code' => 'DONOR_CONTACT_UNCLAIMED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A donor\'s claim on a contact ended: the contact was verified to a user, the donor now has an account, or a blood bank administrator removed it.'],
            ['code' => 'CONTACT_RECONFIRMED', 'category' => 'contact', 'contains_personal_info' => true, 'description' => 'A donor contact was confirmed accurate during intake.'],
            ['code' => 'DEVICE_TRUSTED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A user device passed its OTP challenge and is now trusted.'],
            ['code' => 'DEVICE_REVOKED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A trusted device was revoked, signing the user out of that device.'],
            ['code' => 'PASSWORD_CHANGED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A user password was changed.'],
            ['code' => 'PASSWORD_RESET_REQUESTED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A password reset was requested for an account.'],
            ['code' => 'PASSWORD_RESET_COMPLETED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A password reset was completed.'],
            ['code' => 'PROFILE_BLOCKED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A profile was blocked from active processing.'],
            ['code' => 'PROFILE_UPDATED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A person\'s identity details were corrected.'],
            ['code' => 'DONOR_BLOOD_TYPE_CHANGED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A donor\'s recorded blood type was changed by an initial screening that found another.'],
            ['code' => 'PROFILE_UNBLOCKED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A blocked profile resumed processing.'],
            ['code' => 'DONOR_ACCOUNT_DEACTIVATED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A donor account was deactivated by its owner.'],
            ['code' => 'DONOR_ACCOUNT_SUSPENDED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A donor account was suspended by staff.'],
            ['code' => 'DONOR_ACCOUNT_REACTIVATED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'A donor account was reactivated.'],
            ['code' => 'LIVE_TRACKING_CONSENT_WITHDRAWN', 'category' => 'privacy', 'contains_personal_info' => true, 'description' => 'A donor withdrew consent for live location tracking.'],
            ['code' => 'PERSONNEL_RENAMED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A person on a facility\'s lists of personnel was renamed.'],
            ['code' => 'PERSONNEL_KIND_CHANGED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A person was moved between a facility\'s lists of physicians and other personnel.'],
            ['code' => 'PERSONNEL_BLOCKED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A person was blocked on a facility\'s lists of personnel.'],
            ['code' => 'PERSONNEL_UNBLOCKED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A person was unblocked on a facility\'s lists of personnel.'],
            ['code' => 'PERSONNEL_MERGED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'Two entries of a facility\'s list of personnel were merged into one person.'],
            ['code' => 'PERSONNEL_LINKED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A person on a facility\'s list of personnel was tied to their staff account.'],
            ['code' => 'PATIENT_UPDATED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A patient on a facility\'s list was corrected (the entry says which facts, never what they were).'],
            ['code' => 'PATIENT_BLOCKED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A patient was blocked on a facility\'s list of patients.'],
            ['code' => 'PATIENT_UNBLOCKED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A patient was unblocked on a facility\'s list of patients.'],
            ['code' => 'PATIENT_MERGED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'Two entries of a facility\'s list of patients were merged into one patient.'],
            ['code' => 'FACILITY_CREATED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility record was created.'],
            ['code' => 'FACILITY_UPDATED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility record was updated.'],
            ['code' => 'FACILITY_SUSPENDED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility was suspended.'],
            ['code' => 'FACILITY_REACTIVATED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility was reactivated.'],
            ['code' => 'FACILITY_KIND_CHANGED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility was changed from a blood bank to a blood station or back.'],
            ['code' => 'FACILITY_DECOMMISSIONED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A blood service facility was decommissioned.'],
            ['code' => 'FACILITY_DECOMMISSION_FINISHED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'The decommissioning of a blood service facility finished, with its totals.'],
            ['code' => 'FACILITY_CONTACT_ADDED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A contact shown to the public was added to a facility.'],
            ['code' => 'FACILITY_CONTACT_REMOVED', 'category' => 'facility', 'contains_personal_info' => false, 'description' => 'A contact shown to the public was removed from a facility.'],
            ['code' => 'BSF_STAFF_ACCOUNT_CREATED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A BSF staff account was created.'],
            ['code' => 'BSF_STAFF_ACCOUNT_SUSPENDED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A BSF staff account was suspended.'],
            ['code' => 'BSF_STAFF_ACCOUNT_REACTIVATED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A BSF staff account was reactivated.'],
            ['code' => 'BSF_STAFF_ROLE_CHANGED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A BSF staff account role was changed.'],
            ['code' => 'BSF_STAFF_FACILITY_CHANGED', 'category' => 'facility', 'contains_personal_info' => true, 'description' => 'A BSF staff account was moved to another facility.'],
            ['code' => 'APP_ADMIN_ACCOUNT_CREATED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'An app administrator account was created.'],
            ['code' => 'APP_ADMIN_ACCOUNT_SUSPENDED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'An app administrator account was suspended.'],
            ['code' => 'APP_ADMIN_ACCOUNT_REACTIVATED', 'category' => 'account', 'contains_personal_info' => true, 'description' => 'An app administrator account was reactivated.'],
            ['code' => 'TERMS_ACCEPTED', 'category' => 'privacy', 'contains_personal_info' => false, 'description' => 'A user accepted the Terms and Conditions.'],
            ['code' => 'REPORT_PRINTED', 'category' => 'privacy', 'contains_personal_info' => false, 'description' => 'A report was printed.'],
            ['code' => 'REPORT_DOWNLOADED', 'category' => 'privacy', 'contains_personal_info' => false, 'description' => 'A report was downloaded as a file.'],
            ['code' => 'AUDIT_UNMASKED', 'category' => 'security', 'contains_personal_info' => true, 'description' => 'A masked audit record was unmasked by an app administrator.'],
        ];
    }
}
