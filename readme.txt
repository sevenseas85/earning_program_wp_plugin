=== Vorwerk Earning Portal ===
Tags: earning, rewards, sales, enrollment
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.14.0
License: GPLv2 or later

Studio Owner / Advisor Earning Programs (TM7): enrollment, serial-number sales, rewards, email-OTP login.

== Description ==

Adds the Earning Portal (shortcode `[vorwerk_portal]`) and the Vorwerk Earning admin menu.

Requirements: WordPress 5.8+, PHP 7.4+, MySQL 5.6.5+ or MariaDB 10.0+ (InnoDB).

== Installation ==

1. Download `vorwerk-earning-portal.zip` from the latest GitHub release.
2. Plugins → Add New → Upload Plugin, choose the zip, activate.
3. Optional: Vorwerk Earning → Import / Export to load programs and rules exported from another site.

Later versions appear under Dashboard → Updates like any other plugin, and the auto-update toggle works.

== Changelog ==

= 2.14.0 =
* Notifications: add {studio_email} and / or {advisor_email} to "Send to", per template. Each new enrollment or reward is then also emailed to the Advisor's own Studio and / or to that Advisor, as separate emails. Both also work in the subject and message.
* Test emails never go to a Studio or an Advisor.

= 2.13.0 =
* Sign-in: "Quên mật khẩu?" lets portal users set a new password with a 6-digit code sent by email. They are signed in afterwards, and their other devices are signed out.
* The reply never tells whether an account exists. Codes last 10 minutes and work once; requests and wrong codes are limited per account and per IP address.

= 2.12.0 =
* Portal: new tab "Thể lệ chương trình" with the rules and conditions of the selected program, for signed-in users only.
* Vorwerk Earning → Program pages: one page per program, edited in the block editor. The first text is a draft made from the program's dates and active rules; it is shown after you publish it.
* The Vorwerk Admin role can edit the program pages and upload images (Media Library).

= 2.11.3 =
* Add sales: Program is always the program selected in the portal. Changing it in the form also changes the Dashboard and Records.
* A program without enrolled Advisors stays selected and the form says so; it no longer goes blank or moves to another program.
* Dashboard, Advisors list: shows only Advisors enrolled in the selected program, with a new Program column.
* Faster lists, Dashboard, CSV reports and nightly reward check: data is loaded in batches instead of row by row. Results are unchanged.
* Campaign & Rules: the active / inactive label shows what is saved, with a reminder when a change has not been saved yet.
* Notifications: the language is always restored, also when sending fails.
* Sign-in: at most 5 new codes per sign-in, and 10 wrong codes for one account block it for 15 minutes.
* Users & Hierarchy: saving a user (including moving an Advisor to another Studio) is all or nothing.
* Alpine.js and Chart.js are included in the plugin; the portal no longer loads scripts from other servers.

= 2.11.2 =
* Sales figures now follow the program: after saving a sale, the Dashboard and Records show the program the sale was recorded in.
* Add sales starts with the program chosen on the Dashboard (it can still be changed in the form).
* Changing the program clears the previous program's figures at once, and a slow reply can no longer show figures of another program.
* The program name is shown under "TM7 sold" and above the Sales list.

= 2.11.1 =
* QUÀ TẶNG ĐẶC BIỆT THÁNG 1 2027: the window end of existing enrollments is recalculated so it never passes the program end (31/01/2027). No other program changes.

= 2.11.0 =
* An Advisor can now be in several programs at the same time. Admin no longer has to set the old enrollment to inactive first; the same program still cannot be joined twice.
* Each program is separate: its own enrollment, rules, welcome gift, sales and rewards. Joining a new program no longer cancels or blocks the welcome gift of another program.
* Recording a sale: choose the program first, then the Advisor. The sale counts only in that program; record it again under another program to count it there too.
* A serial number is unique within one program (the same device can be recorded once in each program).
* Moving an Advisor to another Studio moves all of their live enrollments.
* Campaign & Rules: "Copy this program" creates a new Draft program with all rules (active and inactive) and the program settings. Each rule's dates can be set while copying.
* Welcome gift rules: the "Enrolled on or after" date can now be seen and changed on the rule card; a warning shows when the gift dates are outside the enrollment period.

