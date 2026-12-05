<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class NotificationTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->notificationTypes() as $data) {
            DB::table('notification_types')->updateOrInsert(
                ['code' => $data['code']],
                $data,
            );
        }
    }

    /**
     * @return list<array{code: string, category: string, description: string, active: bool}>
     */
    private function notificationTypes(): array
    {
        return [
            ['code' => 'DEVICE_TRUSTED', 'category' => 'SECURITY', 'description' => 'A device was trusted for the user account.', 'active' => true],
            ['code' => 'PASSWORD_CHANGED', 'category' => 'SECURITY', 'description' => 'The user account password was changed.', 'active' => true],
            ['code' => 'PASSWORD_RESET_COMPLETED', 'category' => 'SECURITY', 'description' => 'The user account password reset was completed.', 'active' => true],
            ['code' => 'CONTACT_UNCLAIMED', 'category' => 'SECURITY', 'description' => 'A contact was removed from the user account.', 'active' => true],
            ['code' => 'CONTACT_ADDED', 'category' => 'SECURITY', 'description' => 'A contact was added to the user account.', 'active' => true],
            ['code' => 'CONTACT_RELEASED', 'category' => 'SECURITY', 'description' => 'A contact was released from the user account.', 'active' => true],
            ['code' => 'DONOR_ACCOUNT_SUSPENDED', 'category' => 'SECURITY', 'description' => 'The donor account was suspended by an administrator.', 'active' => true],
            ['code' => 'DONOR_ACCOUNT_REACTIVATED', 'category' => 'SECURITY', 'description' => 'The donor account was reactivated.', 'active' => true],
            ['code' => 'PROFILE_BLOCKED', 'category' => 'SECURITY', 'description' => 'The profile was blocked.', 'active' => true],
            ['code' => 'PROFILE_UNBLOCKED', 'category' => 'SECURITY', 'description' => 'The profile was unblocked.', 'active' => true],
            ['code' => 'APP_ADMIN_ACCOUNT_SUSPENDED', 'category' => 'SECURITY', 'description' => 'The app administrator account was suspended.', 'active' => true],
            ['code' => 'APP_ADMIN_ACCOUNT_REACTIVATED', 'category' => 'SECURITY', 'description' => 'The app administrator account was reactivated.', 'active' => true],
            ['code' => 'BSF_STAFF_ACCOUNT_SUSPENDED', 'category' => 'SECURITY', 'description' => 'The BSF staff account was suspended.', 'active' => true],
            ['code' => 'BSF_STAFF_ACCOUNT_REACTIVATED', 'category' => 'SECURITY', 'description' => 'The BSF staff account was reactivated.', 'active' => true],
            ['code' => 'BSF_STAFF_ROLE_CHANGED', 'category' => 'SECURITY', 'description' => 'The BSF staff account role was changed.', 'active' => true],
            ['code' => 'BSF_STAFF_FACILITY_CHANGED', 'category' => 'SECURITY', 'description' => 'The BSF staff account was moved to another facility.', 'active' => true],
            ['code' => 'FACILITY_SUSPENDED', 'category' => 'SECURITY', 'description' => 'The blood service facility was suspended.', 'active' => true],
            ['code' => 'FACILITY_KIND_CHANGED', 'category' => 'OPERATIONAL', 'description' => 'The blood service facility was changed from a blood bank to a blood station or back.', 'active' => true],
            ['code' => 'FACILITY_DECOMMISSIONED', 'category' => 'SECURITY', 'description' => 'The blood service facility was decommissioned.', 'active' => true],
            ['code' => 'FACILITY_DECOMMISSION_FINISHED', 'category' => 'OPERATIONAL', 'description' => 'The decommissioning of a blood service facility finished.', 'active' => true],
            ['code' => 'FACILITY_DECOMMISSION_STOPPED', 'category' => 'SECURITY', 'description' => 'The decommissioning of a blood service facility stopped before it finished.', 'active' => true],
            ['code' => 'FACILITY_CONTACT_REVOKED', 'category' => 'SECURITY', 'description' => 'A contact shown to the public was revoked from the facility by an app administrator.', 'active' => true],
            ['code' => 'FACILITY_REACTIVATED', 'category' => 'SECURITY', 'description' => 'The blood service facility was reactivated.', 'active' => true],
            ['code' => 'UNMASK_REQUESTED', 'category' => 'SECURITY', 'description' => 'An app administrator requested access to unmask an audit record.', 'active' => true],
            ['code' => 'INCOMING_UNIT_RESERVED', 'category' => 'OPERATIONAL', 'description' => 'A blood unit was reserved for transfer to this facility.', 'active' => true],
            ['code' => 'INCOMING_UNIT_WITHDRAWN', 'category' => 'OPERATIONAL', 'description' => 'A blood unit set aside for this facility is no longer available.', 'active' => true],
            ['code' => 'INCOMING_UNIT_REJECTED', 'category' => 'OPERATIONAL', 'description' => 'A blood unit set aside for another facility was declined by it.', 'active' => true],
            ['code' => 'DONATION_ELIGIBLE', 'category' => 'OPERATIONAL', 'description' => 'The donor is approaching eligibility to donate again.', 'active' => true],
            ['code' => 'BLOOD_REQUEST_MATCH', 'category' => 'OPERATIONAL', 'description' => 'A published blood request matches the donor.', 'active' => true],
            ['code' => 'DRIVE_REMINDER', 'category' => 'OPERATIONAL', 'description' => 'A blood drive is upcoming.', 'active' => true],
            ['code' => 'DRIVE_CANCELLED', 'category' => 'OPERATIONAL', 'description' => 'A blood drive was cancelled.', 'active' => true],
            ['code' => 'DRIVE_RESCHEDULED', 'category' => 'OPERATIONAL', 'description' => 'A blood drive schedule or venue changed.', 'active' => true],
            ['code' => 'DRIVE_CANCELLATION_REVERTED', 'category' => 'OPERATIONAL', 'description' => 'A blood drive cancellation was reverted.', 'active' => true],
            ['code' => 'DRIVE_PARTNER_INVITED', 'category' => 'OPERATIONAL', 'description' => 'A facility was invited to partner on a blood drive.', 'active' => true],
            ['code' => 'DRIVE_PARTNER_ACCEPTED', 'category' => 'OPERATIONAL', 'description' => 'A blood drive partnership invitation was accepted.', 'active' => true],
            ['code' => 'DRIVE_PARTNER_DECLINED', 'category' => 'OPERATIONAL', 'description' => 'A blood drive partnership invitation was declined.', 'active' => true],
            ['code' => 'DRIVE_PARTNER_INVITATION_CANCELLED', 'category' => 'OPERATIONAL', 'description' => 'The host cancelled a blood drive partnership invitation before it was answered.', 'active' => true],
            ['code' => 'DRIVE_PARTNER_WITHDRAWN', 'category' => 'OPERATIONAL', 'description' => 'A facility withdrew from a blood drive partnership.', 'active' => true],
        ];
    }
}
