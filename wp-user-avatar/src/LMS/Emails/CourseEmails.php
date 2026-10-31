<?php

namespace ProfilePress\Core\LMS\Emails;

use ProfilePress\Core\Admin\SettingsPages\EmailSettings\EmailSettingsPage;
use ProfilePress\Core\Base;
use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\AccessRules\AccessRules;
use ProfilePress\Core\LMS\Certificates\Certificates;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PaidStatus;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Repository;
use ProfilePress\Core\ShortcodeParser\MyAccount\MyAccountTag;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Course emails, managed under ProfilePress → Settings → Emails → Courses.
 */
class CourseEmails
{
    const TYPE = 'courses';

    const ENROLLED = 'lms_course_enrolled';
    const LESSON_UNLOCKED = 'lms_lesson_unlocked';
    const COMPLETED = 'lms_course_completed';
    const INACTIVE = 'lms_inactivity_reminder';

    const DRIP_LAST_RUN_OPTION = 'ppress_lms_drip_emails_last_run';
    const INACTIVE_LAST_RUN_OPTION = 'ppress_lms_inactivity_emails_last_run';

    public function __construct()
    {
        add_filter('ppress_email_notifications', [$this, 'register']);
        add_filter('ppress_settings_page_submenus_tabs', [$this, 'menu_tab'], 20);
        add_action('ppress_admin_settings_submenu_page_email_' . self::TYPE, function () {
            EmailSettingsPage::get_instance()->emails_admin_page();
        });
        add_filter('ppress_email_edit_screen_settings', [$this, 'reminder_days_setting'], 10, 2);

        add_action('ppress_lms_user_enrolled', [$this, 'send_enrolled'], 10, 3);
        add_action('ppress_lms_course_completed', [$this, 'send_completed'], 20, 2);

        add_action('ppress_daily_recurring_job', [$this, 'send_lesson_unlocked']);
        add_action('ppress_daily_recurring_job', [$this, 'send_inactivity_reminders']);
    }

    public static function is_enabled($key)
    {
        $default = $key == self::INACTIVE ? '' : 'on';

        return ppress_get_setting($key . '_email_enabled', $default) == 'on';
    }

    public function menu_tab($tabs)
    {
        // place "Courses" right before the "Settings" tab of the Emails page.
        $settings_key = null;

        foreach ($tabs as $index => $tab) {
            if (($tab['parent'] ?? '') == 'email' && ($tab['id'] ?? '') == 'settings') {
                $settings_key = $index;
                break;
            }
        }

        $courses_tab = ['parent' => 'email', 'id' => self::TYPE, 'label' => esc_html__('Courses', 'wp-user-avatar')];

        if (is_null($settings_key)) {
            $tabs[] = $courses_tab;

            return $tabs;
        }

        $settings_tab = $tabs[$settings_key];
        unset($tabs[$settings_key]);
        $tabs[$settings_key] = $courses_tab;
        $tabs[max(array_keys($tabs)) + 1] = $settings_tab;

        return $tabs;
    }

    public static function placeholders($extra = [])
    {
        return array_merge([
            '{{first_name}}'       => esc_html__('First name of the student.', 'wp-user-avatar'),
            '{{last_name}}'        => esc_html__('Last name of the student.', 'wp-user-avatar'),
            '{{display_name}}'     => esc_html__('Display name of the student.', 'wp-user-avatar'),
            '{{email}}'            => esc_html__('Email address of the student.', 'wp-user-avatar'),
            '{{course_title}}'     => esc_html__('Title of the course.', 'wp-user-avatar'),
            '{{course_url}}'       => esc_html__('URL of the course page.', 'wp-user-avatar'),
            '{{resume_url}}'       => esc_html__('URL of the lesson the student should continue from.', 'wp-user-avatar'),
            '{{progress_percent}}' => esc_html__('Percentage of the course the student has completed.', 'wp-user-avatar'),
            '{{my_courses_url}}'   => esc_html__('URL of the "My Courses" page in My Account.', 'wp-user-avatar'),
            '{{site_title}}'       => esc_html__('Name or title of this website.', 'wp-user-avatar'),
        ], $extra);
    }

    private static function button($url_tag, $label)
    {
        return sprintf(
            '<div style="padding: 10px 0 40px 0; text-align: center;"><a style="background: #555555; color: #fff; padding: 12px 30px; text-decoration: none; border-radius: 3px; letter-spacing: 0.3px;" href="%s">%s</a></div>',
            $url_tag, $label
        );
    }