= 2.10.0 =
* TM7 rules (personal units) can use fixed dates: "Fixed window from / to" under Campaign & Rules. With a fixed end date the window is the same for every Advisor, whatever the enroll date; sales still count only from the Advisor's enroll date.
* January 2027 program: Fast Track (4 TM7) now runs 01/01/2027 – 28/02/2027 for everyone instead of 45 days from enrollment (updated only if Admin had not changed the rule).

= 2.9.1 =
* Fix: "Save rule" under Campaign & Rules did nothing on most rules (hidden fields blocked the form).

= 2.9.0 =
* Admin can set when Studio Owner enrollment stops (Campaign & Rules: "Enrollment opens", "Enrollment expires", "Enforce enrollment period"). After the expiry date a Studio Owner cannot enroll Advisors, even with a back-dated enroll date; Admin still can. The Enroll form shows a closed notice.
* January 2027 program: Studio Owner enrollment stops after 16/01/2027 (updated only if the date is still the original 15/04/2027).

= 2.8.0 =
* Import / Export: new "Clear Advisors and sales data" (Admin only, type DELETE to confirm). Deletes every Advisor and their WordPress login, enrollments, contract files, sales, invoice files, rewards and notifications. Studio Owners, Admins, Sale Admins, programs, rules and settings are kept; the audit log records who cleared the data.
* Uninstall with VW_EP_DELETE_DATA also removes the invoice attachments table.

= 2.7.0 =
* New program Earning Program January 2027 (JAN2027-TM7, 01/01–15/04/2027), seeded as Draft: activate it under Campaign & Rules. Welcome gift for enrollments in January, Fast Track (4 TM7 in 45 days) or 6 TM7 in 90 days for one free TM7 provided by the Studio Owner, lunch box (1 TM7 in 60 days), suitcase (2 TM7 in 60 days), and a 2,500,000 VND voucher for Studio Owners with 2 new Advisors selling in January.
* Programs can end every Advisor window at the program end date (Campaign & Rules: "Windows end at the program end date"). The overall window uses the longest TM7 rule.
* Programs can limit how far back a Studio Owner may set the enroll date (Campaign & Rules: "Enroll date at most N days back"). Admin is not limited. Both settings are included in config Import / Export.
* Add sales: the invoice must be attached (PDF, JPG or PNG, up to 5 files, 20 MB each). Admin can save without a file by giving a reason. Studio Owners, Admin and Sale Admin can download the files from Records and the wp-admin Sales screen; Advisors cannot. The sales CSV shows the number of files.
* A program with two TM7 rules pays the device once: the first one reached wins, the program is then complete and no further reward is earned. Rewards reached before that day are kept.
* Account menu next to the notification bell: view your profile (read only) and change your password. Sign out moved into the menu.

= 2.6.0 =
* Notifications: every new enrollment and reward earned appears in a new Notifications tab in the portal (bell with unread count). Studio Owners see their studio, Advisors their own, Admins and Sale Admins everything.
* Email templates: Vorwerk Earning -> Notifications sets, per event, whether an email is sent, to which addresses, and its subject and message (placeholders, test email). Included in config Import / Export.
* New role Sale Admin: read-only access to every studio in wp-admin and the portal, plus CSV export of enrollments, sales, rewards, users and the audit log.

= 2.5.1 =
* Fix: plugin failed to load on PHP 7.4 (union return type).

= 2.5.0 =
* Runs on PHP 7.4+ and WordPress 5.8+ (Vietnamese translation also loads on WordPress before 6.5).
* Import / Export screen: move programs, reward rules and settings between sites as JSON.
* Updates from GitHub Releases.

= 2.4.0 =
* February 2027 program and one-program-at-a-time enrollment.

= 2.3.0 =
* Reward delivery tracking and Welcome Package cutoff.
