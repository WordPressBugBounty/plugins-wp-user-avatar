<?php

namespace ProfilePress\Core\LMS\Admin;

use ProfilePress\Core\Admin\SettingsPages\AbstractSettingsPage;
use ProfilePress\Core\LMS\Ajax;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Downloads\Downloads;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionBillingFrequency;
use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;
use ProfilePress\Core\Membership\Repositories\PlanRepository;
use ProfilePress\Core\Membership\Repositories\SubscriptionRepository;
use ProfilePress\Custom_Settings_Page_Api;

if ( ! defined('ABSPATH')) {
    exit;
}

class CoursesPage extends AbstractSettingsPage
{
    /** @var CourseListTable */
    private $list_table;

    public function __construct()
    {
        // after the core pages: a first submenu item that isn't the Dashboard makes WordPress add the parent menu again
        // as an extra "ProfilePress" item. reorder_menu() then puts Courses in its place.
        add_action('ppress_register_menu_page', [$this, 'register_menu_page'], 20);
        add_action('admin_menu', [$this, 'reorder_menu'], 999);
        add_action('ppress_admin_settings_page_courses', [$this, 'courses_list_page']);
        add_action('ppress_admin_settings_page_builder', [$this, 'builder_page']);

        add_filter('ppress_dashboard_access_allowed', [$this, 'instructors_can_reach_builder'], 10, 2);

        add_action('admin_init', [$this, 'create_course']);
        add_action('admin_init', [$this, 'redirect_core_screens']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_filter('parent_file', [$this, 'highlight_menu']);
        add_filter('submenu_file', [$this, 'highlight_submenu']);
        add_action('admin_notices', [$this, 'lesson_edit_screen_notice']);
        add_action('enqueue_block_editor_assets', [$this, 'lesson_block_editor_notice']);
        add_filter('admin_body_class', [$this, 'admin_body_class']);

        add_filter('set_screen_option_ppress_courses_per_page', function ($status, $option, $value) {
            return absint($value);
        }, 10, 3);
    }

    /**
     * "Block dashboard access" mustn't lock instructors out of the course builder, which lives in wp-admin. Only the
     * Courses screens and media uploads are let through.
     */
    public function instructors_can_reach_builder($allowed, $user)
    {
        if ($allowed || ! user_can($user, PostTypes::teach_capability())) return $allowed;

        $script = basename(sanitize_text_field(wp_unslash($_SERVER['SCRIPT_FILENAME'] ?? '')));

        if ($script == 'async-upload.php') return true;

        return $script == 'admin.php' && ppressGET_var('page') == PPRESS_LMS_COURSES_SETTINGS_SLUG;
    }

    public function default_header_menu()
    {
        return 'courses';
    }

    public function register_menu_page()
    {
        $hook = add_submenu_page(
            PPRESS_DASHBOARD_SETTINGS_SLUG,
            esc_html__('Courses', 'wp-user-avatar') . ' - ProfilePress',
            esc_html__('Courses', 'wp-user-avatar'),
            PostTypes::teach_capability(),
            PPRESS_LMS_COURSES_SETTINGS_SLUG,
            [$this, 'admin_page_callback']
        );

        add_action("load-$hook", function () {
            if ($this->active_menu_tab() == 'courses') {
                add_screen_option('per_page', [
                    'label'   => esc_html__('Courses', 'wp-user-avatar'),
                    'default' => 20,
                    'option'  => 'ppress_courses_per_page'
                ]);
                $this->list_table = new CourseListTable();
            }
        });
    }

    /**
     * Places "Courses" right after the membership menu items.
     */
    public function reorder_menu()
    {
        global $submenu;

        if (empty($submenu[PPRESS_DASHBOARD_SETTINGS_SLUG])) return;

        $items = $submenu[PPRESS_DASHBOARD_SETTINGS_SLUG];

        $course_item = null;
        foreach ($items as $index => $item) {
            if (isset($item[2]) && $item[2] == PPRESS_LMS_COURSES_SETTINGS_SLUG) {
                $course_item = $item;
                unset($items[$index]);
                break;
            }
        }

        if ( ! $course_item) return;

        $reordered = [];
        $inserted  = false;

        foreach ($items as $item) {
            $reordered[] = $item;
            if ( ! $inserted && isset($item[2]) && $item[2] == PPRESS_MEMBERSHIP_CUSTOMERS_SETTINGS_SLUG) {
                $reordered[] = $course_item;
                $inserted    = true;
            }
        }

        if ( ! $inserted) $reordered[] = $course_item;

        $submenu[PPRESS_DASHBOARD_SETTINGS_SLUG] = $reordered;
    }

    /**
     * The Courses page is open to instructors (the teach capability), but the settings-page base class renders any
     * ProfilePress view named in ?view= (payment settings, orders, customers…). Only the Courses page's own views run.
     */
    public function active_menu_tab()
    {
        $view = parent::active_menu_tab();

        if ($view === false || in_array($view, ['courses', 'builder'], true)) return $view;

        static $checking = false, $resolved = [];

        // header_menu_tabs() asks for the active tab itself.
        if ($checking) return $view;

        // asked several times a request, and the tabs come from filters that query courses.
        if (isset($resolved[$view])) return $resolved[$view];

        $checking = true;
        $own      = [];
        foreach ($this->header_menu_tabs() as $tab) {
            if (isset($tab['id'], $tab['url']) && strpos($tab['url'], 'page=' . PPRESS_LMS_COURSES_SETTINGS_SLUG) !== false) {
                $own[] = $tab['id'];
            }
        }
        $checking = false;

        return $resolved[$view] = in_array($view, $own, true) ? $view : $this->default_header_menu();
    }

    public function header_menu_tabs()
    {
        $tabs = [
            5  => ['id' => 'courses', 'url' => PPRESS_LMS_COURSES_SETTINGS_PAGE, 'label' => esc_html__('Courses', 'wp-user-avatar')],
            10 => [
                'id'    => 'categories',
                'url'   => admin_url('edit-tags.php?taxonomy=' . PostTypes::COURSE_CATEGORY . '&post_type=' . PostTypes::COURSE),
                'label' => esc_html__('Categories', 'wp-user-avatar')
            ],
            15 => ['id' => 'settings', 'url' => PPRESS_SETTINGS_SETTING_GENERAL_PAGE . '#ppress_lms_settings', 'label' => esc_html__('Settings', 'wp-user-avatar')],
        ];

        if ($this->active_menu_tab() == 'builder') {
            $tabs[5]['id'] = 'builder';
        }

        return apply_filters('ppress_lms_admin_tabs', $tabs);
    }

    public static function new_course_url()
    {
        return wp_nonce_url(add_query_arg('ppress_lms_action', 'new_course', PPRESS_LMS_COURSES_SETTINGS_PAGE), 'ppress_lms_new_course');
    }

    public function create_course()
    {
        if (ppressGET_var('ppress_lms_action') != 'new_course') return;

        check_admin_referer('ppress_lms_new_course');

        $post_type = get_post_type_object(PostTypes::COURSE);

        if ( ! current_user_can($post_type->cap->create_posts)) {
            wp_die(esc_html__('You are not allowed to create courses.', 'wp-user-avatar'));
        }

        $course_id = wp_insert_post([
            'post_type'   => PostTypes::COURSE,
            'post_title'  => esc_html__('Untitled course', 'wp-user-avatar'),
            'post_status' => 'draft',
            'post_author' => get_current_user_id()
        ]);

        if (is_wp_error($course_id) || ! $course_id) {
            wp_die(esc_html__('Unable to create the course. Please try again.', 'wp-user-avatar'));
        }

        update_post_meta($course_id, Course::META_ACCESS, Course::ACCESS_PAID);
        update_post_meta($course_id, Course::META_CURRICULUM, [
            ['id' => Course::generate_section_id(), 'title' => esc_html__('Getting started', 'wp-user-avatar'), 'lessons' => []]
        ]);

        wp_safe_redirect(add_query_arg('new', '1', (new Course($course_id))->get_builder_url()));
        exit;
    }

    /**
     * The builder replaces the default course list and edit screens.
     */
    public function redirect_core_screens()
    {
        global $pagenow;

        if (wp_doing_ajax()) return;

        if ($pagenow == 'edit.php' && ppressGET_var('post_type') == PostTypes::COURSE) {
            wp_safe_redirect(PPRESS_LMS_COURSES_SETTINGS_PAGE);
            exit;
        }

        if ($pagenow == 'post-new.php' && ppressGET_var('post_type') == PostTypes::COURSE) {
            wp_safe_redirect(self::new_course_url());
            exit;
        }

        if ($pagenow == 'post.php' && ppressGET_var('action') == 'edit') {
            $post_id = absint(ppressGET_var('post'));
            if ($post_id && get_post_type($post_id) == PostTypes::COURSE) {
                wp_safe_redirect((new Course($post_id))->get_builder_url());
                exit;
            }
        }

        if ($pagenow == 'edit.php' && ppressGET_var('post_type') == PostTypes::LESSON) {
            wp_safe_redirect(PPRESS_LMS_COURSES_SETTINGS_PAGE);
            exit;
        }
    }

    public function highlight_menu($parent_file)
    {
        global $current_screen;

        if ($current_screen && in_array($current_screen->post_type, [PostTypes::COURSE, PostTypes::LESSON], true)) {
            return PPRESS_DASHBOARD_SETTINGS_SLUG;
        }

        return $parent_file;
    }

    public function highlight_submenu($submenu_file)
    {
        global $current_screen;

        if ($current_screen && in_array($current_screen->post_type, [PostTypes::COURSE, PostTypes::LESSON], true)) {
            return PPRESS_LMS_COURSES_SETTINGS_SLUG;
        }

        return $submenu_file;
    }

    public function admin_body_class($classes)
    {
        if (ppressGET_var('page') == PPRESS_LMS_COURSES_SETTINGS_SLUG && $this->active_menu_tab() == 'builder') {
            $classes .= ' ppress-lms-builder-page';
        }

        return $classes;
    }

    /**
     * The lesson being edited on the WordPress edit screen, if it belongs to a course.
     */
    private function edited_course_lesson()
    {
        global $pagenow;

        if ($pagenow != 'post.php') return null;

        $lesson = new Lesson(absint(ppressGET_var('post')));

        return $lesson->exists() && $lesson->get_course()->exists() ? $lesson : null;
    }

    /**
     * @return string[] [message, link text]
     */
    private static function lesson_edit_screen_message(Lesson $lesson)
    {
        return [
            sprintf(__('This lesson is part of the course "%s".', 'wp-user-avatar'), $lesson->get_course()->get_title()) . ' ' .
            // this screen only edits the content; the lesson's own settings live in the builder.
            __('Edit its content here. Its type, duration, free preview, drip and downloadable files are set in the course builder.', 'wp-user-avatar'),
            __('Back to the course builder', 'wp-user-avatar'),
        ];
    }

    /**
     * The classic editor shows admin notices.
     */
    public function lesson_edit_screen_notice()
    {
        // the block editor doesn't show admin notices: see lesson_block_editor_notice().
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && method_exists($screen, 'is_block_editor') && $screen->is_block_editor()) return;

        $lesson = $this->edited_course_lesson();

        if ( ! $lesson) return;

        list($message, $link_text) = self::lesson_edit_screen_message($lesson);

        printf(
            '<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
            esc_html($message),
            esc_url($lesson->get_course()->get_builder_url()),
            esc_html($link_text)
        );
    }

