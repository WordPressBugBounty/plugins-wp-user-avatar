<?php

namespace ProfilePress\Core\LMS;

if ( ! defined('ABSPATH')) {
    exit;
}

class PostTypes
{
    /** The Course Instructor role the Advanced Courses add-on registers; core only needs it while the add-on is off. */
    const INSTRUCTOR_ROLE = 'ppress_lms_instructor';

    const COURSE = 'ppress_course';
    const LESSON = 'ppress_lesson';

    const COURSE_CATEGORY = 'ppress_course_category';

    public function __construct()
    {
        add_action('init', [$this, 'register']);

        // site managers can always create and edit courses; other users only while a module supports instructors.
        add_filter('user_has_cap', [$this, 'managers_can_teach'], 10, 4);

        // lessons belong to a course so deleting a course should not leave orphaned lessons behind.
        add_action('before_delete_post', [$this, 'delete_course_lessons']);
        add_action('wp_trash_post', [$this, 'trash_course_lessons']);
        add_action('untrash_post', [$this, 'untrash_course_lessons']);

        add_action('deleted_post', [$this, 'cleanup_deleted_lesson'], 10, 2);

        add_filter('wp_insert_post_data', [$this, 'keep_lesson_course'], 10, 2);
    }

    /**
     * A lesson's course is its post_parent, which core's post.php (parent_id) and other save paths let anyone who can
     * edit the lesson change. Only someone who can edit the target course may move a lesson into it; otherwise the
     * lesson's author could slip their lesson into another instructor's (paid) course.
     *
     * @param array $data
     * @param array $postarr
     *
     * @return array
     */
    public function keep_lesson_course($data, $postarr)
    {
        if (self::LESSON !== ($data['post_type'] ?? '')) return $data;

        $new_course = (int)($data['post_parent'] ?? 0);
        $lesson_id  = (int)($postarr['ID'] ?? 0);
        $old_course = $lesson_id > 0 ? (int)wp_get_post_parent_id($lesson_id) : 0;

        // unchanged, detached, or saved by code running without a user (WP-CLI, cron, imports).
        if ($new_course === $old_course || 0 === $new_course || 0 === get_current_user_id()) return $data;

        if (self::COURSE === get_post_type($new_course) && current_user_can('edit_post', $new_course)) return $data;

        $data['post_parent'] = $old_course;

        return $data;
    }

    public function managers_can_teach($allcaps, $caps, $args, $user)
    {
        if ( ! empty($allcaps[self::manage_capability()])) {
            $allcaps[self::teach_capability()] = true;
        } elseif ( ! empty($allcaps[self::teach_capability()]) && ! self::others_can_teach()) {
            // e.g. the Course Instructor role left behind when the Advanced Courses add-on is turned off: without the
            // module that keeps instructors to their own courses, the capability alone would be too much.
            unset($allcaps[self::teach_capability()]);

            // that role's upload right was only for building courses, and the add-on's rule keeping instructors to
            // their own media is off too: it goes unless another of the user's roles, or the user directly, has it.
            if ($user instanceof \WP_User && in_array(self::INSTRUCTOR_ROLE, (array)$user->roles, true) && ! self::uploads_without_instructor_role($user)) {
                unset($allcaps['upload_files']);
            }
        }

        return $allcaps;
    }

    private static function uploads_without_instructor_role(\WP_User $user)
    {
        if ( ! empty($user->caps['upload_files'])) return true;

        foreach ((array)$user->roles as $role) {
            $role_object = $role === self::INSTRUCTOR_ROLE ? null : get_role($role);
            if ($role_object && $role_object->has_cap('upload_files')) return true;
        }

        return false;
    }

    public static function course_slug()
    {
        return sanitize_title(ppress_settings_by_key('lms_course_slug', self::default_slugs()['course'], true));
    }

    public static function lesson_slug()
    {
        return sanitize_title(ppress_settings_by_key('lms_lesson_slug', self::default_slugs()['lesson'], true));
    }

    /**
     * "courses" and "lessons", unless another LMS plugin or an existing page already uses those URLs, in which case
     * "pp-courses" and "pp-lessons". Decided once, the first time it's needed, so URLs don't change later.
     *
     * @return array{course: string, lesson: string}
     */
    public static function default_slugs()
    {
        $saved = get_option('ppress_lms_default_slugs');

        if (is_array($saved) && ! empty($saved['course']) && ! empty($saved['lesson'])) return $saved;

        $other_lms = self::other_lms_active();

        $slugs = [
            'course' => $other_lms || get_page_by_path('courses') ? 'pp-courses' : 'courses',
            'lesson' => $other_lms || get_page_by_path('lessons') ? 'pp-lessons' : 'lessons',
        ];

        // other plugins aren't all loaded yet, so don't remember a guess.
        if (did_action('plugins_loaded')) update_option('ppress_lms_default_slugs', $slugs);

        return $slugs;
    }

