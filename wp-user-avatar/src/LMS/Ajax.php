<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\LMS\Admin\CoursesPage;
use ProfilePress\Core\LMS\Downloads\Downloads;

use ProfilePress\Core\Membership\Models\Plan\PlanEntity;
use ProfilePress\Core\Membership\Models\Plan\PlanFactory;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;

if ( ! defined('ABSPATH')) {
    exit;
}

class Ajax
{
    const ADMIN_NONCE = 'ppress-lms-builder';
    const FRONTEND_NONCE = 'ppress-lms-frontend';

    public function __construct()
    {
        $admin_actions = [
            'save_course',
            'save_curriculum',
            'add_lesson',
            'get_lesson',
            'save_lesson',
            'delete_lesson',
            'duplicate_lesson',
            'create_plan',
            'enroll_student',
            'unenroll_student',
        ];

        foreach ($admin_actions as $action) {
            add_action('wp_ajax_ppress_lms_' . $action, [$this, $action]);
        }

        add_action('wp_ajax_ppress_lms_complete_lesson', [$this, 'complete_lesson']);
    }

    /**
     * @return Course
     */
    /**
     * @param bool $edits_content false for actions that don't change the course itself, e.g. enrolling students.
     */
    private function verify_admin_request($course_id = null, $edits_content = true)
    {
        check_ajax_referer(self::ADMIN_NONCE, 'nonce');

        $course_id = is_null($course_id) ? absint($_POST['course_id'] ?? 0) : absint($course_id);

        $course = new Course($course_id);

        if ( ! $course->exists()) {
            wp_send_json_error(['message' => esc_html__('Course not found.', 'wp-user-avatar')], 404);
        }

        if ( ! current_user_can('edit_post', $course->get_id())) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to edit this course.', 'wp-user-avatar')], 403);
        }

        if ($edits_content) self::check_can_edit_content($course);