    /**
     * The block editor has its own notices, added from JavaScript.
     */
    public function lesson_block_editor_notice()
    {
        $lesson = $this->edited_course_lesson();

        if ( ! $lesson) return;

        list($message, $link_text) = self::lesson_edit_screen_message($lesson);

        wp_add_inline_script('wp-edit-post', sprintf(
            'wp.domReady(function(){wp.data.dispatch("core/notices").createNotice("info",%s,{id:"ppress-lms-lesson-builder",isDismissible:false,actions:[{label:%s,url:%s}]});});',
            wp_json_encode($message),
            wp_json_encode($link_text),
            wp_json_encode($lesson->get_course()->get_builder_url())
        ));
    }

    public function enqueue_assets()
    {
        if (ppressGET_var('page') != PPRESS_LMS_COURSES_SETTINGS_SLUG) return;

        wp_enqueue_style('ppress-lms-admin', PPRESS_ASSETS_URL . '/css/admin/lms-builder.css', [], PPRESS_VERSION_NUMBER);

        if ($this->active_menu_tab() != 'builder') return;

        $course = new Course(absint(ppressGET_var('id')));

        // the builder data holds every lesson, drafts included, so only for people who can edit the course.
        if ( ! $course->exists() || ! current_user_can('edit_post', $course->get_id())) return;

        wp_enqueue_media();
        wp_enqueue_editor();

        wp_enqueue_script(
            'ppress-lms-builder',
            PPRESS_ASSETS_URL . '/js/admin/lms-builder.js',
            ['jquery', 'jquery-ui-sortable', 'wp-util', 'ppress-select2'],
            PPRESS_VERSION_NUMBER,
            true
        );

        wp_localize_script('ppress-lms-builder', 'ppress_lms_builder', $this->builder_data($course));

        do_action('ppress_lms_builder_enqueue_assets', $course);
    }