    public function register($notifications)
    {
        $notifications[] = [
            'type'         => self::TYPE,
            'key'          => self::ENROLLED,
            'title'        => esc_html__('Course Enrollment', 'wp-user-avatar'),
            'subject'      => esc_html__('You’re enrolled in {{course_title}}', 'wp-user-avatar'),
            'message'      => '<p>Hi {{first_name}},</p><p>Welcome to <strong>{{course_title}}</strong>! You now have access to the course and can start learning right away.</p>' .
                              self::button('{{resume_url}}', 'Start the course') .
                              '<p>You can always find your courses in <a href="{{my_courses_url}}">My Courses</a>.</p>',
            'description'  => esc_html__('Email sent to students when they are enrolled in a course.', 'wp-user-avatar'),
            'recipient'    => esc_html__('Students', 'wp-user-avatar'),
            'placeholders' => self::placeholders(),
        ];

        $notifications[] = [
            'type'         => self::TYPE,
            'key'          => self::LESSON_UNLOCKED,
            'title'        => esc_html__('Lesson Unlocked', 'wp-user-avatar'),
            'subject'      => esc_html__('New lesson available: {{lesson_title}}', 'wp-user-avatar'),
            'message'      => '<p>Hi {{first_name}},</p><p>A new lesson in <strong>{{course_title}}</strong> is now available: <strong>{{lesson_title}}</strong>.</p>' .
                              self::button('{{lesson_url}}', 'Start the lesson'),
            'description'  => esc_html__('Email sent to students when a drip lesson becomes available.', 'wp-user-avatar'),
            'recipient'    => esc_html__('Students', 'wp-user-avatar'),
            'placeholders' => self::placeholders([
                '{{lesson_title}}' => esc_html__('Title of the unlocked lesson. If several lessons unlock on the same day, they are listed together.', 'wp-user-avatar'),
                '{{lesson_url}}'   => esc_html__('URL of the unlocked lesson.', 'wp-user-avatar'),
            ]),
        ];

        $notifications[] = [
            'type'         => self::TYPE,
            'key'          => self::COMPLETED,
            'title'        => esc_html__('Course Completed', 'wp-user-avatar'),
            'subject'      => esc_html__('Congratulations on completing {{course_title}}!', 'wp-user-avatar'),
            'message'      => '<p>Hi {{first_name}},</p><p>Congratulations! You have completed <strong>{{course_title}}</strong>. Well done on putting in the work.</p>' .
                              self::button('{{certificate_url}}', 'View your certificate') .
                              '<p>Looking for what to learn next? Browse the rest of our courses at <a href="{{courses_url}}">{{courses_url}}</a>.</p>',
            'description'  => esc_html__('Email sent to students when they complete a course.', 'wp-user-avatar'),
            'recipient'    => esc_html__('Students', 'wp-user-avatar'),
            'placeholders' => self::placeholders([
                '{{certificate_url}}' => esc_html__('URL of the certificate of completion. Falls back to the course URL when certificates are disabled.', 'wp-user-avatar'),
                '{{courses_url}}'     => esc_html__('URL of the course catalog.', 'wp-user-avatar'),
            ]),
        ];

        $notifications[] = [
            'type'            => self::TYPE,
            'key'             => self::INACTIVE,
            'title'           => esc_html__('Inactive Student Reminder', 'wp-user-avatar'),
            'subject'         => esc_html__('Pick up where you left off in {{course_title}}', 'wp-user-avatar'),
            'message'         => '<p>Hi {{first_name}},</p><p>It’s been a little while since you last visited <strong>{{course_title}}</strong>. Your lessons are waiting for you — pick up right where you left off.</p><p>Course progress: {{progress_percent}}%</p>' .
                                 self::button('{{resume_url}}', 'Continue learning'),
            'description'     => esc_html__('Email sent to students who haven’t opened an unfinished course for a number of days.', 'wp-user-avatar'),
            'recipient'       => esc_html__('Students', 'wp-user-avatar'),
            'placeholders'    => self::placeholders(),
            'reminder_days'   => '7',
            'enabled_default' => 'off',
        ];

        return $notifications;
    }

    public function reminder_days_setting($settings, $key)
    {
        if ($key == self::INACTIVE) {
            $settings[0][$key . '_reminder_days'] = [
                'type'        => 'number',
                'value'       => '7',
                'label'       => esc_html__('Reminder Days', 'wp-user-avatar'),
                'description' => esc_html__('Number of days without course activity after which the student is reminded. Sent once per period of inactivity.', 'wp-user-avatar'),
            ];
        }

        return $settings;
    }

