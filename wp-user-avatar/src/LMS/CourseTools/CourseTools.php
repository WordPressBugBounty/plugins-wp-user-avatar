<?php

namespace ProfilePress\Core\LMS\CourseTools;

use ProfilePress\Core\LMS\Ajax;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Time savers for course creators:
 *
 * - Duplicate a course with its lessons and settings.
 * - Export a course to a JSON file and import it on this or another site.
 * - Preview a course as a student (see StudentPreview).
 * - Bulk-add lessons and sections to the curriculum from a list of titles.
 */
class CourseTools
{
    const ACTION_VAR = 'ppress_lms_tool';

    public function __construct()
    {
        StudentPreview::get_instance();

        add_action('admin_init', [$this, 'handle_actions']);

        add_filter('ppress_lms_course_row_actions', [$this, 'row_actions'], 10, 2);
        add_action('ppress_lms_courses_list_header_actions', [$this, 'import_button']);
        add_action('ppress_lms_courses_list_before_table', [$this, 'import_form']);

        add_action('ppress_lms_builder_topbar_actions', [$this, 'builder_actions']);
        add_action('ppress_lms_builder_notices', [$this, 'builder_notices']);

        add_action('wp_ajax_ppress_lms_bulk_add_lessons', [$this, 'bulk_add_lessons']);
    }

    private static function action_url($action, $course_id = 0)
    {
        $args = [self::ACTION_VAR => $action];

        if ($course_id) $args['course'] = $course_id;

        return wp_nonce_url(add_query_arg($args, PPRESS_LMS_COURSES_SETTINGS_PAGE), self::ACTION_VAR . '_' . $action . '_' . $course_id);
    }

    public static function duplicate_url(Course $course)
    {
        return self::action_url('duplicate', $course->get_id());
    }

    public static function export_url(Course $course)
    {
        return self::action_url('export', $course->get_id());
    }

    private static function can_create_courses()
    {
        return current_user_can(get_post_type_object(PostTypes::COURSE)->cap->create_posts);
    }

    public function handle_actions()
    {
        $action = sanitize_key(ppressGET_var(self::ACTION_VAR, ppressPOST_var(self::ACTION_VAR, '')));

        if ( ! in_array($action, ['duplicate', 'export', 'import'], true)) return;

        if ($action == 'import') {
            $this->import();

            return;
        }

        $course = new Course(absint(ppressGET_var('course')));

        check_admin_referer(self::ACTION_VAR . '_' . $action . '_' . $course->get_id());

        if ( ! $course->exists() || ! current_user_can('edit_post', $course->get_id())) {
            wp_die(esc_html__('You are not allowed to do this.', 'wp-user-avatar'), '', ['response' => 403]);
        }

        if ($action == 'export') {
            $this->export($course);
        }

        if ( ! self::can_create_courses()) {
            wp_die(esc_html__('You are not allowed to create courses.', 'wp-user-avatar'), '', ['response' => 403]);
        }

        $copy = CourseExporter::duplicate($course);

        if (is_wp_error($copy)) {
            wp_die(esc_html($copy->get_error_message()));
        }

        wp_safe_redirect(add_query_arg('ppress_lms_notice', 'duplicated', $copy->get_builder_url()));
        exit;
    }