    /**
     * @return array plan ID => number of active (or trialling) subscriptions, for the plans attached to the course.
     */
    public static function plan_subscriber_counts(Course $course)
    {
        $counts = [];

        // sales figures: instructors don't choose plans, so they don't see them.
        if ( ! current_user_can(PostTypes::manage_capability())) return $counts;

        foreach ($course->get_plan_ids() as $plan_id) {
            $counts[(int)$plan_id] = (int)SubscriptionRepository::init()->retrieveBy([
                'plan_id' => (int)$plan_id,
                'status'  => [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIALLING],
                'number'  => 0,
            ], true);
        }

        return $counts;
    }

    private function builder_data(Course $course)
    {
        $lessons = [];

        foreach (Course::get_all_lesson_posts($course->get_id()) as $post) {
            $lessons[$post->ID] = Ajax::lesson_to_array(new Lesson($post));
        }

        return [
            'ajaxurl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce(Ajax::ADMIN_NONCE),
            'course_id'      => $course->get_id(),
            // enrolling and removing students happens on this course, e.g. the published course an edited copy belongs to.
            'students_course_id' => apply_filters('ppress_lms_builder_students_course', $course)->get_id(),
            'curriculum'     => $course->get_curriculum(),
            'lessons'        => (object)$lessons,
            'lesson_types'   => Lesson::types(),
            // dashicons for lesson types added by modules, e.g. ['assignment' => 'dashicons-portfolio'].
            'type_icons'     => (object)apply_filters('ppress_lms_builder_lesson_type_icons', []),
            'question_types' => Lesson::question_types(),
            'is_new'         => ppressGET_var('new') == '1',
            'upload_type'    => Downloads::PROTECTED_UPLOAD_TYPE,
            // unticking a plan cuts off its subscribers, so saving asks first. Only site managers choose plans, and the
            // counts are sales figures.
            'plan_subscribers' => (object)self::plan_subscriber_counts($course),
            'i18n'           => [
                'saving'              => __('Saving…', 'wp-user-avatar'),
                'saved'               => __('All changes saved', 'wp-user-avatar'),
                'save_failed'         => __('Couldn’t save changes', 'wp-user-avatar'),
                'error'               => __('Something went wrong. Please try again.', 'wp-user-avatar'),
                'untitled_section'    => __('Untitled section', 'wp-user-avatar'),
                'new_section'         => __('New section', 'wp-user-avatar'),
                'section_title'       => __('Section title', 'wp-user-avatar'),
                'add_lesson'          => __('Lesson', 'wp-user-avatar'),
                'add_quiz'            => __('Quiz', 'wp-user-avatar'),
                'lesson_title_ph'     => __('Lesson title, then press Enter', 'wp-user-avatar'),
                'quiz_title_ph'       => __('Quiz title, then press Enter', 'wp-user-avatar'),
                'add'                 => __('Add', 'wp-user-avatar'),
                'cancel'              => __('Cancel', 'wp-user-avatar'),
                'edit'                => __('Edit', 'wp-user-avatar'),
                'duplicate'           => __('Duplicate', 'wp-user-avatar'),
                'delete'              => __('Delete', 'wp-user-avatar'),
                'view'                => __('View', 'wp-user-avatar'),
                'draft'               => __('Draft', 'wp-user-avatar'),
                'preview'             => __('Free preview', 'wp-user-avatar'),
                'drip'                => __('Unlocks day %s', 'wp-user-avatar'),
                'min'                 => __('%s min', 'wp-user-avatar'),
                'questions'           => __('%s questions', 'wp-user-avatar'),
                'no_questions_badge'  => __('No questions — hidden from students', 'wp-user-avatar'),
                'unavailable_badge'   => __('Needs an add-on that’s off — hidden from students', 'wp-user-avatar'),
                'unknown_question'    => __('This question’s type comes from an add-on that’s turned off. It’s kept as it is, and the quiz is closed to students until the add-on is back on.', 'wp-user-avatar'),
                /* translators: %s: question type key, e.g. written */
                'unknown_type'        => __('%s (add-on turned off)', 'wp-user-avatar'),
                'lesson_count'        => __('%s lesson', 'wp-user-avatar'),
                'lessons_count'       => __('%s lessons', 'wp-user-avatar'),
                'no_lessons'          => __('No lessons in this section yet. Add one below or drag lessons here.', 'wp-user-avatar'),
                'confirm_del_section' => __('Delete this section? Its lessons will be moved to the previous section.', 'wp-user-avatar'),
                'confirm_del_lesson'  => __('Delete this lesson permanently? Student progress for it will be lost.', 'wp-user-avatar'),
                'confirm_close'       => __('You have unsaved changes to this lesson. Discard them?', 'wp-user-avatar'),
                'confirm_leave'       => __('You have unsaved changes.', 'wp-user-avatar'),
                'empty_title'         => __('Build your curriculum', 'wp-user-avatar'),
                'empty_text'          => __('Organize your course into sections, then add video lessons, text lessons and quizzes.', 'wp-user-avatar'),
                'add_section'         => __('Add section', 'wp-user-avatar'),
                'bulk_add'            => __('Bulk add lessons', 'wp-user-avatar'),
                'bulk_help'           => __('One lesson per line. Start a line with # to begin a new section, or with ? to add a quiz.', 'wp-user-avatar'),
                'bulk_placeholder'    => __("# Getting started\nWelcome to the course\nSetting up\n? Check your knowledge", 'wp-user-avatar'),
                'bulk_submit'         => __('Add lessons', 'wp-user-avatar'),
                'lesson_saved'        => __('Lesson saved', 'wp-user-avatar'),
                'course_saved'        => __('Course saved', 'wp-user-avatar'),
                'plan_created'        => __('Plan created and attached to this course', 'wp-user-avatar'),
                'question'            => __('Question', 'wp-user-avatar'),
                'question_ph'         => __('Type your question', 'wp-user-avatar'),
                'option_ph'           => __('Answer option', 'wp-user-avatar'),
                'add_option'          => __('Add answer', 'wp-user-avatar'),
                'add_question'        => __('Add question', 'wp-user-avatar'),
                'explanation_ph'      => __('Explanation shown after answering (optional)', 'wp-user-avatar'),
                'correct'             => __('Correct answer', 'wp-user-avatar'),
                'mark_correct'        => __('Mark as correct', 'wp-user-avatar'),
                'true'                => __('True', 'wp-user-avatar'),
                'false'               => __('False', 'wp-user-avatar'),
                'no_questions'        => __('No questions yet. Add your first question.', 'wp-user-avatar'),
                'remove'              => __('Remove', 'wp-user-avatar'),
                'untitled_file'       => __('Untitled file', 'wp-user-avatar'),
                'choose_file'         => __('Choose a file', 'wp-user-avatar'),
                'choose_image'        => __('Choose course image', 'wp-user-avatar'),
                'use_file'            => __('Use this file', 'wp-user-avatar'),
                'content_label'       => __('Lesson content', 'wp-user-avatar'),
                'quiz_intro_label'    => __('Instructions (optional)', 'wp-user-avatar'),
                'needs_correct'       => __('mark at least one correct answer.', 'wp-user-avatar'),
                'needs_answer'        => __('add at least one accepted answer.', 'wp-user-avatar'),
                'needs_items'         => __('add at least two items.', 'wp-user-avatar'),
                'needs_pairs'         => __('add at least two complete pairs.', 'wp-user-avatar'),
                'question_n'          => __('Question %s', 'wp-user-avatar'),
                'points'              => __('pts', 'wp-user-avatar'),
                'points_help'         => __('Points this question is worth. The score is the share of points earned.', 'wp-user-avatar'),
                'fill_help'           => __('Students type their answer. Add every spelling you accept; matching ignores capitalization and extra spaces.', 'wp-user-avatar'),
                'accepted_ph'         => __('Accepted answer', 'wp-user-avatar'),
                'add_accepted'        => __('Add accepted answer', 'wp-user-avatar'),
                'order_help'          => __('Enter the items in the correct order. Students see them shuffled.', 'wp-user-avatar'),
                'item_ph'             => __('Item', 'wp-user-avatar'),
                'add_item'            => __('Add item', 'wp-user-avatar'),
                'match_help'          => __('Students match each item on the left with its answer on the right, shown shuffled.', 'wp-user-avatar'),
                'pair_left_ph'        => __('Item', 'wp-user-avatar'),
                'pair_right_ph'       => __('Matching answer', 'wp-user-avatar'),
                'add_pair'            => __('Add pair', 'wp-user-avatar'),
                'enter_user'          => __('Enter a username, email or user ID.', 'wp-user-avatar'),
                'confirm_plan_removal' => __('You unticked plans that people are subscribed to. They’ll lose access to this course unless another ticked plan covers them. Their progress is kept. Save anyway?', 'wp-user-avatar'),
                /* translators: %1$s: plan name, %2$d: number of subscriptions */
                'plan_subscribers'    => __('%1$s: %2$d active subscriptions', 'wp-user-avatar'),
                'confirm_unenroll'    => __('Remove this student from the course? Students with an active subscription to one of the course plans keep their access.', 'wp-user-avatar'),
                'plan_name_required'  => __('Enter a price for the plan.', 'wp-user-avatar'),
            ]
        ];
    }

