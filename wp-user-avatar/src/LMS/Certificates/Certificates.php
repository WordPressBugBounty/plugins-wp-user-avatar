<?php

namespace ProfilePress\Core\LMS\Certificates;

use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\PaidStatus;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\LMS\Settings;
use ProfilePress\Core\LMS\UserMeta;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Certificates of completion.
 *
 * Each completed course gets a unique, unguessable certificate code stored in user meta. The certificate is a printable
 * page at ?ppress_certificate={code} that doubles as a public verification page, so students can share the link.
 */
class Certificates
{
    const META_COURSE_ENABLED = '_ppress_course_certificate';

    const USER_META_PREFIX = '_ppress_lms_certificate_';

    const QUERY_VAR = 'ppress_certificate';

    /** @var array site ID|code => find_by_code() result, for this request. */
    private static $found = [];

    public function __construct()
    {
        add_action('ppress_lms_course_completed', [$this, 'issue_on_completion'], 10, 2);
        add_action('ppress_lms_user_unenrolled', [$this, 'revoke'], 10, 2);
        add_action('template_redirect', [$this, 'render_certificate'], 1);
        // the verification link is for employers and others without an account.
        add_filter('ppress_global_site_access_allowed', function ($allowed) {
            return $allowed || ( ! empty($_GET[self::QUERY_VAR]) && self::find_by_code($_GET[self::QUERY_VAR]));
        });

        add_filter('ppress_lms_course_cta', [$this, 'course_cta_link'], 10, 3);
        add_action('ppress_lms_enroll_card_notes', [$this, 'withheld_note'], 30, 3);
        add_action('ppress_lms_course_card_after_progress', [$this, 'course_card_link'], 10, 2);

        add_action('ppress_lms_builder_learning_experience', [$this, 'builder_setting']);
        add_action('ppress_lms_course_saved', [$this, 'save_builder_setting'], 10, 2);
        add_action('ppress_lms_builder_student_row_actions', [$this, 'builder_student_link'], 10, 3);

        add_filter('ppress_settings_page_args', [$this, 'settings'], 20);
    }

    public static function is_globally_enabled()
    {
        return ppress_settings_by_key('lms_certificates', 'yes', true) == 'yes';
    }

    public static function is_enabled_for_course(Course $course)
    {
        return self::is_globally_enabled() && get_post_meta($course->get_id(), self::META_COURSE_ENABLED, true) != 'no';
    }

    /**
     * @return string|false the certificate code, or false if the student hasn't earned one.
     */
    public static function get_code($user_id, Course $course)
    {
        if ( ! $user_id || ! self::is_enabled_for_course($course)) return false;

        $code = UserMeta::get($user_id, self::USER_META_PREFIX . $course->get_id(), true);

        if ( ! empty($code)) return $code;

        // completions recorded before certificates were enabled get their code on first request.
        $enrollment = Repository::get_enrollment($user_id, $course->get_id());

        if ( ! $enrollment || $enrollment->status != Repository::STATUS_COMPLETED) return false;

        return self::issue($user_id, $course);
    }

    public static function issue($user_id, Course $course)
    {
        $code = strtolower(wp_generate_password(20, false));

        UserMeta::update($user_id, self::USER_META_PREFIX . $course->get_id(), $code);
        self::$found = [];

        do_action('ppress_lms_certificate_issued', $user_id, $course, $code);

        return $code;
    }

    public static function get_url($user_id, Course $course)
    {
        $code = self::get_code($user_id, $course);

        return $code ? add_query_arg(self::QUERY_VAR, $code, home_url('/')) : '';
    }