    /**
     * @param array $extra additional tag => [raw value, is_url]
     *
     * @return array [subject replacements, body replacements]
     */
    private function build_replacements($user_id, Course $course, $extra = [])
    {
        $user     = get_userdata($user_id);
        $progress = Progress::get_course_progress($user_id, $course);
        $resume   = Progress::get_resume_lesson($user_id, $course);

        $values = array_merge([
            '{{first_name}}'       => [$user->first_name ?: $user->display_name, false],
            '{{last_name}}'        => [$user->last_name, false],
            '{{display_name}}'     => [$user->display_name, false],
            '{{email}}'            => [$user->user_email, false],
            '{{course_title}}'     => [$course->get_title(), false],
            '{{course_url}}'       => [$course->get_permalink(), true],
            '{{resume_url}}'       => [$resume ? $resume->get_permalink() : $course->get_permalink(), true],
            '{{progress_percent}}' => [(string)$progress['percent'], false],
            '{{my_courses_url}}'   => [MyAccountTag::get_endpoint_url('ppress-my-courses'), true],
            '{{site_title}}'       => [ppress_site_title(), false],
        ], $extra);

        $values = apply_filters('ppress_lms_email_placeholder_values', $values, $user_id, $course);

        $subject = [];
        $body    = [];

        foreach ($values as $tag => $value) {
            // subjects are plain text; titles come texturized with HTML entities (e.g. &#8217;).
            $subject[$tag] = html_entity_decode(wp_strip_all_tags((string)$value[0]), ENT_QUOTES, get_bloginfo('charset'));
            $body[$tag]    = $value[1] ? esc_url((string)$value[0]) : esc_html((string)$value[0]);
        }

        return [$subject, $body];
    }

    private function send($key, $user_id, Course $course, $extra = [])
    {
        $user = get_userdata($user_id);

        if ( ! $user || ! is_email($user->user_email)) return false;

        // e.g. no emails for activity during a course editor's student preview.
        if ( ! apply_filters('ppress_lms_send_course_email', true, $key, $user_id, $course)) return false;

        $data = wp_list_filter($this->register([]), ['key' => $key]);
        $data = array_shift($data);

        list($subject_values, $body_values) = $this->build_replacements($user_id, $course, $extra);

        $subject = strtr(ppress_get_setting($key . '_email_subject', $data['subject'], true), $subject_values);
        $message = strtr(ppress_get_setting($key . '_email_content', $data['message'], true), $body_values);

        $subject = apply_filters('ppress_' . $key . '_email_subject', $subject, $user_id, $course);
        $message = apply_filters('ppress_' . $key . '_email_content', $message, $user_id, $course);

        return ppress_send_email(apply_filters('ppress_' . $key . '_recipient', $user->user_email, $user_id, $course), $subject, $message);
    }

    public function send_enrolled($user_id, $course_id, $source)
    {
        if ( ! self::is_enabled(self::ENROLLED)) return;

        $course = new Course($course_id);

        // course managers get enrolled when they test lessons; don't email them.
        if ( ! $course->is_published() || Access::can_manage($user_id, $course_id)) return;

        $this->send(self::ENROLLED, $user_id, $course);
    }

    public function send_completed($user_id, $course)
    {
        if ( ! self::is_enabled(self::COMPLETED) || ! $course instanceof Course) return;

        if (Access::can_manage($user_id, $course->get_id())) return;

        $certificate = class_exists(Certificates::class) ? Certificates::get_url($user_id, $course) : '';
        // held during a free trial: the course page explains when it'll be ready.
        if ($certificate && PaidStatus::withheld_reason($user_id, $course)) $certificate = '';
        $catalog     = get_post_type_archive_link(PostTypes::COURSE);

        $this->send(self::COMPLETED, $user_id, $course, [
            '{{certificate_url}}' => [$certificate ?: $course->get_permalink(), true],
            '{{courses_url}}'     => [$catalog ?: home_url('/'), true],
        ]);
    }

    /**
     * Returns the time window since the last run of a daily job and records the new run time.
     *
     * @return int[] [from, to] unix timestamps
     */
    private function claim_window($option)
    {
        $now  = time();
        $last = (int)get_option($option, 0);

        // first run, or the site was offline for a long time: only look back one day to avoid an email burst.
        if ($last < 1 || $now - $last > 7 * DAY_IN_SECONDS) {
            $last = $now - DAY_IN_SECONDS;
        }

        update_option($option, $now, false);

        return [$last, $now];
    }

