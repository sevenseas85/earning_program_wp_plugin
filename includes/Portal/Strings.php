<?php
namespace Vorwerk\Portal\Portal;

/** Text used by assets/portal.js (and by Alpine expressions in the templates). */
final class Strings
{
    public static function js(): array
    {
        return [
            'please_wait'      => __('Please wait…', 'vorwerk-earning-portal'),
            'continue'         => __('Continue', 'vorwerk-earning-portal'),
            'resend'           => __('Resend code', 'vorwerk-earning-portal'),
            'resend_in'        => __('Resend code in %ss', 'vorwerk-earning-portal'),
            'code_resent'      => __('A new code has been sent.', 'vorwerk-earning-portal'),
            'request_failed'   => __('Request failed (%s)', 'vorwerk-earning-portal'),
            'studio_owner'     => __('Studio Owner', 'vorwerk-earning-portal'),
            'advisor'          => __('Advisor', 'vorwerk-earning-portal'),
            'issued_by_vvn'    => __('issued by Vorwerk Vietnam', 'vorwerk-earning-portal'),
            'earned'           => __('Earned', 'vorwerk-earning-portal'),
            'achieved'         => __('Achieved', 'vorwerk-earning-portal'),
            'to_go'            => __('%s to go · %s day(s) left', 'vorwerk-earning-portal'),
            'window_closed'    => __('Window closed', 'vorwerk-earning-portal'),
            'progress_line'    => __('%s / %s TM7 · enrolled %s · window ends %s', 'vorwerk-earning-portal'),
            'voucher_count'    => __('%s Advisor(s) with a qualifying sale between %s and %s', 'vorwerk-earning-portal'),
            'qualify_days_left' => __('%s day(s) left to qualify', 'vorwerk-earning-portal'),
            'voucher_count_any' => __('%s Advisor(s) with a qualifying sale', 'vorwerk-earning-portal'),
            'window_ends_n'    => __('%s-day window ends', 'vorwerk-earning-portal'),
            'enrolled_again'   => __('%s is enrolled.', 'vorwerk-earning-portal'),
            'st_inactive'      => __('inactive', 'vorwerk-earning-portal'),
            'counting'         => __('Counting: %s', 'vorwerk-earning-portal'),
            'since'            => __('since %s', 'vorwerk-earning-portal'),
            'owner_provides'   => __('You, the Studio Owner, provide the TM7 (Vorwerk price %s excl. VAT, for information).', 'vorwerk-earning-portal'),
            'qualified_one'    => __('Qualified for 1 TM7', 'vorwerk-earning-portal'),
            'no_edit_after_submit' => __('You cannot edit after submitting.', 'vorwerk-earning-portal'),
            'chart_label'      => __('TM7 sold', 'vorwerk-earning-portal'),
            'max_files'        => __('Attach at most 5 files.', 'vorwerk-earning-portal'),
            'max_size'         => __('Each file must be 20 MB or smaller.', 'vorwerk-earning-portal'),
            'enrolled_done'    => __('%s is enrolled. A set-password email has been sent to the Advisor.', 'vorwerk-earning-portal'),
            'sales_saved'      => __('%s TM7 sale(s) saved.', 'vorwerk-earning-portal'),
            'package_pending'  => __('Pending', 'vorwerk-earning-portal'),
            'package_sent'     => __('Sent', 'vorwerk-earning-portal'),
            'package_not_eligible' => __('Not eligible', 'vorwerk-earning-portal'),
            'not_counted'      => __('not counted', 'vorwerk-earning-portal'),
            'vorwerk_admin'    => __('Vorwerk Admin', 'vorwerk-earning-portal'),
            'my_overview'      => __('My Studio Overview', 'vorwerk-earning-portal'),
            'studio_overview'  => __('Studio overview', 'vorwerk-earning-portal'),
            'st_active'        => __('active', 'vorwerk-earning-portal'),
            'st_completed'     => __('completed', 'vorwerk-earning-portal'),
            'st_expired'       => __('expired', 'vorwerk-earning-portal'),
            'st_valid'         => __('valid', 'vorwerk-earning-portal'),
            'st_voided'        => __('voided', 'vorwerk-earning-portal'),
            'st_pending'       => __('pending', 'vorwerk-earning-portal'),
            'st_sent'          => __('sent', 'vorwerk-earning-portal'),
            'st_not_eligible'  => __('not eligible', 'vorwerk-earning-portal'),
            'st_not_enrolled'  => __('not enrolled', 'vorwerk-earning-portal'),
            'st_in_progress'   => __('in progress', 'vorwerk-earning-portal'),
        ];
    }
}