    private function export(Course $course)
    {
        $filename = sanitize_file_name(($course->post->post_name ?: 'course-' . $course->get_id()) . '-' . gmdate('Y-m-d') . '.json');

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');

        echo wp_json_encode(CourseExporter::export($course), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function import()
    {
        check_admin_referer(self::ACTION_VAR . '_import_0');

        if ( ! self::can_create_courses()) {
            wp_die(esc_html__('You are not allowed to create courses.', 'wp-user-avatar'), '', ['response' => 403]);
        }

        $back = PPRESS_LMS_COURSES_SETTINGS_PAGE;

        $file = $_FILES['course_file'] ?? null;

        if ( ! $file || ! empty($file['error']) || empty($file['tmp_name']) || ! is_uploaded_file($file['tmp_name'])) {
            wp_safe_redirect(add_query_arg('ppress_lms_notice', 'import_no_file', $back));
            exit;
        }

        if ($file['size'] > apply_filters('ppress_lms_import_max_size', 20 * MB_IN_BYTES)) {
            wp_safe_redirect(add_query_arg('ppress_lms_notice', 'import_too_big', $back));
            exit;
        }

        $data = json_decode((string)file_get_contents($file['tmp_name']), true);

        $course = CourseExporter::import($data);

        if (is_wp_error($course)) {
            wp_safe_redirect(add_query_arg('ppress_lms_notice', 'import_invalid', $back));
            exit;
        }

        wp_safe_redirect(add_query_arg('ppress_lms_notice', 'imported', $course->get_builder_url()));
        exit;
    }

    public function row_actions($actions, Course $course)
    {
        if (current_user_can('edit_post', $course->get_id())) {

            if (self::can_create_courses()) {
                $actions['duplicate'] = sprintf('<a href="%s">%s</a>', esc_url(self::duplicate_url($course)), esc_html__('Duplicate', 'wp-user-avatar'));
            }

            $actions['export'] = sprintf('<a href="%s">%s</a>', esc_url(self::export_url($course)), esc_html__('Export', 'wp-user-avatar'));
        }

        return $actions;
    }

    public function import_button()
    {
        if ( ! self::can_create_courses()) return;

        printf(
            '<button type="button" class="add-new-h2 ppress-lms-import-toggle" onclick="var f=document.getElementById(\'ppress-lms-import\');f.hidden=!f.hidden;">%s</button>',
            esc_html__('Import Course', 'wp-user-avatar')
        );
    }

    public function import_form()
    {
        if ( ! self::can_create_courses()) return;

        $notices = [
            'import_no_file' => esc_html__('Choose a course file to import.', 'wp-user-avatar'),
            'import_too_big' => esc_html__('That file is too large to import.', 'wp-user-avatar'),
            'import_invalid' => esc_html__('That file isn’t a ProfilePress course export.', 'wp-user-avatar'),
        ];

        $notice = sanitize_key(ppressGET_var('ppress_lms_notice', ''));

        if (isset($notices[$notice])) {
            printf('<div class="notice notice-error"><p>%s</p></div>', $notices[$notice]);
        }
        // the settings page wraps its content in a form and forms can't be nested, so the fields point to a form printed in the footer.
        ?>
        <div id="ppress-lms-import" class="ppress-lms-import-form"<?php echo isset($notices[$notice]) ? '' : ' hidden'; ?>>
            <p>
                <strong><?php esc_html_e('Import a course', 'wp-user-avatar'); ?></strong><br>
                <span class="description"><?php esc_html_e('Upload a course exported from ProfilePress. It’s added as a draft with its lessons, quizzes and settings. Membership plans and prerequisites are only kept when importing on the site the course came from.', 'wp-user-avatar'); ?></span>
            </p>
            <input type="file" name="course_file" accept=".json,application/json" required form="ppress-lms-import-form">
            <button type="submit" class="button button-primary" form="ppress-lms-import-form"><?php esc_html_e('Import', 'wp-user-avatar'); ?></button>
        </div>
        <?php
        add_action('admin_footer', function () {
            ?>
            <form id="ppress-lms-import-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url(PPRESS_LMS_COURSES_SETTINGS_PAGE); ?>" hidden>
                <?php wp_nonce_field(self::ACTION_VAR . '_import_0'); ?>
                <input type="hidden" name="<?php echo esc_attr(self::ACTION_VAR); ?>" value="import">
            </form>
            <?php
        });
    }

    public function builder_actions(Course $course)
    {
        ?>
        <a class="button" href="<?php echo esc_url(StudentPreview::start_url($course)); ?>" target="_blank" title="<?php esc_attr_e('See the course the way an enrolled student does, with drip and sequential locks applied.', 'wp-user-avatar'); ?>">
            <span class="dashicons dashicons-welcome-learn-more"></span> <?php esc_html_e('Preview as student', 'wp-user-avatar'); ?>
        </a>
        <details class="plb-more-menu">
            <summary class="button" aria-label="<?php esc_attr_e('More actions', 'wp-user-avatar'); ?>"><span class="dashicons dashicons-ellipsis"></span></summary>
            <div class="plb-more-menu-items">
                <?php if (self::can_create_courses()) : ?>
                    <a href="<?php echo esc_url(self::duplicate_url($course)); ?>"><span class="dashicons dashicons-admin-page"></span> <?php esc_html_e('Duplicate course', 'wp-user-avatar'); ?></a>
                <?php endif; ?>
                <a href="<?php echo esc_url(self::export_url($course)); ?>"><span class="dashicons dashicons-download"></span> <?php esc_html_e('Export course', 'wp-user-avatar'); ?></a>
            </div>
        </details>
        <?php
    }

    public function builder_notices()
    {
        $notices = [
            'duplicated' => esc_html__('Course duplicated. You’re now editing the copy, which is saved as a draft. Check its membership plans under Pricing & Access before you publish it.', 'wp-user-avatar'),
            'imported'   => esc_html__('Course imported as a draft. Review its pricing before publishing.', 'wp-user-avatar'),
        ];

        $notice = sanitize_key(ppressGET_var('ppress_lms_notice', ''));

        if (isset($notices[$notice])) {
            printf('<div class="notice notice-success plb-notice"><p>%s</p></div>', $notices[$notice]);
        }
    }

    /**
     * Adds lessons from a list of titles, one per line. "# Title" starts a new section and "? Title" adds a quiz.
     * Lessons before the first section heading go into the last section of the curriculum.
     */
    public function bulk_add_lessons()
    {
        check_ajax_referer(Ajax::ADMIN_NONCE, 'nonce');

        $course = new Course(absint($_POST['course_id'] ?? 0));

        if ( ! $course->exists() || ! current_user_can('edit_post', $course->get_id())) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to edit this course.', 'wp-user-avatar')], 403);
        }

        Ajax::check_can_edit_content($course);

        $lines = preg_split('/\r\n|\r|\n/', (string)wp_unslash($_POST['lines'] ?? ''));

        $curriculum = $course->get_curriculum();
        $current    = count($curriculum) - 1;
        $added      = [];

        foreach (array_slice($lines, 0, 200) as $line) {

            $line = trim($line);

            if ($line === '') continue;

            if ($line[0] === '#') {
                $section_title = sanitize_text_field(ltrim($line, "# \t"));
                if ($section_title === '') continue;
                $curriculum[] = ['id' => Course::generate_section_id(), 'title' => $section_title, 'lessons' => []];
                $current      = count($curriculum) - 1;
                continue;
            }

            $type  = Lesson::TYPE_TEXT;
            $title = $line;

            if ($line[0] === '?') {
                $type  = Lesson::TYPE_QUIZ;
                $title = ltrim($line, "? \t");
            }

            $title = sanitize_text_field($title);

            if ($title === '') continue;

            $lesson_id = wp_insert_post(wp_slash([
                'post_type'      => PostTypes::LESSON,
                'post_title'     => $title,
                'post_status'    => 'publish',
                'post_parent'    => $course->get_id(),
                'post_author'    => get_current_user_id(),
                'comment_status' => 'closed',
            ]), true);

            if (is_wp_error($lesson_id)) continue;

            update_post_meta($lesson_id, Lesson::META_TYPE, $type);

            if ($type == Lesson::TYPE_QUIZ) {
                update_post_meta($lesson_id, Lesson::META_QUIZ, Lesson::default_quiz());
            }

            if ($current < 0) {
                $curriculum[] = ['id' => Course::generate_section_id(), 'title' => esc_html__('Lessons', 'wp-user-avatar'), 'lessons' => []];
                $current      = 0;
            }

            $curriculum[$current]['lessons'][] = $lesson_id;
            $added[]                           = $lesson_id;
        }

        $course->save_curriculum($curriculum);

        $course = new Course($course->get_id());

        $lessons = [];
        foreach ($added as $lesson_id) {
            $lessons[$lesson_id] = Ajax::lesson_to_array(new Lesson($lesson_id));
        }

        wp_send_json_success([
            'curriculum' => $course->get_curriculum(),
            'lessons'    => (object)$lessons,
            'message'    => sprintf(esc_html(_n('%d lesson added', '%d lessons added', count($added), 'wp-user-avatar')), count($added)),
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