    public function courses_list_page()
    {
        add_filter('wp_cspa_main_content_area', function () {

            if ( ! $this->list_table) $this->list_table = new CourseListTable();

            $this->list_table->prepare_items();

            do_action('ppress_lms_courses_list_before_table');

            echo '<form method="get">';
            printf('<input type="hidden" name="page" value="%s">', esc_attr(PPRESS_LMS_COURSES_SETTINGS_SLUG));
            $this->list_table->views();
            $this->list_table->search_box(esc_html__('Search Courses', 'wp-user-avatar'), 'ppress-course');
            $this->list_table->display();
            echo '</form>';

            return '';
        });

        add_action('wp_cspa_before_closing_header', function () {
            printf('<a class="add-new-h2" href="%s">%s</a>', esc_url(self::new_course_url()), esc_html__('Add New Course', 'wp-user-avatar'));
            do_action('ppress_lms_courses_list_header_actions');
        });

        $instance = Custom_Settings_Page_Api::instance();
        $instance->option_name('ppview');
        $instance->page_header(esc_html__('Courses', 'wp-user-avatar'));
        $instance->build(true);
    }

    public function builder_page()
    {
        $course = new Course(absint(ppressGET_var('id')));

        if ( ! $course->exists()) {
            printf('<div class="wrap"><div class="notice notice-error"><p>%s</p></div></div>', esc_html__('Course not found.', 'wp-user-avatar'));

            return;
        }

        if ( ! current_user_can('edit_post', $course->get_id())) {
            printf('<div class="wrap"><div class="notice notice-error"><p>%s</p></div></div>', esc_html__('You are not allowed to edit this course.', 'wp-user-avatar'));

            return;
        }

        $plans = [];

        foreach (PlanRepository::init()->retrieveAll() as $plan) {
            $plans[] = Ajax::plan_to_array($plan);
        }

        $billing_options = SubscriptionBillingFrequency::get_all();

        // like the other ProfilePress screens: the .wrap gives the left spacing, and WordPress moves admin notices to just
        // after the page heading (the visually hidden h1 and the header end marker), below the ProfilePress header.
        echo '<div class="wrap ppress-lms-builder-wrap">';
        printf('<h1 class="screen-reader-text">%s</h1>', esc_html(sprintf(__('Edit course: %s', 'wp-user-avatar'), $course->post->post_title ?: __('Untitled course', 'wp-user-avatar'))));
        echo '<hr class="wp-header-end">';

        require dirname(__FILE__) . '/views/builder.php';

        echo '</div>';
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