    private static function mysql_date($timestamp)
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public function send_lesson_unlocked()
    {
        if ( ! self::is_enabled(self::LESSON_UNLOCKED)) return;

        global $wpdb;

        list($from, $to) = $this->claim_window(self::DRIP_LAST_RUN_OPTION);

        $table = Base::lms_enrollments_db_table();

        // enrolled_at between two UTC timestamps; $after is exclusive, $until inclusive.
        $enrolled_between = function ($course_id, $after, $until) use ($wpdb, $table) {
            if ($until <= $after) return [];

            return array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT user_id FROM $table WHERE course_id = %d AND enrolled_at > %s AND enrolled_at <= %s",
                $course_id,
                self::mysql_date($after),
                self::mysql_date($until)
            )));
        };

        $in_window = function ($timestamp) use ($from, $to) {
            return $timestamp > $from && $timestamp <= $to;
        };

        foreach (Course::all('publish') as $course) {

            $unlocked = []; // user ID => Lesson[]

            $start = AccessRules::get_start_timestamp($course);

            // when the course starts in this window, students hear about the first lesson that opened.
            $announce_start = $start > 0 && $in_window($start);

            foreach ($course->get_lessons() as $lesson) {

                if ($lesson->is_preview()) continue;

                $schedule = AccessRules::get_lesson_schedule($lesson, $course);
                $user_ids = [];

                if ($schedule['type'] == 'days') {

                    $offset = $schedule['days'] * DAY_IN_SECONDS;

                    // the lesson unlocks at max(enrolled_at, start date) + days. Students who enrolled after the start
                    // date unlocked it in this window if their enrollment falls in the shifted window...
                    $user_ids = $enrolled_between($course->get_id(), max($from - $offset, $start), $to - $offset);

                    // ...and those who enrolled before it all unlock it at once.
                    if ($start > 0 && $in_window($start + $offset)) {
                        $user_ids = array_merge($user_ids, $enrolled_between($course->get_id(), 0, $start));
                    }

                } elseif ($announce_start) {
                    $announce_start = false;
                    $user_ids       = $enrolled_between($course->get_id(), 0, $start);
                }

                foreach (array_unique($user_ids) as $user_id) {
                    $unlocked[$user_id][] = $lesson;
                }
            }

            foreach ($unlocked as $user_id => $lessons) {

                if ( ! Access::has_course_access($user_id, $course) || Access::can_manage($user_id, $course->get_id())) continue;

                if (AccessRules::is_expired($user_id, $course) || ! empty(AccessRules::get_missing_prerequisites($user_id, $course))) continue;

                /** @var Lesson[] $lessons */
                $titles = array_map(function (Lesson $lesson) {
                    return $lesson->get_title();
                }, $lessons);

                $this->send(self::LESSON_UNLOCKED, $user_id, $course, [
                    '{{lesson_title}}' => [implode(', ', $titles), false],
                    '{{lesson_url}}'   => [$lessons[0]->get_permalink(), true],
                ]);
            }
        }
    }

    public function send_inactivity_reminders()
    {
        if ( ! self::is_enabled(self::INACTIVE)) return;

        global $wpdb;

        list($from, $to) = $this->claim_window(self::INACTIVE_LAST_RUN_OPTION);

        $days = max(1, absint(ppress_get_setting(self::INACTIVE . '_reminder_days', 7, true)));

        $table = Base::lms_enrollments_db_table();

        // students whose last activity crossed the inactivity threshold since the previous run.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, course_id FROM $table WHERE status = %s AND last_activity > %s AND last_activity <= %s",
            Repository::STATUS_ACTIVE,
            self::mysql_date($from - $days * DAY_IN_SECONDS),
            self::mysql_date($to - $days * DAY_IN_SECONDS)
        ));

        foreach ($rows as $row) {

            $course = new Course($row->course_id);

            if ( ! $course->is_published() || ! Access::has_course_access($row->user_id, $course)) continue;

            if (Access::can_manage($row->user_id, $course->get_id())) continue;

            $progress = Progress::get_course_progress($row->user_id, $course);

            if ($progress['total'] > 0 && $progress['completed'] >= $progress['total']) continue;

            $this->send(self::INACTIVE, (int)$row->user_id, $course);
        }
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