    /**
     * Whether a third-party LMS plugin that also uses /courses/ URLs is active.
     */
    public static function other_lms_active()
    {
        $active = defined('LEARNDASH_VERSION') ||
                  class_exists('\TUTOR\Tutor') ||
                  class_exists('\LifterLMS') ||
                  class_exists('\Sensei_Main') ||
                  defined('STM_LMS_VERSION') ||
                  defined('LP_PLUGIN_FILE') ||
                  class_exists('\Academy');

        return (bool)apply_filters('ppress_lms_other_lms_active', $active);
    }

    /**
     * URL clashes with the course and lesson slugs, as messages for the site owner.
     *
     * @return string[]
     */
    public static function slug_clashes()
    {
        $clashes = [];

        $course_slug = self::course_slug();
        $lesson_slug = self::lesson_slug();

        if ($course_slug == $lesson_slug) {
            $clashes[] = sprintf(esc_html__('The course and lesson URL slugs are both "%s".', 'wp-user-avatar'), $course_slug);
        }

        $page = get_page_by_path($course_slug);
        if ($page && $page->post_status == 'publish') {
            $clashes[] = sprintf(
                esc_html__('Your page "%1$s" can’t be reached because the course catalog uses its address, %2$s.', 'wp-user-avatar'),
                esc_html(get_the_title($page)),
                esc_html(home_url($course_slug . '/'))
            );
        }

        foreach (get_post_types(['public' => true], 'objects') as $post_type) {

            if (in_array($post_type->name, [self::COURSE, self::LESSON], true)) continue;

            $rewrite_slug = is_array($post_type->rewrite) ? ($post_type->rewrite['slug'] ?? '') : '';
            $archive_slug = $post_type->has_archive === true ? $rewrite_slug : (is_string($post_type->has_archive) ? $post_type->has_archive : '');

            foreach ([$course_slug, $lesson_slug] as $slug) {
                if ($slug !== '' && in_array($slug, [trim($rewrite_slug, '/'), trim($archive_slug, '/')], true)) {
                    $clashes[] = sprintf(
                        esc_html__('"%1$s" (%2$s) also uses the URL slug "%3$s".', 'wp-user-avatar'),
                        esc_html($post_type->labels->name),
                        esc_html($post_type->name),
                        esc_html($slug)
                    );
                }
            }
        }

        return array_values(array_unique($clashes));
    }

    /**
     * Capability required to create and edit courses and lessons. Matches the course builder screen.
     */
    public static function manage_capability()
    {
        return apply_filters('ppress_lms_manage_capability', 'manage_options');
    }

    /**
     * Capability for creating courses and editing your own: course instructors and site managers have it.
     */
    /**
     * Whether users who aren't site managers may have the teach capability. The Instructors feature of the Advanced
     * Courses add-on turns this on; without it, only site managers build and teach courses.
     */
    public static function others_can_teach()
    {
        return (bool)apply_filters('ppress_lms_others_can_teach', false);
    }

    public static function teach_capability()
    {
        return apply_filters('ppress_lms_teach_capability', 'ppress_lms_teach');
    }

    /**
     * Without this, the post types inherit the "post" capabilities, letting authors and contributors create
     * courses and lessons through the REST API and editors edit any course.
     *
     * People with the teach capability work on their own courses (the Instructors feature of the Advanced Courses
     * add-on adds a role for them and co-instructors); publishing and everything that touches other people's courses needs the manage capability.
     */
    public static function capabilities()
    {
        $manage = self::manage_capability();
        $teach  = self::teach_capability();

        return [
            'edit_posts'             => $teach,
            'edit_published_posts'   => $teach,
            'delete_posts'           => $teach,
            'delete_published_posts' => $teach,
            'create_posts'           => $teach,
            // instructors submit courses for review; site managers publish them.
            'publish_posts'          => $manage,
            'edit_others_posts'      => $manage,
            'edit_private_posts'     => $manage,
            'read_private_posts'     => $manage,
            'delete_others_posts'    => $manage,
            'delete_private_posts'   => $manage,
            'read'                   => 'read',
        ];
    }