    /**
     * @return array|false ['user_id' => int, 'course_id' => int]
     */
    public static function find_by_code($code)
    {
        global $wpdb;

        $code = sanitize_key($code);

        if (strlen($code) < 20) return false;

        // the site-access check and the certificate page both look the code up on the same request.
        $cache_key = get_current_blog_id() . '|' . $code;

        if (array_key_exists($cache_key, self::$found)) return self::$found[$cache_key];

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT user_id, meta_key FROM $wpdb->usermeta WHERE meta_value = %s AND meta_key LIKE %s LIMIT 1",
            $code,
            $wpdb->esc_like(UserMeta::key(self::USER_META_PREFIX)) . '%'
        ));

        return self::$found[$cache_key] = ! $row ? false : [
            'user_id'   => (int)$row->user_id,
            'course_id' => absint(substr($row->meta_key, strlen(UserMeta::key(self::USER_META_PREFIX))))
        ];
    }

    public function issue_on_completion($user_id, $course)
    {
        if ($course instanceof Course && self::is_enabled_for_course($course)) {
            self::get_code($user_id, $course);
        }
    }

    /**
     * Removing a student from a course withdraws their certificate.
     */
    public function revoke($user_id, $course_id)
    {
        UserMeta::delete($user_id, self::USER_META_PREFIX . $course_id);
        self::$found = [];
    }

    public static function placeholders($user_id, Course $course, $completed_at)
    {
        $user       = get_userdata($user_id);
        $instructor = $course->get_instructor();

        return apply_filters('ppress_lms_certificate_placeholders', [
            '{student_name}'    => $user ? (trim($user->first_name . ' ' . $user->last_name) ?: $user->display_name) : '',
            '{course_title}'    => $course->get_title(),
            '{completion_date}' => wp_date(get_option('date_format'), $completed_at),
            '{instructor_name}' => $instructor ? $instructor->display_name : '',
            '{site_name}'       => ppress_site_title(),
        ], $user_id, $course);
    }

    public function render_certificate()
    {
        if (empty($_GET[self::QUERY_VAR])) return;

        $found = self::find_by_code($_GET[self::QUERY_VAR]);

        $course     = $found ? new Course($found['course_id']) : null;
        $enrollment = $found ? Repository::get_enrollment($found['user_id'], $found['course_id']) : null;

        // only verifies while the student is still enrolled and has completed the course.
        if ( ! $found || ! $course->exists() || ! self::is_enabled_for_course($course) || ! $enrollment || empty($enrollment->completed_at)) {
            status_header(404);
            nocache_headers();
            wp_die(esc_html__('This certificate could not be found.', 'wp-user-avatar'), esc_html__('Certificate not found', 'wp-user-avatar'), ['response' => 404]);
        }

        $withheld = PaidStatus::withheld_reason($found['user_id'], $course);

        // waiting on a payment, or withdrawn after a refund: only the student is told why.
        if ($withheld) {
            nocache_headers();

            if (get_current_user_id() != $found['user_id']) {
                status_header(404);
                wp_die(esc_html__('This certificate could not be found.', 'wp-user-avatar'), esc_html__('Certificate not found', 'wp-user-avatar'), ['response' => 404]);
            }

            wp_die(
                esc_html(self::withheld_message($withheld)),
                esc_html__('Certificate not available', 'wp-user-avatar'),
                ['response' => 403, 'link_url' => esc_url($course->get_permalink()), 'link_text' => esc_html__('Back to course', 'wp-user-avatar')]
            );
        }

        $completed_at = strtotime($enrollment->completed_at . ' UTC');

        $template = apply_filters('ppress_lms_certificate_template', dirname(__FILE__) . '/templates/certificate.php');

        $placeholders = self::placeholders($found['user_id'], $course, $completed_at);
        $code         = sanitize_key($_GET[self::QUERY_VAR]);
        $is_owner     = get_current_user_id() == $found['user_id'];
        $settings     = self::template_settings();

        nocache_headers();
        // the verification page should not be indexed, but can be shared.
        header('X-Robots-Tag: noindex', true);

        include $template;
        exit;
    }

    public static function template_settings()
    {
        return [
            'heading'   => ppress_settings_by_key('lms_certificate_heading', __('Certificate of Completion', 'wp-user-avatar'), true),
            'body'      => ppress_settings_by_key('lms_certificate_body', self::default_body(), true),
            'signature' => ppress_settings_by_key('lms_certificate_signature', '', true),
            'signer'    => ppress_settings_by_key('lms_certificate_signer_title', '', true),
            'logo'      => ppress_settings_by_key('lms_certificate_logo', '', true),
            'accent'    => Settings::accent_color(),
        ];
    }

    public static function default_body()
    {
        return __('has successfully completed the course {course_title} on {completion_date}.', 'wp-user-avatar');
    }

    /**
     * @param string $reason one of the PaidStatus reasons.
     */
    public static function withheld_message($reason)
    {
        switch ($reason) {
            case PaidStatus::TRIAL:
                return __('Your certificate will be ready once your free trial ends and your first payment goes through.', 'wp-user-avatar');
            case PaidStatus::REFUNDED:
                return __('This certificate isn’t available because the payment for this course was refunded.', 'wp-user-avatar');
            default:
                return __('This certificate isn’t available because the course hasn’t been paid for.', 'wp-user-avatar');
        }
    }

    /** ---------------------------------- Links ---------------------------------- */

    public function withheld_note($course, $user_id, $cta)
    {
        if (($cta['state'] ?? '') != 'completed' || ! self::is_enabled_for_course($course)) return;

        $reason = PaidStatus::withheld_reason($user_id, $course);

        if ( ! $reason) return;

        echo '<ul class="ppress-lms-enroll-notes"><li>' . Frontend::icon('award', 16) . '<span>' . esc_html(self::withheld_message($reason)) . '</span></li></ul>';
    }

    public function course_cta_link($cta, $user_id, $course)
    {
        if ($cta['state'] == 'completed' && $course instanceof Course && ! PaidStatus::withheld_reason($user_id, $course)) {
            $url = self::get_url($user_id, $course);
            if ($url) {
                array_unshift($cta['secondary'], ['label' => __('View your certificate', 'wp-user-avatar'), 'url' => $url]);
            }
        }

        return $cta;
    }

    public function course_card_link($course, $user_id)
    {
        $progress = Progress::get_course_progress($user_id, $course);

        if ($progress['total'] < 1 || $progress['completed'] < $progress['total'] || PaidStatus::withheld_reason($user_id, $course)) return;

        $url = self::get_url($user_id, $course);

        if ($url) {
            printf(
                '<a class="ppress-lms-link-arrow ppress-lms-certificate-link" href="%s" target="_blank">%s%s</a>',
                esc_url($url), Frontend::icon('award', 16), esc_html__('View certificate', 'wp-user-avatar')
            );
        }
    }

    /** ---------------------------------- Builder ---------------------------------- */

    public function builder_setting($course)
    {
        if ( ! self::is_globally_enabled()) return;
        ?>
        <label class="plb-toggle">
            <input type="checkbox" name="certificate" value="yes" <?php checked(get_post_meta($course->get_id(), self::META_COURSE_ENABLED, true) != 'no'); ?>>
            <span class="plb-toggle-ui"></span>
            <span>
                <strong><?php esc_html_e('Award a certificate of completion', 'wp-user-avatar'); ?></strong>
                <span class="description"><?php
                    if (current_user_can('manage_options')) {
                        printf(
                            esc_html__('Students get a shareable certificate when they finish every lesson. %sCustomize the certificate%s', 'wp-user-avatar'),
                            '<a href="' . esc_url(PPRESS_SETTINGS_SETTING_GENERAL_PAGE . '#ppress_lms_settings') . '" target="_blank">', '</a>'
                        );
                    } else {
                        esc_html_e('Students get a shareable certificate when they finish every lesson.', 'wp-user-avatar');
                    }
                    ?></span>
            </span>
        </label>
        <?php
    }

    public function save_builder_setting($course_id, $data)
    {
        if ( ! self::is_globally_enabled()) return;

        update_post_meta($course_id, self::META_COURSE_ENABLED, ($data['certificate'] ?? '') == 'yes' ? 'yes' : 'no');
    }

    public function builder_student_link($user_id, $course, $enrollment)
    {
        if ( ! $enrollment || $enrollment->status != Repository::STATUS_COMPLETED) return;

        $url = self::get_url($user_id, $course);

        if ( ! $url) return;

        $reason = PaidStatus::withheld_reason($user_id, $course);

        if ($reason) {
            $labels = [
                PaidStatus::TRIAL    => __('Certificate held: free trial', 'wp-user-avatar'),
                PaidStatus::REFUNDED => __('Certificate withdrawn: refunded', 'wp-user-avatar'),
                PaidStatus::UNPAID   => __('Certificate withdrawn: trial ended unpaid', 'wp-user-avatar'),
            ];
            printf('<span class="plb-certificate-link plb-muted">%s</span> ', esc_html($labels[$reason] ?? $labels[PaidStatus::UNPAID]));

            return;
        }

        printf('<a href="%s" target="_blank" class="plb-certificate-link">%s</a> ', esc_url($url), esc_html__('Certificate', 'wp-user-avatar'));
    }

    /** ---------------------------------- Settings ---------------------------------- */

    public function settings($args)
    {
        if ( ! isset($args['ppress_lms_settings'])) return $args;

        $args['ppress_lms_settings'] += [
            'lms_certificates_header'      => [
                'type'  => 'subheading',
                'label' => esc_html__('Certificates', 'wp-user-avatar'),
            ],
            'lms_certificates'             => [
                'type'           => 'checkbox',
                'label'          => esc_html__('Certificates of Completion', 'wp-user-avatar'),
                'checkbox_label' => esc_html__('Enable', 'wp-user-avatar'),
                'value'          => 'yes',
                'default_value'  => 'yes',
                'description'    => esc_html__('Award students a printable, shareable certificate when they complete a course. Can be turned off per course in the course builder.', 'wp-user-avatar'),
            ],
            'lms_rewards_need_payment'     => [
                'type'           => 'checkbox',
                'label'          => esc_html__('Paying Students Only', 'wp-user-avatar'),
                'checkbox_label' => esc_html__('Enable', 'wp-user-avatar'),
                'value'          => 'yes',
                'default_value'  => 'yes',
                'description'    => esc_html__('For paid courses, hold a student’s certificate (and content protected for students who completed the course) while they’re on a free trial, and withdraw it if their payment is refunded or the trial ends without a payment. Students you enroll by hand always get theirs.', 'wp-user-avatar'),
            ],
            'lms_certificate_heading'      => [
                'type'  => 'text',
                'value' => __('Certificate of Completion', 'wp-user-avatar'),
                'label' => esc_html__('Certificate Heading', 'wp-user-avatar'),
            ],
            'lms_certificate_body'         => [
                'type'        => 'textarea',
                'value'       => self::default_body(),
                'label'       => esc_html__('Certificate Text', 'wp-user-avatar'),
                'description' => sprintf(
                    esc_html__('Shown below the student name. Available placeholders: %s', 'wp-user-avatar'),
                    '<code>{student_name}</code> <code>{course_title}</code> <code>{completion_date}</code> <code>{instructor_name}</code> <code>{site_name}</code>'
                ),
            ],
            'lms_certificate_signature'    => [
                'type'        => 'text',
                'label'       => esc_html__('Signed By', 'wp-user-avatar'),
                'description' => esc_html__('Name shown on the signature line, e.g. the instructor or your company. Leave empty to hide the signature.', 'wp-user-avatar'),
            ],
            'lms_certificate_signer_title' => [
                'type'        => 'text',
                'label'       => esc_html__('Signer Title', 'wp-user-avatar'),
                'description' => esc_html__('Shown under the signature, e.g. "Lead Instructor".', 'wp-user-avatar'),
            ],
            'lms_certificate_logo'         => [
                'type'        => 'text',
                'label'       => esc_html__('Logo URL', 'wp-user-avatar'),
                'description' => esc_html__('Optional logo displayed at the top of the certificate. Defaults to your site icon.', 'wp-user-avatar'),
            ],
        ];

        return $args;
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
