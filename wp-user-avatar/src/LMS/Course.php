<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\Membership\Models\Plan\PlanEntity;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Thin model around a course post.
 */
class Course
{
    const ACCESS_FREE = 'free';
    const ACCESS_REGISTERED = 'registered';
    const ACCESS_PAID = 'paid';

    const META_CURRICULUM = '_ppress_course_curriculum';
    const META_ACCESS = '_ppress_course_access';
    const META_PLANS = '_ppress_course_plans';
    const META_SUBTITLE = '_ppress_course_subtitle';
    const META_LEVEL = '_ppress_course_level';
    const META_INTRO_VIDEO = '_ppress_course_intro_video';
    const META_SEQUENTIAL = '_ppress_course_sequential';
    const META_WHAT_YOU_LEARN = '_ppress_course_outcomes';

    /** @var \WP_Post|null */
    public $post;

    public $id = 0;

    /** @var array per-instance cache of get_lessons() results */
    private $lessons_cache = [];

    public function __construct($course)
    {
        $post = get_post($course);

        if ($post instanceof \WP_Post && $post->post_type == PostTypes::COURSE) {
            $this->post = $post;
            $this->id   = (int)$post->ID;
        }
    }

    public function exists()
    {
        return $this->id > 0;
    }

    public function get_id()
    {
        return $this->id;
    }

    public function get_title()
    {
        return $this->exists() ? get_the_title($this->post) : '';
    }

    public function get_permalink()
    {
        return $this->exists() ? get_permalink($this->post) : '';
    }

    public function get_builder_url()
    {
        return add_query_arg(['view' => 'builder', 'id' => $this->id], PPRESS_LMS_COURSES_SETTINGS_PAGE);
    }

    public function is_published()
    {
        return $this->exists() && $this->post->post_status == 'publish';
    }

    public function get_subtitle()
    {
        return (string)get_post_meta($this->id, self::META_SUBTITLE, true);
    }

    public function get_level()
    {
        return (string)get_post_meta($this->id, self::META_LEVEL, true);
    }

    public static function levels()
    {
        return apply_filters('ppress_lms_course_levels', [
            ''             => esc_html__('All levels', 'wp-user-avatar'),
            'beginner'     => esc_html__('Beginner', 'wp-user-avatar'),
            'intermediate' => esc_html__('Intermediate', 'wp-user-avatar'),
            'advanced'     => esc_html__('Advanced', 'wp-user-avatar'),
        ]);
    }

    public function get_level_label()
    {
        return self::levels()[$this->get_level()] ?? '';
    }

    public function get_intro_video()
    {
        return (string)get_post_meta($this->id, self::META_INTRO_VIDEO, true);
    }

    /**
     * @return string[] list of learning outcomes.
     */
    public function get_outcomes()
    {
        $val = get_post_meta($this->id, self::META_WHAT_YOU_LEARN, true);

        return is_array($val) ? array_values(array_filter(array_map('strval', $val))) : [];
    }

    public function is_sequential()
    {
        return get_post_meta($this->id, self::META_SEQUENTIAL, true) == 'yes';
    }

    public function get_access_type()
    {
        $val = get_post_meta($this->id, self::META_ACCESS, true);

        return in_array($val, [self::ACCESS_FREE, self::ACCESS_REGISTERED, self::ACCESS_PAID], true) ? $val : self::ACCESS_PAID;
    }

    /**
     * @return int[]
     */
    public function get_plan_ids()
    {
        $val = get_post_meta($this->id, self::META_PLANS, true);

        return is_array($val) ? array_values(array_unique(array_filter(array_map('absint', $val)))) : [];
    }

    /**
     * Active plans that grant access to this course.
     *
     * @return PlanEntity[]
     */
    public function get_plans()
    {
        $plans = [];

        foreach ($this->get_plan_ids() as $plan_id) {
            $plan = ppress_get_plan($plan_id);
            if ($plan->exists() && $plan->is_active()) {
                $plans[] = $plan;
            }
        }

        return $plans;
    }

    /**
     * @return PlanEntity|false the cheapest active plan granting access to this course.
     */
    public function get_primary_plan()
    {
        $plans = $this->get_plans();

        if (empty($plans)) return false;

        usort($plans, function ($a, $b) {
            return (float)$a->get_price() <=> (float)$b->get_price();
        });

        return apply_filters('ppress_lms_course_primary_plan', $plans[0], $this);
    }

