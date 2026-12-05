<!--
Before a new installation publishes it:
  1. Set DPO_NAME, DPO_EMAIL and DPO_ADDRESS in .env (Sections 10, 17 and 18 take them from there), and check the operator named under the title.
  2. Set the effective date and version above, and the same two values in resources/js/pages/terms.tsx.
  3. Re-check it against requirements.md whenever the system's behaviour changes.
  4. The lawful bases (Section 12), the 10-year retention (Section 15) and the facility-as-controller split (Section 10) are assumptions to be confirmed or corrected by the adviser or Data Protection Officer. Whether the System may store per-test infectious-disease results (Sections 11 and 13) is unverified against RA 11166.
-->

# Aima Ormoc — Terms and Conditions

**Operated by:** Aima Ormoc ("we", "us")

**Effective date:** October 15, 2026 · **Version:** 1.0

Please read this document before using Aima Ormoc (the "System"). It has two parts:

- **Part A — Terms of Use:** the rules for using the System.
- **Part B — Data Privacy Notice:** what personal data we process, why, who can see it, how long we keep it, and your rights under the **Data Privacy Act of 2012 (Republic Act No. 10173)**.

---

> **Pilot-stage notice.** Aima Ormoc is a pilot-stage system, not a certified clinical system. Blood facilities stay responsible for every clinical decision, and nothing in the System replaces their procedures or a health professional's advice. Where an installation is used only for testing or demonstration, it holds made-up records, and anyone testing it must not enter real patient information.

---

## The short version