        return $course;
    }

    /**
     * Lets modules hold back changes to a course, e.g. edits that must go through review.
     */
    public static function check_can_edit_content(Course $course)
    {
        $allowed = apply_filters('ppress_lms_can_edit_course_content', true, $course, get_current_user_id());

        if (is_wp_error($allowed)) {
            wp_send_json_error(['message' => $allowed->get_error_message()], 403);
        }

        if ( ! $allowed) {
            wp_send_json_error(['message' => esc_html__('You can’t change this course right now.', 'wp-user-avatar')], 403);
        }
    }

    /**
     * @return Lesson
     */
    private function verify_lesson_request(Course $course)
    {
        $lesson = new Lesson(absint($_POST['lesson_id'] ?? 0));

        if ( ! $lesson->exists() || $lesson->get_course_id() != $course->get_id()) {
            wp_send_json_error(['message' => esc_html__('Lesson not found.', 'wp-user-avatar')], 404);
        }

        if ( ! current_user_can('edit_post', $lesson->get_id())) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to edit this lesson.', 'wp-user-avatar')], 403);
        }

        return $lesson;
    }

    public static function lesson_to_array(Lesson $lesson, $with_content = false)
    {
        $data = [
            'id'         => $lesson->get_id(),
            // raw title: get_the_title() texturizes, which would write HTML entities back on save.
            'title'      => $lesson->post->post_title,
            'status'     => $lesson->post->post_status,
            'type'       => $lesson->get_type(),
            'duration'   => $lesson->get_duration(),
            'preview'    => $lesson->is_preview(),
            'drip_days'  => $lesson->get_drip_days(),
            'url'        => $lesson->get_permalink(),
            'edit_url'   => get_edit_post_link($lesson->get_id(), 'raw'),
            'video'      => $lesson->get_video_url(),
            'q_count'    => $lesson->is_quiz() ? count($lesson->get_quiz()['questions']) : 0,
            // uses a lesson or question type whose module is turned off; closed to students until it's back.
            'unavailable' => $lesson->is_unavailable(),
        ];

        if ($with_content) {
            $data['content']     = $lesson->post->post_content;
            $data['attachments'] = $lesson->get_attachments();
            $data['quiz']        = $lesson->get_quiz();
            // settings added to the lesson editor by LMS modules, keyed by field name.
            $data['extra'] = (object)apply_filters('ppress_lms_lesson_builder_data', [], $lesson);
        }

        return $data;
    }

    /**
     * The status a course gets when the current user saves it with the requested status.
     *
     * Instructors submit courses for review ("pending"); a site manager publishes them. Edits to a course that's
     * already published keep it published. Only users who can edit private courses can make one private, or the
     * course would lock its own instructor out.
     *
     * @return string|false false to leave the status unchanged.
     */
    public static function course_status_for_save(Course $course, $requested)
    {
        $post_type = get_post_type_object(PostTypes::COURSE);

        switch ($requested) {
            case 'publish':
                $status = $course->post->post_status == 'publish' || current_user_can('publish_post', $course->get_id()) ? 'publish' : 'pending';
                break;
            case 'draft':
                $status = 'draft';
                break;
            case 'private':
                $status = current_user_can($post_type->cap->edit_private_posts) ? 'private' : false;
                break;
            default:
                $status = false;
        }

        return apply_filters('ppress_lms_course_status_for_save', $status, $course, $requested);
    }

    public function save_course()
    {
        $course = $this->verify_admin_request();

        $data = wp_unslash($_POST);

        // read before saving: the status can change below.
        $was_live_and_paid = $course->post->post_status == 'publish' && $course->get_access_type() == Course::ACCESS_PAID;

        $title = sanitize_text_field($data['title'] ?? '');

        $postarr = [
            'ID'           => $course->get_id(),
            'post_title'   => $title !== '' ? $title : esc_html__('Untitled course', 'wp-user-avatar'),
            // kses is applied by wp_insert_post() for users without the unfiltered_html capability.
            'post_content' => (string)($data['description'] ?? ''),
            'post_excerpt' => sanitize_textarea_field($data['excerpt'] ?? ''),
            'post_name'    => sanitize_title($data['slug'] ?? ''),
        ];

        $new_status = self::course_status_for_save($course, sanitize_key($data['status'] ?? ''));

        if ($new_status) $postarr['post_status'] = $new_status;

        $result = wp_update_post(wp_slash($postarr), true);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        $thumbnail_id = absint($data['thumbnail_id'] ?? 0);
        if ($thumbnail_id > 0) {
            // instructors only see their own media, so they may only use their own images.
            if (current_user_can(PostTypes::manage_capability()) || Downloads::can_use_attachment(get_current_user_id(), $thumbnail_id)) {
                set_post_thumbnail($course->get_id(), $thumbnail_id);
            }
        } else {
            delete_post_thumbnail($course->get_id());
        }

        update_post_meta($course->get_id(), Course::META_SUBTITLE, wp_slash(sanitize_text_field($data['subtitle'] ?? '')));
        update_post_meta($course->get_id(), Course::META_INTRO_VIDEO, esc_url_raw($data['intro_video'] ?? ''));

        $level = sanitize_key($data['level'] ?? '');
        update_post_meta($course->get_id(), Course::META_LEVEL, array_key_exists($level, Course::levels()) ? $level : '');

        $outcomes = array_filter(array_map('sanitize_text_field', explode("\n", (string)($data['outcomes'] ?? ''))));
        update_post_meta($course->get_id(), Course::META_WHAT_YOU_LEARN, wp_slash(array_values($outcomes)));

        $access = sanitize_key($data['access'] ?? '');
        if ( ! in_array($access, [Course::ACCESS_FREE, Course::ACCESS_REGISTERED, Course::ACCESS_PAID], true)) {
            $access = Course::ACCESS_PAID;
        }

        // making a live paid course free would give away what its plans sell (and anything an add-on gives on
        // completion), so like the plans it's a site manager's decision.
        if ($was_live_and_paid && ! current_user_can(PostTypes::manage_capability())) {
            $access = Course::ACCESS_PAID;
        }

        // students who joined while the course was free would otherwise be locked out of a course they've started.
        $kept_students = 0;
        if ($access == Course::ACCESS_PAID && $course->get_access_type() != Course::ACCESS_PAID) {
            $kept_students = Repository::keep_free_enrollments($course->get_id());
        }

        update_post_meta($course->get_id(), Course::META_ACCESS, $access);

        // plans decide who is enrolled when they buy, so only site managers can change them.
        if (current_user_can(PostTypes::manage_capability())) {
            $plans = array_values(array_filter(array_map('absint', (array)($data['plans'] ?? []))));
            update_post_meta($course->get_id(), Course::META_PLANS, $plans);
        }

        update_post_meta($course->get_id(), Course::META_SEQUENTIAL, ($data['sequential'] ?? '') == 'yes' ? 'yes' : 'no');

        $categories = array_values(array_filter(array_map('absint', (array)($data['categories'] ?? []))));
        wp_set_object_terms($course->get_id(), $categories, PostTypes::COURSE_CATEGORY);

        do_action('ppress_lms_course_saved', $course->get_id(), $data);

        clean_post_cache($course->get_id());

        $course = new Course($course->get_id());

        $message = $new_status == 'pending'
            ? esc_html__('Course submitted for review. You’ll get an email when it’s published.', 'wp-user-avatar')
            : esc_html__('Course saved.', 'wp-user-avatar');

        if ($kept_students > 0) {
            $message .= ' ' . esc_html(sprintf(
                    _n(
                        '%s student who joined while the course was free keeps access. Remove them on the Students tab if needed.',
                        '%s students who joined while the course was free keep access. Remove them on the Students tab if needed.',
                        $kept_students,
                        'wp-user-avatar'
                    ),
                    number_format_i18n($kept_students)
                ));
        }

        wp_send_json_success(apply_filters('ppress_lms_course_saved_response', [
            'status'           => $course->post->post_status,
            'slug'             => $course->post->post_name,
            'permalink'        => $course->get_permalink(),
            'plan_subscribers' => (object)CoursesPage::plan_subscriber_counts($course),
            'message'          => $message
        ], $course, $data));
    }

    public function save_curriculum()
    {
        $course = $this->verify_admin_request();

        $sections = json_decode(wp_unslash($_POST['curriculum'] ?? '[]'), true);

        if ( ! is_array($sections)) {
            wp_send_json_error(['message' => esc_html__('Invalid curriculum.', 'wp-user-avatar')]);
        }

        // only allow lessons that belong to this course.
        $valid_ids = array_map('intval', wp_list_pluck(Course::get_all_lesson_posts($course->get_id()), 'ID'));

        foreach ($sections as $index => $section) {
            $sections[$index]['lessons'] = array_values(array_intersect(array_map('intval', (array)($section['lessons'] ?? [])), $valid_ids));
        }

        $course->save_curriculum($sections);

        wp_send_json_success(['curriculum' => $course->get_curriculum()]);
    }

    public function add_lesson()
    {
        $course = $this->verify_admin_request();

        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        $type  = sanitize_key($_POST['type'] ?? Lesson::TYPE_TEXT);

        if ( ! array_key_exists($type, Lesson::types())) $type = Lesson::TYPE_TEXT;

        if ($title === '') {
            $title = $type == Lesson::TYPE_QUIZ ? esc_html__('Untitled quiz', 'wp-user-avatar') : esc_html__('Untitled lesson', 'wp-user-avatar');
        }

        $lesson_id = wp_insert_post(wp_slash([
            'post_type'      => PostTypes::LESSON,
            'post_title'     => $title,
            'post_status'    => 'publish',
            'post_parent'    => $course->get_id(),
            'post_author'    => get_current_user_id(),
            'comment_status' => 'closed',
        ]), true);

        if (is_wp_error($lesson_id)) {
            wp_send_json_error(['message' => $lesson_id->get_error_message()]);
        }

        update_post_meta($lesson_id, Lesson::META_TYPE, $type);

        if ($type == Lesson::TYPE_QUIZ) {
            update_post_meta($lesson_id, Lesson::META_QUIZ, Lesson::default_quiz());
        }

        // add to the requested section of the curriculum.
        $section_id = sanitize_key($_POST['section_id'] ?? '');
        $curriculum = $course->get_curriculum();
        $added      = false;

        foreach ($curriculum as $index => $section) {
            if ($section['id'] == $section_id) {
                $curriculum[$index]['lessons'][] = $lesson_id;
                $added                           = true;
                break;
            }
        }

        if ( ! $added) {
            if (empty($curriculum)) {
                $curriculum[] = ['id' => Course::generate_section_id(), 'title' => esc_html__('Section 1', 'wp-user-avatar'), 'lessons' => []];
            }
            $curriculum[count($curriculum) - 1]['lessons'][] = $lesson_id;
        }

        $course->save_curriculum($curriculum);

        wp_send_json_success([
            'lesson'     => self::lesson_to_array(new Lesson($lesson_id), true),
            'curriculum' => $course->get_curriculum()
        ]);
    }

    public function get_lesson()
    {
        $course = $this->verify_admin_request(null, false);
        $lesson = $this->verify_lesson_request($course);

        wp_send_json_success(['lesson' => self::lesson_to_array($lesson, true)]);
    }

    public function save_lesson()
    {
        $course = $this->verify_admin_request();
        $lesson = $this->verify_lesson_request($course);

        $data = wp_unslash($_POST);

        $title = sanitize_text_field($data['title'] ?? '');

        $postarr = [
            'ID'           => $lesson->get_id(),
            'post_title'   => $title !== '' ? $title : $lesson->post->post_title,
            'post_content' => (string)($data['content'] ?? ''),
        ];

        $status = sanitize_key($data['status'] ?? '');
        if (in_array($status, ['publish', 'draft'], true)) {
            $postarr['post_status'] = $status;
        }

        $result = wp_update_post(wp_slash($postarr), true);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        $type = sanitize_key($data['type'] ?? '');
        if ( ! array_key_exists($type, Lesson::types())) $type = Lesson::TYPE_TEXT;

        // a type whose module is turned off (the builder shows it as text) is kept, so it's back when the module is.
        $stored = (string)get_post_meta($lesson->get_id(), Lesson::META_TYPE, true);
        if ($stored !== '' && ! array_key_exists($stored, Lesson::types())) $type = $stored;

        update_post_meta($lesson->get_id(), Lesson::META_TYPE, $type);
        update_post_meta($lesson->get_id(), Lesson::META_VIDEO, esc_url_raw(trim($data['video'] ?? '')));
        update_post_meta($lesson->get_id(), Lesson::META_DURATION, absint($data['duration'] ?? 0));
        update_post_meta($lesson->get_id(), Lesson::META_PREVIEW, ($data['preview'] ?? '') == 'yes' ? 'yes' : 'no');
        update_post_meta($lesson->get_id(), Lesson::META_DRIP_DAYS, absint($data['drip_days'] ?? 0));

        $attachments = Downloads::sanitize_attachments(json_decode($data['attachments'] ?? '[]', true), null, $lesson->get_attachments());
        update_post_meta($lesson->get_id(), Lesson::META_ATTACHMENTS, wp_slash($attachments));

        if ($type == Lesson::TYPE_QUIZ) {
            $quiz = json_decode($data['quiz'] ?? '{}', true);
            // update_post_meta() unslashes its value, so slash it to keep backslashes in questions and answers.
            update_post_meta($lesson->get_id(), Lesson::META_QUIZ, wp_slash(Lesson::sanitize_quiz(is_array($quiz) ? $quiz : [])));
        }

        do_action('ppress_lms_lesson_saved', $lesson->get_id(), $data);

        clean_post_cache($lesson->get_id());

        wp_send_json_success([
            'lesson'  => self::lesson_to_array(new Lesson($lesson->get_id()), true),
            'message' => esc_html__('Lesson saved.', 'wp-user-avatar')
        ]);
    }

    public function delete_lesson()
    {
        $course = $this->verify_admin_request();
        $lesson = $this->verify_lesson_request($course);

        if ( ! current_user_can('delete_post', $lesson->get_id())) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to delete this lesson.', 'wp-user-avatar')], 403);
        }

        wp_delete_post($lesson->get_id(), true);

        wp_send_json_success(['curriculum' => (new Course($course->get_id()))->get_curriculum()]);
    }

    public function duplicate_lesson()
    {
        $course = $this->verify_admin_request();
        $lesson = $this->verify_lesson_request($course);

        $new_id = wp_insert_post(wp_slash([
            'post_type'      => PostTypes::LESSON,
            /* translators: %s: lesson title */
            'post_title'     => sprintf(__('%s (copy)', 'wp-user-avatar'), $lesson->post->post_title),
            'post_content'   => $lesson->post->post_content,
            'post_status'    => 'draft',
            'post_parent'    => $course->get_id(),
            'post_author'    => get_current_user_id(),
            'comment_status' => $lesson->post->comment_status,
        ]), true);

        if (is_wp_error($new_id)) {
            wp_send_json_error(['message' => $new_id->get_error_message()]);
        }

        foreach ([Lesson::META_TYPE, Lesson::META_VIDEO, Lesson::META_DURATION, Lesson::META_PREVIEW, Lesson::META_DRIP_DAYS, Lesson::META_ATTACHMENTS, Lesson::META_QUIZ] as $meta_key) {
            $value = get_post_meta($lesson->get_id(), $meta_key, true);
            if ($value !== '') {
                update_post_meta($new_id, $meta_key, wp_slash($value));
            }
        }

        $curriculum = $course->get_curriculum();

        foreach ($curriculum as $index => $section) {
            $position = array_search($lesson->get_id(), $section['lessons'], true);
            if ($position !== false) {
                array_splice($curriculum[$index]['lessons'], $position + 1, 0, [$new_id]);
                break;
            }
        }

        $course->save_curriculum($curriculum);

        wp_send_json_success([
            'lesson'     => self::lesson_to_array(new Lesson($new_id)),
            'curriculum' => $course->get_curriculum()
        ]);
    }

    /**
     * Creates a membership plan from the course builder so selling a course is a one-step affair.
     */
    public function create_plan()
    {
        $course = $this->verify_admin_request();

        if ( ! current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to create plans.', 'wp-user-avatar')], 403);
        }

        $name    = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $price   = ppress_sanitize_amount($_POST['price'] ?? '0');
        $billing = sanitize_text_field($_POST['billing_frequency'] ?? SubscriptionBillingFrequency::ONE_TIME);

        if ( ! array_key_exists($billing, SubscriptionBillingFrequency::get_all())) {
            $billing = SubscriptionBillingFrequency::ONE_TIME;
        }

        if ($name === '') $name = $course->get_title();

        $plan                      = new PlanEntity();
        $plan->name                = $name;
        $plan->description         = $course->get_subtitle();
        $plan->price               = $price;
        $plan->billing_frequency   = $billing;
        $plan->subscription_length = 'renew_indefinitely';
        $plan->total_payments      = 0;

        $plan_id = $plan->save();

        if ( ! $plan_id) {
            wp_send_json_error(['message' => esc_html__('Unable to create the plan. Please try again.', 'wp-user-avatar')]);
        }

        PlanFactory::fromId($plan_id)->activate();

        $plans   = $course->get_plan_ids();
        $plans[] = (int)$plan_id;
        update_post_meta($course->get_id(), Course::META_PLANS, array_values(array_unique($plans)));
        update_post_meta($course->get_id(), Course::META_ACCESS, Course::ACCESS_PAID);

        wp_send_json_success([
            'plan' => self::plan_to_array(PlanFactory::fromId($plan_id))
        ]);
    }

    public static function plan_to_array(PlanEntity $plan)
    {
        return [
            'id'       => (int)$plan->get_id(),
            'name'     => $plan->get_name(),
            'price'    => html_entity_decode(wp_strip_all_tags(ppress_display_amount($plan->get_price()))),
            'billing'  => $plan->is_recurring() ? SubscriptionBillingFrequency::get_label($plan->get_billing_frequency()) : esc_html__('One-time', 'wp-user-avatar'),
            'active'   => $plan->is_active(),
            'edit_url' => $plan->get_edit_plan_url(),
        ];
    }

    public function enroll_student()
    {
        $course = $this->verify_admin_request(null, false);

        $login = sanitize_text_field(wp_unslash($_POST['user'] ?? ''));

        if (current_user_can(PostTypes::manage_capability())) {
            $user = is_email($login) ? get_user_by('email', $login) : get_user_by('login', $login);
            if ( ! $user && is_numeric($login)) $user = get_user_by('id', absint($login));
        } else {
            // instructors enroll by exact email only, so they can't walk through user IDs or usernames to list accounts.
            $user = is_email($login) ? get_user_by('email', $login) : false;
        }

        if ( ! $user) {
            wp_send_json_error(['message' => current_user_can(PostTypes::manage_capability()) ?
                esc_html__('No user found with that username, email or ID.', 'wp-user-avatar') :
                esc_html__('Enter the email address of a registered user.', 'wp-user-avatar')]);
        }

        Repository::enroll($user->ID, $course->get_id(), Repository::SOURCE_MANUAL);

        wp_send_json_success(['message' => esc_html__('Student enrolled.', 'wp-user-avatar')]);
    }

    public function unenroll_student()
    {
        $course = $this->verify_admin_request(null, false);

        $user_id = absint($_POST['user_id'] ?? 0);

        Repository::unenroll($user_id, $course->get_id(), ($_POST['reset_progress'] ?? '') == 'yes');

        wp_send_json_success(['message' => esc_html__('Student removed.', 'wp-user-avatar')]);
    }

    /** ---------------------------------- Frontend ---------------------------------- */

    /**
     * @return Lesson
     */
    private function verify_student_request()
    {
        check_ajax_referer(self::FRONTEND_NONCE, 'nonce');

        $lesson = new Lesson(absint($_POST['lesson_id'] ?? 0));

        if ( ! $lesson->exists()) {
            wp_send_json_error(['message' => esc_html__('Lesson not found.', 'wp-user-avatar')], 404);
        }

        $user_id = get_current_user_id();

        // free previews can be viewed by anyone, but only students with course access record progress.
        if ( ! Access::can_view_lesson($user_id, $lesson) || ! Access::has_course_access($user_id, $lesson->get_course()) || ! Access::lesson_password_ok($user_id, $lesson)) {
            wp_send_json_error(['message' => esc_html__('You do not have access to this lesson.', 'wp-user-avatar')], 403);
        }

        return $lesson;
    }

    public function complete_lesson()
    {
        $lesson  = $this->verify_student_request();
        $user_id = get_current_user_id();
        $course  = $lesson->get_course();

        if ($lesson->is_quiz()) {
            wp_send_json_error(['message' => esc_html__('Submit the quiz to complete this lesson.', 'wp-user-avatar')]);
        }

        if (($_POST['undo'] ?? '') == 'yes') {
            Progress::mark_incomplete($user_id, $lesson);
        } else {
            // lets modules add completion requirements, e.g. watching most of the lesson video.
            $can_complete = apply_filters('ppress_lms_can_complete_lesson', true, $user_id, $lesson);

            if (is_wp_error($can_complete)) {
                wp_send_json_error(['message' => $can_complete->get_error_message()]);
            }

            Progress::mark_complete($user_id, $lesson);
        }

        $next = $course->get_adjacent_lesson($lesson->get_id());

        wp_send_json_success([
            'progress'  => Progress::get_course_progress($user_id, $course),
            'completed' => Progress::is_lesson_completed($user_id, $lesson->get_id(), $course->get_id()),
            'next_url'  => $next ? $next->get_permalink() : '',
        ]);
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