    /**
     * Curriculum as stored: list of sections each holding ordered lesson IDs. Lessons that no longer exist are dropped.
     *
     * @return array [['id' => 'sec_xyz', 'title' => 'Section', 'lessons' => [12, 13]]]
     */
    public function get_curriculum()
    {
        $curriculum = get_post_meta($this->id, self::META_CURRICULUM, true);

        if ( ! is_array($curriculum)) $curriculum = [];

        $valid_ids = wp_list_pluck(self::get_all_lesson_posts($this->id), 'ID');
        $valid_ids = array_map('intval', $valid_ids);

        $seen = [];

        $sections = [];

        foreach ($curriculum as $section) {

            $lessons = [];

            foreach ((array)($section['lessons'] ?? []) as $lesson_id) {
                $lesson_id = (int)$lesson_id;
                if (in_array($lesson_id, $valid_ids, true) && ! isset($seen[$lesson_id])) {
                    $lessons[]        = $lesson_id;
                    $seen[$lesson_id] = true;
                }
            }

            // settings added to sections by LMS modules (e.g. drip schedules) are kept as stored.
            $extra = array_diff_key((array)$section, ['id' => '', 'title' => '', 'lessons' => '']);

            $sections[] = [
                'id'      => sanitize_key($section['id'] ?? '') ?: self::generate_section_id(),
                'title'   => (string)($section['title'] ?? ''),
                'lessons' => $lessons
            ] + $extra;
        }

        // lessons attached to the course but missing from the curriculum (e.g. created in the block editor) go last.
        $orphans = array_values(array_diff($valid_ids, array_keys($seen)));

        if ( ! empty($orphans)) {

            if (empty($sections)) {
                $sections[] = ['id' => self::generate_section_id(), 'title' => esc_html__('Lessons', 'wp-user-avatar'), 'lessons' => []];
            }

            $last                       = count($sections) - 1;
            $sections[$last]['lessons'] = array_merge($sections[$last]['lessons'], $orphans);
        }

        return $sections;
    }

    public function save_curriculum($sections)
    {
        $clean = [];

        foreach ((array)$sections as $section) {
            $clean[] = apply_filters('ppress_lms_sanitize_curriculum_section', [
                'id'      => sanitize_key($section['id'] ?? '') ?: self::generate_section_id(),
                'title'   => sanitize_text_field((string)($section['title'] ?? '')),
                'lessons' => array_values(array_filter(array_map('absint', (array)($section['lessons'] ?? []))))
            ], (array)$section);
        }

        // update_post_meta() unslashes its value; slash it so backslashes in section titles survive.
        update_post_meta($this->id, self::META_CURRICULUM, wp_slash($clean));

        $this->lessons_cache = [];

        // keep menu_order in sync so lessons sort correctly anywhere WordPress lists them.
        $order = 0;
        foreach ($clean as $section) {
            foreach ($section['lessons'] as $lesson_id) {
                $order++;
                if (get_post_field('menu_order', $lesson_id) != $order) {
                    wp_update_post(['ID' => $lesson_id, 'menu_order' => $order]);
                }
            }
        }
    }

    public function remove_lesson_from_curriculum($lesson_id)
    {
        $curriculum = get_post_meta($this->id, self::META_CURRICULUM, true);

        if ( ! is_array($curriculum)) return;

        foreach ($curriculum as $index => $section) {
            $curriculum[$index]['lessons'] = array_values(array_diff(array_map('intval', (array)($section['lessons'] ?? [])), [(int)$lesson_id]));
        }

        update_post_meta($this->id, self::META_CURRICULUM, wp_slash($curriculum));
    }

    public static function generate_section_id()
    {
        return 'sec_' . strtolower(wp_generate_password(8, false));
    }

    /**
     * @param int $course_id
     * @param string[] $statuses
     *
     * @return \WP_Post[]
     */
    public static function get_all_lesson_posts($course_id, $statuses = ['publish', 'draft', 'pending', 'private', 'future'])
    {
        if (empty($course_id)) return [];

        return get_posts([
            'post_type'        => PostTypes::LESSON,
            'post_parent'      => (int)$course_id,
            'post_status'      => $statuses,
            'posts_per_page'   => -1,
            'orderby'          => 'menu_order',
            'order'            => 'ASC',
            'suppress_filters' => true,
            'no_found_rows'    => true
        ]);
    }