    public function register()
    {
        register_post_type(self::COURSE, apply_filters('ppress_lms_course_post_type_args', [
            'labels'              => [
                'name'               => esc_html__('Courses', 'wp-user-avatar'),
                'singular_name'      => esc_html__('Course', 'wp-user-avatar'),
                'add_new'            => esc_html__('Add New Course', 'wp-user-avatar'),
                'add_new_item'       => esc_html__('Add New Course', 'wp-user-avatar'),
                'edit_item'          => esc_html__('Edit Course', 'wp-user-avatar'),
                'new_item'           => esc_html__('New Course', 'wp-user-avatar'),
                'view_item'          => esc_html__('View Course', 'wp-user-avatar'),
                'search_items'       => esc_html__('Search Courses', 'wp-user-avatar'),
                'not_found'          => esc_html__('No courses found', 'wp-user-avatar'),
                'not_found_in_trash' => esc_html__('No courses found in Trash', 'wp-user-avatar'),
                'all_items'          => esc_html__('Courses', 'wp-user-avatar'),
            ],
            'public'              => true,
            'show_ui'             => true,
            // the course builder replaces the default list and edit screens.
            'show_in_menu'        => false,
            'show_in_nav_menus'   => true,
            'show_in_rest'        => true,
            'exclude_from_search' => false,
            'has_archive'         => self::course_slug(),
            'hierarchical'        => false,
            'rewrite'             => ['slug' => self::course_slug(), 'with_front' => false],
            'supports'            => ['title', 'editor', 'thumbnail', 'excerpt', 'author'],
            'menu_icon'           => 'dashicons-welcome-learn-more',
            'map_meta_cap'        => true,
            'capabilities'        => self::capabilities(),
            // deleting an instructor with "Delete all content" mustn't delete live courses and every student's progress.
            'delete_with_user'    => false,
        ]));

        register_post_type(self::LESSON, apply_filters('ppress_lms_lesson_post_type_args', [
            'labels'              => [
                'name'               => esc_html__('Lessons', 'wp-user-avatar'),
                'singular_name'      => esc_html__('Lesson', 'wp-user-avatar'),
                'add_new_item'       => esc_html__('Add New Lesson', 'wp-user-avatar'),
                'edit_item'          => esc_html__('Edit Lesson', 'wp-user-avatar'),
                'view_item'          => esc_html__('View Lesson', 'wp-user-avatar'),
                'search_items'       => esc_html__('Search Lessons', 'wp-user-avatar'),
                'not_found'          => esc_html__('No lessons found', 'wp-user-avatar'),
                'not_found_in_trash' => esc_html__('No lessons found in Trash', 'wp-user-avatar'),
            ],
            'public'              => true,
            'show_ui'             => true,
            'show_in_menu'        => false,
            'show_in_nav_menus'   => false,
            'show_in_rest'        => true,
            // lessons are reached through their course, they shouldn't surface in site search.
            'exclude_from_search' => true,
            'has_archive'         => false,
            'hierarchical'        => false,
            'rewrite'             => ['slug' => self::lesson_slug(), 'with_front' => false],
            'supports'            => ['title', 'editor', 'author', 'comments'],
            'map_meta_cap'        => true,
            'capabilities'        => self::capabilities(),
            // deleting an instructor with "Delete all content" mustn't delete live courses and every student's progress.
            'delete_with_user'    => false,
        ]));

        register_taxonomy(self::COURSE_CATEGORY, self::COURSE, apply_filters('ppress_lms_course_category_args', [
            'labels'            => [
                'name'          => esc_html__('Course Categories', 'wp-user-avatar'),
                'singular_name' => esc_html__('Course Category', 'wp-user-avatar'),
            ],
            'public'            => true,
            'hierarchical'      => true,
            'show_ui'           => true,
            'show_in_menu'      => false,
            'show_in_rest'      => true,
            'show_admin_column' => false,
            'capabilities'      => [
                'manage_terms' => self::manage_capability(),
                'edit_terms'   => self::manage_capability(),
                'delete_terms' => self::manage_capability(),
                'assign_terms' => self::teach_capability(),
            ],
            'rewrite'           => ['slug' => self::course_slug() . '-category', 'with_front' => false],
        ]));
    }

    public function delete_course_lessons($post_id)
    {
        if (get_post_type($post_id) != self::COURSE) return;

        foreach (Course::get_all_lesson_posts($post_id) as $lesson) {
            wp_delete_post($lesson->ID, true);
        }

        Repository::delete_course_data($post_id);
    }

    public function trash_course_lessons($post_id)
    {
        if (get_post_type($post_id) != self::COURSE) return;

        foreach (Course::get_all_lesson_posts($post_id) as $lesson) {
            wp_trash_post($lesson->ID);
        }
    }

    public function untrash_course_lessons($post_id)
    {
        if (get_post_type($post_id) != self::COURSE) return;

        // since WP 5.6 untrashed posts become drafts; restore lessons to the status they had before.
        add_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3);

        foreach (Course::get_all_lesson_posts($post_id, ['trash']) as $lesson) {
            wp_untrash_post($lesson->ID);
        }

        remove_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10);
    }

    /**
     * @param int $post_id
     * @param \WP_Post $post
     */
    public function cleanup_deleted_lesson($post_id, $post = null)
    {
        if ( ! $post instanceof \WP_Post || $post->post_type != self::LESSON) return;

        $course = new Course($post->post_parent);

        if ($course->exists()) {
            $course->remove_lesson_from_curriculum($post_id);
        }

        Repository::delete_lesson_progress($post_id);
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