- **Accounts are opened in person.** A blood service facility (BSF) staff member registers you. A link sent to your contact lets you choose your own password, and staff never see it.
- **We process health information.** This includes your blood type, interview, physical exam and screening results, deferrals, and infectious-disease test results for each donation. Under Philippine law, health information is *sensitive personal information*.
- **The app shows you less than we record.** You can follow each visit stage by stage and see whether you are eligible to donate again. You will not see lab values, screening results, or what happened to your blood unit. Staff talk to you about those directly.
- **Blood banks can find and contact you.** Blood bank staff can filter donors by blood type, eligibility and distance, and see contact details, so they can reach out when supply is low. The facility that serves you must tell you this ([Section 7](#7-rules-for-staff-and-administrators)).
- **Screening results show staff only Passed or Failed.** Which test was reactive is hidden, and only an administrator of the blood bank that recorded the donation can reveal it, with a reason that is logged.
- **Live location is optional.** It is off unless you opt in. We keep only the nearest barangay, never your exact position. If you withdraw, it is permanently deleted.
- **Patient names stay with the requesting facility.** No other facility, the public, or donors can see them.
- **You can see audit records about your account.** Personal details in audit logs are masked. If an administrator unmasks a record about you, you are told.
- **Some records are kept for 10 years,** then anonymized. See [Section 15](#15-how-long-we-keep-data).
- **You decide how much you hear from us, and you can stop the use of your data.** See [Section 4](#4-notifications) and [Section 17](#17-your-rights-and-choices).
- **You have rights over your data** and can reach our Data Protection Officer at {{dpo_email}}. See [Section 17](#17-your-rights-and-choices).

---

## Contents

**Part A — Terms of Use**
1. [About the System and these Terms](#1-about-the-system-and-these-terms)
2. [Your account](#2-your-account)
3. [Donating blood](#3-donating-blood)
4. [Notifications](#4-notifications)
5. [Blood drives](#5-blood-drives)
6. [Public information, blood requests and patients](#6-public-information-blood-requests-and-patients)
7. [Rules for staff and administrators](#7-rules-for-staff-and-administrators)
8. [Acceptable use](#8-acceptable-use)
9. [No guarantees, liability, changes and governing law](#9-no-guarantees-liability-changes-and-governing-law)

**Part B — Data Privacy Notice**

10. [Who is responsible for your data](#10-who-is-responsible-for-your-data)
11. [What data we process](#11-what-data-we-process)
12. [Why we process it](#12-why-we-process-it)
13. [Who can see what](#13-who-can-see-what)
14. [Sharing your data](#14-sharing-your-data)
15. [How long we keep data](#15-how-long-we-keep-data)
16. [How we protect your data](#16-how-we-protect-your-data)
17. [Your rights and choices](#17-your-rights-and-choices)
18. [Complaints and contact](#18-complaints-and-contact)

---

# Part A — Terms of Use

## 1. About the System and these Terms

The System is used by blood service facilities (**BSFs**), meaning blood banks and blood stations, to register donors, record donations, track blood units from collection to issuance, manage blood requests for patients, organize blood drives, and keep donors informed.

These Terms apply to:

- **Donors** who hold an account;
- **BSF staff, facility administrators and app administrators** (together, "**Staff**");
- **Public visitors** who view public pages, such as a request's progress or a facility's supply status, without an account.

Patients who need blood, and their families, are not users. Facilities do enter patient information into the System, and Part B explains how it is protected.

By activating your account or continuing to use the System, you agree to these Terms. Public visitors agree to [Section 6](#6-public-information-blood-requests-and-patients) by using the public pages. If you do not agree, please do not use the System.

Where we need your consent for something specific, such as live location, we ask for it separately, and you can withdraw it. Part B is our notice to you; it is not a blanket consent.

## 2. Your account

**Registration.** BSF staff create accounts in person. There is no self-registration. If you already have a profile (for example, from earlier donations), your account is linked to it and no duplicate is created.

**First password and verification.** No one is given a password. Your account starts awaiting your password, and we send a link to your contact (mobile number or email). Opening it proves the contact is yours and lets you choose your password; the link works once and expires. A one-time code (OTP), which expires and can only be tried a limited number of times, is used when you sign in on a new device and when staff verify a contact with you.

**Your contacts.** A verified contact can belong to only one account. Staff can fix a mistyped contact that is not yet verified, and can verify one with a code you read out. Only an app administrator can release a verified contact, for example when a number has been reassigned. If that happens, we make sure you still have a way to be reached, and we tell you through another verified contact where you have one. Contact details already on your donor record may be linked to your account automatically, unless another donor's record or another user already holds the same contact. You can add a contact yourself and verify it with a code, and you can remove one yourself, except your last verified one. A donor record holds at most one email address and one phone number.

**Devices and passwords.** Logging in from a new device requires a code, and the device is then trusted. You can see and remove your trusted devices at any time. You can reset your password yourself with a link sent to a verified contact. If you have none, ask staff, who can send you a link.

**Keeping your account safe.** You agree to:

- keep your password and trusted devices secure;
- keep codes private. The only time you should read a code aloud to someone else is to a BSF staff member during an in-person registration or contact-verification step you are taking part in;
- keep your contact details and address accurate. A donor with no account is asked to confirm their contacts each time they donate;
- tell staff promptly if you lose a device or phone number.

**Deactivation, suspension and blocking.**

- You may deactivate your donor account. This is reversible: signing in again lets you confirm reactivation. No notification is sent for a self-deactivation.
- An app administrator, or a blood bank administrator for a donor account, may suspend or reactivate an account. You are notified through a verified contact. A suspended account cannot reactivate itself.
- **Blocking your profile** ([Section 17](#17-your-rights-and-choices)) suspends every account linked to it, whatever the role. You can do this yourself with **Stop using my data** in your account settings, which asks for your password. Unblocking does not reactivate accounts automatically.
- While an account is deactivated, suspended or blocked, you receive no donor notifications, are not matched to requests, and are not counted in blood drive headcounts. Deactivating or suspending your account limits your own access only. It does not delete your records, and it does not stop a blood bank from seeing your details in the donor directory, or from interviewing and collecting from you in person. Blocking does stop that.

## 3. Donating blood

**Staff run the process.** A donation visit moves through interview, physical examination, checkup, initial screening and phlebotomy. Trained staff decide at each stage whether you pass, and any stage can end in a deferral or cancellation, which staff record with a reason.

**The System is not a medical judgment.** The facility decides who may donate under applicable law and its own procedures. The System also applies a standard waiting period of 90 days between donations and an age range of 16 to 65, and staff screening still decides on the day. Nothing in the app replaces screening by the facility or advice from a health professional.

**Your eligibility.** Your home screen says whether you are eligible, and your Eligibility view says why. When you can only donate again after the waiting period or a temporary deferral, it shows the first date you may come. That date is a guide: it is not a clearance.

**Screening and deferrals.** Every donation is tested for infectious diseases (listed in [Section 11](#11-what-data-we-process)). If a result fails, the unit is discarded and staff may defer you temporarily, indefinitely or permanently. Your profile shows your current deferral status and end date, and the blood bank that recorded it, but the app does not show results or reasons. Other blood banks can see only that you are deferred and, for a temporary deferral, until when. They cannot see why, which bank recorded it, how long it is for or when. Staff see a screening result as Passed or Failed. Which test was reactive is hidden from them, and only an administrator of the blood bank that recorded the donation can reveal it. Any conversation about them comes from staff directly.

**Where your blood goes.** Your donation may go into the collecting facility's inventory, another facility's inventory, or a specific patient's request. Whole blood may be separated into components or smaller portions, and units may be moved between facilities, including facilities that do not use the System (once a unit leaves for such a facility, the System stops tracking it). Staff may contact you about how your donation is used, but you will not get an individual notice about whether it was used. A request's overall progress is public ([Section 6](#6-public-information-blood-requests-and-patients)). If a facility stops using the System, its open visits are cancelled, donations planned for it go to the collecting bank's inventory, and its units leave tracking until another facility re-enters them.

## 4. Notifications

Every notification appears in the app. Some are also sent to your verified contacts by SMS or email, or as a push alert. **Security notices** go to everyone with a verified contact, and **operational notices** go to donors. Staff receive operational notices in-app only.

**Your choices.**

- You can turn SMS/email delivery on or off for each contact. Security notices still reach every verified contact, and they still appear in the app.
- You can pause operational notices with a **break** whose length you choose, up to one year, and end it early.
- Outside a break you can switch off any of four groups: eligibility reminders, blood requests, drive announcements and drive changes. A group you switch off is not sent to any of your contacts and does not appear in your notifications.
- Security notices cannot be switched off or paused.

**Push alerts.** If you allow it, the Android app and your browser can show a push alert for a new notification. A push says only that there is something new and carries the notification's number, never its text: you read it after signing in. Each browser is asked separately and can be turned off in your notification settings. A push stops when you sign out of that browser, turn it off, or remove the device. Staff can allow push on their own browsers in the same way.

What we send donors:

- **Donation reminders** the day before you become eligible to donate again, and once more a month later if you have not donated and have heard nothing else from us.
- **Blood request matches** when a facility publishes a request for your exact blood type and Rh factor (or any published request, if your blood type is not yet on record). These messages do not include patient details.
- **Blood drive notices** ([Section 5](#5-blood-drives)).
- **Security notices**, for example a new trusted device, a password or contact change, or an account suspension.

These messages are generated automatically from your records and simple date calculations. They are reminders, not medical clearance.

## 5. Blood drives

Any BSF may host a blood drive. Donors who will be eligible by the drive's date are notified of it, and of any later change such as a postponement or cancellation. A donor who marked themselves willing for a drive still receives its change notices, unless they are on a break.

You can mark yourself "willing to attend" an upcoming drive. That mark is visible **only to you**. The host's staff see a headcount of donors with active accounts, never names. A donation you make at a drive may be linked to that drive in the facility's records.

## 6. Public information, blood requests and patients

**Public pages.** No account is needed. Anyone who has a blood request's reference can see its status and a progress card showing donations still needed, donations ongoing, the total donations the request asks for, and units ready. The card is totalled across all components and shows no names or per-donor information. Facilities also show public supply labels for each blood type. The only alert shown to the public and to donors is the critical one ("Critical low supply — X units left"), shown with the exact quantity. A facility may also choose to show plain counts above that point.

**Sharing a request.** A published request that is still open can be shared to Facebook from the public progress card. The share opens Facebook's own dialog and we hold no Facebook account. The post's preview names the blood type and the total number of donations needed, and shows no facility, patient or physician. We cannot take a post back, and Facebook may keep showing a preview it has already read. Facebook's own terms and privacy practices apply to anything you post there.

**Requests.** Facility staff enter blood requests on behalf of patients, naming the physician who ordered them. A request is private to the requesting facility until staff publish it. Once published, other verified facilities can see it without the patient's identity, and matching donors are notified. The patient's name and the physician's name are never visible outside the requesting facility.

**Patients.** Each facility keeps its own list of the patients its requests name: name, sex, birthdate and blood type. The list belongs to that facility alone. The same person at two facilities is two entries, and no other facility can read either.

## 7. Rules for staff and administrators

If you are Staff, you also agree to:

- use the System only for your duties and within the access your role gives you, looking at patient, donor and unit information only when you need it. Blood bank staff may use the donor directory and donors' contact details only to reach out about donating blood or to look after a donor's account at their request. Blood stations do not manage donors;
- tell every donor you serve, in plain words, before or at their first visit and whenever it changes, how the facility and the System handle their data: that blood banks in the network can see a donor's name, contacts, birthdate, blood type and availability, and that other banks see only whether a donor is deferred, never why; what screening results staff can see; how long records are kept; and how to use their rights ([Section 17](#17-your-rights-and-choices)). A donor without an account never sees these Terms, so this is how they learn. Keep the facility's own privacy manual in line with this document;
- not copy, photograph or share System information outside the System, except as your facility's procedures and the law allow;
- accept that everything you record, and your account and security actions, are attributed to you and kept in an audit trail. Each step of a donation names the person who did it, and a request names its physician. A facility keeps lists of these people, most of whom have no account, and its administrators manage them. Someone without an account who no longer wants to be named asks their facility administrator, who blocks them from being named again. Their name stays on the records that already carry it until the retention period in [Section 15](#15-how-long-we-keep-data) ends;
- know that other blood banks see only that a donor is deferred and until when, and keep unrelated personal details out of outcome notes (only your facility sees them);
- understand that an unfinished entry in a long form is kept for you, encrypted, so you can come back to it ([Section 16](#16-how-we-protect-your-data)). Do not rely on it as a record;
- if you print, save or copy information from the System (a report downloaded as a file included), treat the copy as confidential: keep it locked or on a device only you can open, share it only as your duties and the law require, and shred or delete it when it is no longer needed;
- not share your password, codes or trusted devices, and report suspected compromise at once to your facility administrator or an app administrator.

Misuse may lead to suspension and to liability under RA 10173 and other laws.

## 8. Acceptable use

Do not:

- give false information or pretend to be someone else;
- try to reach accounts, records or features you are not permitted to use;
- probe, disrupt or attempt to bypass the System's security;
- use information obtained through the System for anything other than the blood-service purpose it was provided for, including marketing, sale or harassment.

## 9. No guarantees, liability, changes and governing law

We work to keep the System reliable but cannot promise it will always be available or error-free, that a blood request will be fulfilled, or that any notification will arrive on time. If you need urgent medical help, contact a health facility or emergency services.

To the extent the law allows, Aima Ormoc is not liable for indirect or consequential losses arising from use of the System. Nothing in these Terms limits your rights under RA 10173, including your right to claim damages.

We may update these Terms and will tell you in the app. If a change needs your consent, we will ask again. These Terms are governed by the laws of the Republic of the Philippines.

---

# Part B — Data Privacy Notice

## 10. Who is responsible for your data

Each facility that uses the System decides why and how it uses the data of the donors it serves, and is responsible for that data as a personal information controller. Aima Ormoc provides and operates the System for the facilities and processes that data on their behalf, within the limits described below. Each facility must tell the donors it serves how their data is handled ([Section 7](#7-rules-for-staff-and-administrators)). We process personal data in line with the Data Privacy Act of 2012 (RA 10173), its Implementing Rules and Regulations, and issuances of the National Privacy Commission (NPC).

**Data Protection Officer:** {{dpo_name}} · {{dpo_email}} · {{dpo_address}}

## 11. What data we process

Some data you give us, some is recorded about you by staff, and some is generated by the System.

| Category | What it includes | Where it comes from |
|---|---|---|
| **Identity and profile** | Your name, sex, birthdate and photo, and your home address down to the barangay | You, through staff at registration |
| **Contact details** | Mobile number and/or email; whether each is verified; whether SMS/email delivery is switched on | You, or existing donor records |
| **Account and security** | Password; account status; the roles you hold; one-time-code challenges and their timing; trusted devices (identifier and label); access tokens issued to each device | You and the System |
| **Health and eligibility** | Blood type and Rh factor (recorded at initial screening); results and notes from interview, physical examination, checkup and initial screening, including vitals and lab values; deferral status, severity, end date, the visit it came from and the facility that recorded it; date of your last donation | Staff, at your visit |
| **Donation and blood unit records** | Each donation visit and its timeline (what happened, when, and who recorded it); infectious-disease test results (HIV, hepatitis B, hepatitis C, malaria, syphilis), stored test by test but shown to staff only as Passed or Failed; the units collected from you, any components or portions made from them, and their storage, compatibility testing, issuance, transfer and disposal, each linked back to you for traceability | Staff and the System |
| **Live location (optional)** | The barangay nearest to your device, while you have opted in. Your device reports it automatically, and we store at most one report an hour. The exact coordinates are used once to find the barangay and are never stored | Your device, only after you opt in |
| **Blood drive data** | Your "willing to attend" marks; donations linked to a drive | You and staff |
| **Notification data** | In-app notifications and whether you have read them; your SMS/email switches, groups switched off and any break; push registrations for your phone or browser; delivery attempts and failures | You and the System |
| **Audit records** | Who did what to which account, and when. Descriptions may copy personal details (for example a contact) into the entry. Records of any unmasking | The System |
| **Staff data** | Role, facility and account status. Actions Staff record are attributed to them by name | Staff, their facility, the System |
| **Facility personnel** | The names of the people a facility names on donation steps and requests (last, first and middle name and suffix), including physicians and others with no account | Facility staff |
| **Patient data** | Patient's last, first and middle name and suffix, sex, birthdate and blood type; the physician; the blood requested (type, Rh factor, components, number of units); the requesting facility and staff member; how the request is progressing | Facility staff. Not collected from patients directly |
| **Unfinished forms** | A working copy of a long form that staff have not finished: choices and references to records that already exist, never details typed about a person who is not on record, consents, or infectious-disease results | Staff, as they work |

Some data is calculated rather than collected, such as your next eligible donation date and your distance to a facility.

**Sensitive personal information.** Health information (blood type, screening and test results, deferrals, and patient blood needs) is sensitive personal information under RA 10173. We apply stricter access limits to it, described in [Section 13](#13-who-can-see-what).

## 12. Why we process it

| Purpose | Data mainly used |
|---|---|
| Register you, verify you and secure your login | Identity, contacts, account and security |
| Run the donation process and protect blood safety | Health and eligibility, donation and unit records |
| Trace a unit between donor and recipient if a safety issue arises | Donation and unit records |
| Match blood supply to patients' needs | Requests, patient data, facility inventory |
| Notify and remind donors | Contacts, blood type, eligibility dates, notification data |
| Let blood bank staff proactively reach donors when supply is low | Blood type, eligibility, distance (from your home barangay or, if you opted in, live location), contact details |
| Organize blood drives | Blood drive data, eligibility |
| Show who did each step, and who ordered each request | Facility personnel |
| Keep the System secure and accountable | Audit records, account and security |
| Report on a facility's activity, in totals and never by name | Donation, unit and request records |
| Meet legal and regulatory duties | As required |

**On what basis.** Registering you, notifying you and live location rest on your consent, which you give when you activate your account or answer the question, and can withdraw. For a donor without an account, the facility that serves them tells them how their data is handled ([Section 7](#7-rules-for-staff-and-administrators)). Running the donation process and screening you rest on medical treatment, because the facility needs your health information to decide whether it is safe for you to donate and for the recipient. Keeping the records that trace a unit between donor and recipient rests on a legal duty to be able to trace it if a safety issue arises.

**Automated processing.** Reminders, request matching and drive notices are generated automatically. We do not make automated decisions about whether you may donate. Staff decide that at screening.

**What we do not do.** We do not sell your personal data or use it for advertising.

## 13. Who can see what

| Who | What they can see |
|---|---|
| **You (donor)** | Your profile, contacts, trusted devices and notifications; whether you are eligible and, if you must wait, the date; your deferral status, end date and the blood bank that recorded it; your own "willing" marks; your visit history as short stage-by-stage descriptions (no lab values, no vitals, no reasons); audit entries about your account. When signed in with active donor access, published requests' blood type/Rh, requesting facility's public name, staff-declared emergency label and aggregate progress; never patient identity, private notes, handling facilities, slot details or individual donation outcomes |
| **Staff at the facility serving you** | Your profile and contact details, and the records of your visit. Screening reads Passed or Failed; an administrator of the blood bank that recorded the donation can reveal which test was reactive, with a logged reason, for 15 minutes. Any deferral they recorded, with its severity and reason |
| **The facility currently holding a blood unit** | The unit's record, and its history for the periods it held the unit. Not before it received it, and not after it sends it on. Its screening reads Passed or Failed, never which test was reactive |
| **Blood bank staff (donor directory and accounts)** | Donors filtered by blood type and Rh factor, eligibility and distance, with contact details; donors' profile and account details (including donors with no account, and donors whose account is deactivated or suspended), which they may correct on request; whether a donor is available, "Not available" if donating elsewhere, and "Deferred" (with the end date of a temporary one) if deferred by another bank: never the severity, the reason, or which bank and when. A blocked profile is not shown. A blood bank administrator may block a donor's profile when they withdraw consent. **Blood banks only**, not blood stations |
| **Other verified facilities** | Published requests (never patient identity or physician), and each other's real-time available blood quantities |
| **Only the requesting facility** | Patient names and its patient list, the physician, the request's own timeline, and any unpublished request |
| **Facility administrators** | Audit entries where their own facility is the subject, their facility's staff accounts, which they may block on a staff member's request (a blood station administrator sees only these, never donors), their facility's lists of patients and personnel, and their facility's combined activity log |
| **App administrators** | The audit trail (personal details masked unless unmasked with a justification), plus administration of accounts (people who hold one, never donors who only donated), such as following up on accounts left without a contact. **No access** to donation, blood unit or request records |
| **The public** | A request's aggregate progress card and facilities' supply labels. Public request pages keep this same limited response for every visitor, including signed-in users; they do not disclose a request's blood type/Rh, requesting facility or emergency flag. Nothing personal |

**Helping with a request.** Browsing blood banks or showing a request reference or QR does not book a visit, notify staff or reserve a slot. Staff check the request and assess donation eligibility at intake and screening. Staff may redirect a donation, and collection does not guarantee its use toward that request. An emergency label records the requesting facility's declaration, without promising a response time or immediate benefit from a fresh donation.

**Limits on what you see in the app.** You never see screening markers, produced units or their history, or any discard or rejection reason. Your app view shows only fields that have been specifically approved, so a field added later stays hidden from you until it is approved.

**Audit masking.** Audit entries that contain personal information are masked for everyone except the person they are about. An app administrator who needs to see one must give a written justification and gets a 15-minute window. Every other app administrator is notified. The unmasking is itself logged as an audit entry about you, so you can see it. The administrator who performed the original action gets no special exemption.

## 14. Sharing your data

- **Between facilities,** only as described in [Section 13](#13-who-can-see-what). When a unit moves to another facility, that facility sees the unit's record for the time it holds it.
- **Outside the System.** A unit sent to a facility that does not use the System leaves our tracking. That facility's own privacy practices apply. The same applies to units of a facility that stops using the System.
- **Delivery providers.** SMS and email pass through the telecom and email providers that deliver them. A push alert passes through Google's Firebase service (Android) or your browser's own push service, and carries only a fixed line and a notification number.
- **Maps.** Staff choose a facility's or a drive's location on an OpenStreetMap map and search for addresses with OpenStreetMap's address search. Donors' positions and details are not sent to either.
- **Facebook.** Only if someone shares a request there ([Section 6](#6-public-information-blood-requests-and-patients)).
- **Hosting and storage.** The System is hosted on a server chosen by whoever operates this installation. The original pilot is hosted on Amazon Web Services in Sydney, so its data may be stored and processed outside the Philippines. Aima Ormoc is responsible for how the System handles it on the facilities' behalf, and the hosting provider may only process it on our behalf.
- **Legal disclosures.** We may disclose data where the law, a court, the NPC, the Department of Health or another regulator requires it.

## 15. How long we keep data

An installation used only for testing or demonstration holds made-up records, and its operator deletes all of them when the testing ends. The periods below describe how the System works when it holds real records.

| Record | How long |
|---|---|
| **Audit trail** | 10 years from creation, then purged or anonymized. If the profile, donor or contact record an entry describes is anonymized sooner, the personal details copied into the entry are scrubbed at the same time. The entry itself (actor, action, time) remains |
| **Patient names on blood requests** | Removed 10 years after the request was last updated, together with the physician's name. The rest of the request stays, so clinical and traceability records can be kept. A patient on a facility's list is deleted once no request names them and they were blocked or left unchanged for 10 years |
| **Facility personnel names** | Removed from the records that carry them 10 years after the person's last activity, and not earlier because of a removal request |
| **Live location and your consent to it** | Permanently deleted when you withdraw consent |
| **Clinical and traceability records** (donations, screening, blood units) | 10 years, to protect blood safety and recipients, then anonymized |
| **Profile, donor and contact records** | Kept while needed, then anonymized at their retention limit (the System's design period is 10 years) |
| **Unfinished forms** | Deleted when the form is submitted, when the person discards them, after 7 days (24 hours for measurements taken during a visit), and when the person's profile is blocked |
| **Trusted devices and push registrations** | Until you remove them or sign out |
| **Notifications** | No automatic deletion schedule has been set yet. We will update this notice if that changes |

## 16. How we protect your data

- **Login protection:** one-time codes, a forced first-login password change, attempt limits, and a check on every request that your device is still trusted and your account is still active.
- **Limited access:** what each person can see depends on their role and facility, as set out in [Section 13](#13-who-can-see-what).
- **Audit masking:** personal details in the audit trail are masked, as set out in [Section 13](#13-who-can-see-what).
- **Location:** your exact position is never stored, only the nearest barangay.
- **Unfinished forms:** kept encrypted, visible only to the person who made them, and short-lived ([Section 15](#15-how-long-we-keep-data)).
- **Push alerts:** carry no personal information or notification text.
- **If something goes wrong:** if a breach affects your data, we will notify you and the NPC as the law requires. No system is perfectly secure, and we cannot guarantee that a breach will never happen.

## 17. Your rights and choices

Under RA 10173 you have the right to:

- **Be informed** of how your data is processed. This document is part of that.
- **Access** your data. Much of it is in the app (visit history, deferral status, contacts, devices, audit entries about your account). For the rest, ask the DPO.
- **Correct** inaccurate data. Ask staff or the DPO. A corrected clinical entry is marked void and replaced, not erased, so the history stays traceable.
- **Object** to processing, or **withdraw consent** where consent is the basis. You can:
  - withdraw live-location consent at any time, which permanently deletes the consent record and stored locations;
  - switch off SMS/email delivery for any contact;
  - switch off groups of operational notices, or pause them with a break;
  - turn push alerts off on any phone or browser;
  - deactivate your donor account.
- **Block, remove or destroy** your data where the law allows, for example if it is incomplete, outdated, false, unlawfully obtained, or no longer necessary. You can block your own profile with **Stop using my data** in your account settings, or ask staff to. That stops further use, suspends every account linked to the profile, ends any donation of yours in progress, and signs you out. Because blood-safety and traceability records must be kept to protect recipients, we may retain certain records in restricted form until their retention period ends, then anonymize them. Getting back means an administrator lifting the block, or a blood bank doing so when you come to donate.
- **Portability:** ask the DPO for a copy of your data in a structured, commonly used format, where the law applies.
- **Claim damages** if you suffer harm from inaccurate, unlawful or unauthorized processing.

To exercise a right, tell BSF staff or write to the DPO at {{dpo_email}}. We may ask you to confirm your identity first.

## 18. Complaints and contact

If you think your data has been mishandled, please contact our DPO first at **{{dpo_email}}**. You also have the right to complain to the **National Privacy Commission** (privacy.gov.ph).

For questions about these Terms: {{dpo_email}}.

---

*By using the System you acknowledge that you have read these Terms and this Data Privacy Notice.*