    /**
     * Ordered list of the course's lessons that students can see.
     *
     * @param bool $include_drafts
     *
     * @return Lesson[]
     */
    public function get_lessons($include_drafts = false)
    {
        $cache_key = $include_drafts ? 'all' : 'published';

        if (isset($this->lessons_cache[$cache_key])) return $this->lessons_cache[$cache_key];

        $lessons = [];

        foreach ($this->get_curriculum() as $section) {
            foreach ($section['lessons'] as $lesson_id) {
                $lesson = new Lesson($lesson_id);
                if ( ! $lesson->exists()) continue;
                if ( ! $include_drafts && ! $lesson->is_visible_to_students()) continue;
                $lessons[] = $lesson;
            }
        }

        $this->lessons_cache[$cache_key] = $lessons;

        return $lessons;
    }

    /**
     * Curriculum with Lesson objects in place of IDs; unpublished lessons, quizzes without questions and empty sections removed.
     *
     * @return array
     */
    public function get_public_curriculum()
    {
        $sections = [];

        foreach ($this->get_curriculum() as $section) {

            $lessons = [];

            foreach ($section['lessons'] as $lesson_id) {
                $lesson = new Lesson($lesson_id);
                if ($lesson->exists() && $lesson->is_visible_to_students()) {
                    $lessons[] = $lesson;
                }
            }

            if (empty($lessons)) continue;

            $section['lessons'] = $lessons;
            $sections[]         = $section;
        }

        return $sections;
    }

    /**
     * @return int[]
     */
    public function get_lesson_ids()
    {
        return array_map(function (Lesson $lesson) {
            return $lesson->get_id();
        }, $this->get_lessons());
    }

    public function get_lesson_count()
    {
        return count($this->get_lessons());
    }

    /**
     * @return int total duration in minutes.
     */
    public function get_total_duration()
    {
        $total = 0;

        foreach ($this->get_lessons() as $lesson) {
            $total += $lesson->get_duration();
        }

        return $total;
    }

    /**
     * @return Lesson|false
     */
    public function get_first_lesson()
    {
        $lessons = $this->get_lessons();

        return ! empty($lessons) ? $lessons[0] : false;
    }

    /**
     * @param int $lesson_id
     * @param int $direction -1 for previous, 1 for next.
     *
     * @return Lesson|false
     */
    public function get_adjacent_lesson($lesson_id, $direction = 1)
    {
        $ids   = $this->get_lesson_ids();
        $index = array_search((int)$lesson_id, $ids, true);

        if ($index === false) return false;

        $target = $index + $direction;

        return isset($ids[$target]) ? new Lesson($ids[$target]) : false;
    }

    /**
     * The main instructor: the course author.
     *
     * @return \WP_User|false
     */
    public function get_instructor()
    {
        return $this->exists() ? get_userdata($this->post->post_author) : false;
    }

    /**
     * Everyone teaching the course, main instructor first.
     *
     * @return \WP_User[]
     */
    public function get_instructors()
    {
        $main = $this->get_instructor();

        return apply_filters('ppress_lms_course_instructors', $main ? [$main] : [], $this);
    }

    public function get_thumbnail_url($size = 'large')
    {
        return $this->exists() ? (string)get_the_post_thumbnail_url($this->post, $size) : '';
    }

    public function get_excerpt()
    {
        if ( ! $this->exists()) return '';

        if ( ! empty($this->post->post_excerpt)) return $this->post->post_excerpt;

        if ( ! empty($this->get_subtitle())) return $this->get_subtitle();

        return wp_trim_words(wp_strip_all_tags(strip_shortcodes($this->post->post_content)), 25);
    }

    public function get_student_count()
    {
        return Repository::count_enrollments($this->id);
    }

    /**
     * @param string $status
     *
     * @return Course[]
     */
    public static function all($status = 'publish', $args = [])
    {
        $posts = get_posts(array_merge([
            'post_type'      => PostTypes::COURSE,
            'post_status'    => $status,
            'posts_per_page' => -1,
            'orderby'        => 'menu_order date',
            'order'          => 'DESC',
        ], $args));

        return array_map(function ($post) {
            return new self($post);
        }, $posts);
    }

    /**
     * IDs of courses a plan grants access to.
     *
     * @param int $plan_id
     *
     * @return int[]
     */
    public static function get_course_ids_by_plan($plan_id)
    {
        $plan_id = absint($plan_id);

        $ids = [];

        foreach (self::all(['publish', 'draft', 'private', 'pending', 'future']) as $course) {
            if (in_array($plan_id, $course->get_plan_ids(), true)) {
                $ids[] = $course->get_id();
            }
        }

        return $ids;
    }
}
