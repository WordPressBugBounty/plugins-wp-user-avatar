<?php

namespace ProfilePress\Core\LMS\CourseTools;

use ProfilePress\Core\LMS\AccessRules\AccessRules;
use ProfilePress\Core\LMS\Certificates\Certificates;
use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\Downloads\Downloads;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\VideoProgress\VideoProgress;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a course (details, settings, sections and lessons) into a portable array and back. Used to export and import
 * courses as JSON files and to duplicate courses.
 *
 * Only known settings are exported, and every value goes through its sanitizer on import, so an imported file can't
 * write arbitrary meta. Plans, prerequisites and the course image refer to IDs on the site the course came from; they
 * are restored when duplicating or importing on the same site, and dropped otherwise.
 */
class CourseExporter
{
    const FORMAT = 'profilepress-course';
    const VERSION = 1;

    /**
     * Course meta keys that are exported, with their sanitizers.
     *
     * @return callable[]
     */
    public static function course_meta_keys()
    {
        $yes_no = function ($value) {
            return $value == 'yes' ? 'yes' : 'no';
        };

        return apply_filters('ppress_lms_export_course_meta_keys', [
            Course::META_SUBTITLE                => 'sanitize_text_field',
            Course::META_LEVEL                   => function ($value) {
                $value = sanitize_key($value);

                return array_key_exists($value, Course::levels()) ? $value : '';
            },
            Course::META_INTRO_VIDEO             => 'esc_url_raw',
            Course::META_WHAT_YOU_LEARN          => function ($value) {
                return array_values(array_filter(array_map('sanitize_text_field', (array)$value)));
            },
            Course::META_SEQUENTIAL              => $yes_no,
            Course::META_ACCESS                  => function ($value) {
                return in_array($value, [Course::ACCESS_FREE, Course::ACCESS_REGISTERED, Course::ACCESS_PAID], true) ? $value : Course::ACCESS_PAID;
            },
            Certificates::META_COURSE_ENABLED    => $yes_no,
            AccessRules::META_ACCESS_DAYS        => 'absint',
            AccessRules::META_START_DATE         => [AccessRules::class, 'sanitize_date'],
        ]);
    }

    /**
     * Course meta keys holding IDs of other objects on the site.
     *
     * @return callable[]
     */
    public static function course_site_meta_keys()
    {
        $ids = function ($value) {
            return array_values(array_filter(array_map('absint', (array)$value)));
        };

        return apply_filters('ppress_lms_export_course_site_meta_keys', [
            Course::META_PLANS               => $ids,
            AccessRules::META_PREREQUISITES  => $ids,
        ]);
    }

    /**
     * @return callable[]
     */
    public static function lesson_meta_keys()
    {
        $yes_no = function ($value) {
            return $value == 'yes' ? 'yes' : 'no';
        };

        return apply_filters('ppress_lms_export_lesson_meta_keys', [
            Lesson::META_TYPE                  => function ($value) {
                return array_key_exists($value, Lesson::types()) ? $value : Lesson::TYPE_TEXT;
            },
            Lesson::META_VIDEO                 => 'esc_url_raw',
            Lesson::META_DURATION              => 'absint',
            Lesson::META_PREVIEW               => $yes_no,
            Lesson::META_DRIP_DAYS             => 'absint',
            Lesson::META_ATTACHMENTS           => [Downloads::class, 'sanitize_attachments'],
            Lesson::META_QUIZ                  => [Lesson::class, 'sanitize_quiz'],
            VideoProgress::META_AUTOCOMPLETE   => $yes_no,
        ]);
    }

    /**
     * @return array
     */
    public static function export(Course $course)
    {
        $meta = [];

        foreach (array_keys(self::course_meta_keys() + self::course_site_meta_keys()) as $key) {
            if (metadata_exists('post', $course->get_id(), $key)) {
                $meta[$key] = get_post_meta($course->get_id(), $key, true);
            }
        }

        $thumbnail_id = (int)get_post_thumbnail_id($course->get_id());

        $sections = [];

        foreach ($course->get_curriculum() as $section) {

            $lessons = [];

            foreach ($section['lessons'] as $lesson_id) {

                $lesson = new Lesson($lesson_id);

                if ( ! $lesson->exists()) continue;

                $lesson_meta = [];

                foreach (array_keys(self::lesson_meta_keys()) as $key) {
                    if (metadata_exists('post', $lesson_id, $key)) {
                        $lesson_meta[$key] = get_post_meta($lesson_id, $key, true);
                    }
                }

                $lessons[] = [
                    'title'          => $lesson->post->post_title,
                    'slug'           => $lesson->post->post_name,
                    'content'        => $lesson->post->post_content,
                    'excerpt'        => $lesson->post->post_excerpt,
                    'status'         => $lesson->post->post_status,
                    'comment_status' => $lesson->post->comment_status,
                    'meta'           => $lesson_meta,
                ];
            }

            // sections can carry settings added by modules.
            $sections[] = array_diff_key($section, ['id' => '', 'lessons' => '']) + ['lessons' => $lessons];
        }

        return apply_filters('ppress_lms_course_export', [
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'site'        => home_url(),
            'exported_at' => gmdate('c'),
            'course'      => [
                'title'        => $course->post->post_title,
                'slug'         => $course->post->post_name,
                'content'      => $course->post->post_content,
                'excerpt'      => $course->post->post_excerpt,
                'thumbnail_id' => $thumbnail_id,
                'thumbnail'    => $thumbnail_id ? wp_get_attachment_url($thumbnail_id) : '',
                'categories'   => wp_get_object_terms($course->get_id(), PostTypes::COURSE_CATEGORY, ['fields' => 'names']),
                'meta'         => $meta,
            ],
            'sections'    => $sections,
        ], $course);
    }

    /**
     * Creates a course from exported data.
     *
     * @param array $data
     * @param array $args title: overrides the title. status: course status (default draft).
     *                    same_site: restore plans, prerequisites and the course image (default: when exported here).
     *                    slugs: keep the exported URL slugs (default true).
     *
     * @return Course|\WP_Error
     */
    public static function import($data, $args = [])
    {
        if ( ! is_array($data) || ($data['format'] ?? '') !== self::FORMAT || empty($data['course']) || ! is_array($data['course'])) {
            return new \WP_Error('invalid_file', esc_html__('This isn’t a ProfilePress course export file.', 'wp-user-avatar'));
        }

        $args = wp_parse_args($args, [
            'title'     => null,
            'status'    => 'draft',
            'same_site' => untrailingslashit((string)($data['site'] ?? '')) === untrailingslashit(home_url()),
            'slugs'     => true,
        ]);

        $source = $data['course'];

        $title = is_null($args['title']) ? sanitize_text_field($source['title'] ?? '') : $args['title'];

        // wp_insert_post() applies kses to content for users who can't post unfiltered HTML.
        $course_id = wp_insert_post(wp_slash([
            'post_type'    => PostTypes::COURSE,
            'post_status'  => in_array($args['status'], ['draft', 'publish', 'private'], true) ? $args['status'] : 'draft',
            'post_title'   => $title !== '' ? $title : esc_html__('Untitled course', 'wp-user-avatar'),
            'post_name'    => $args['slugs'] ? sanitize_title($source['slug'] ?? '') : '',
            'post_content' => (string)($source['content'] ?? ''),
            'post_excerpt' => sanitize_textarea_field($source['excerpt'] ?? ''),
            'post_author'  => get_current_user_id(),
        ]), true);

        if (is_wp_error($course_id)) return $course_id;

        $meta = (array)($source['meta'] ?? []);

        // plans and prerequisites decide who gets access, so only site managers bring them along. The file's "site"
        // can be forged, so it only tells managers whether the IDs mean anything here.
        $is_manager = current_user_can(PostTypes::manage_capability());
        $sanitizers = self::course_meta_keys() + ($args['same_site'] && $is_manager ? self::course_site_meta_keys() : []);

        foreach ($sanitizers as $key => $sanitizer) {
            if (array_key_exists($key, $meta)) {
                $value = self::sanitize_value($sanitizer, $meta[$key]);
                if ( ! is_null($value)) update_post_meta($course_id, $key, wp_slash($value));
            }
        }

        $thumbnail_id = $args['same_site'] ? absint($source['thumbnail_id'] ?? 0) : 0;


        if ( ! $thumbnail_id && ! empty($source['thumbnail']) && is_string($source['thumbnail'])) {
            $thumbnail_id = attachment_url_to_postid($source['thumbnail']);
        }

        // instructors only see their own media, so they may only use their own images.
        if ($thumbnail_id && ! $is_manager && ! Downloads::can_use_attachment(get_current_user_id(), $thumbnail_id)) $thumbnail_id = 0;

        if ($thumbnail_id && wp_attachment_is_image($thumbnail_id)) {
            set_post_thumbnail($course_id, $thumbnail_id);
        }

        self::import_categories($course_id, (array)($source['categories'] ?? []));

        $curriculum = [];

        foreach ((array)($data['sections'] ?? []) as $section) {

            if ( ! is_array($section)) continue;

            $lesson_ids = [];

            foreach ((array)($section['lessons'] ?? []) as $lesson) {
                $lesson_id = self::import_lesson($course_id, $lesson, $args['slugs'], $args['same_site']);
                if ($lesson_id) $lesson_ids[] = $lesson_id;
            }

            // section settings are sanitized by save_curriculum() and the ppress_lms_sanitize_curriculum_section filter.
            unset($section['id']);
            $section['title']   = (string)($section['title'] ?? '');
            $section['lessons'] = $lesson_ids;
            $curriculum[]       = $section;
        }

        $course = new Course($course_id);
        $course->save_curriculum($curriculum);

        do_action('ppress_lms_course_imported', $course_id, $data, $args);

        return new Course($course_id);
    }

    private static function import_lesson($course_id, $lesson, $keep_slug = true, $same_site = true)
    {
        if ( ! is_array($lesson)) return 0;

        $status = in_array($lesson['status'] ?? '', ['publish', 'draft', 'private'], true) ? $lesson['status'] : 'draft';

        $lesson_id = wp_insert_post(wp_slash([
            'post_type'      => PostTypes::LESSON,
            'post_status'    => $status,
            'post_parent'    => $course_id,
            'post_author'    => get_current_user_id(),
            'post_title'     => sanitize_text_field($lesson['title'] ?? '') ?: esc_html__('Untitled lesson', 'wp-user-avatar'),
            'post_name'      => $keep_slug ? sanitize_title($lesson['slug'] ?? '') : '',
            'post_content'   => (string)($lesson['content'] ?? ''),
            'post_excerpt'   => sanitize_textarea_field($lesson['excerpt'] ?? ''),
            'comment_status' => ($lesson['comment_status'] ?? '') == 'open' ? 'open' : 'closed',
        ]), true);

        if (is_wp_error($lesson_id)) return 0;

        $meta = (array)($lesson['meta'] ?? []);

        // Media Library IDs from another site would point at unrelated files here; keep only the file URLs.
        if ( ! $same_site && ! empty($meta[Lesson::META_ATTACHMENTS]) && is_array($meta[Lesson::META_ATTACHMENTS])) {
            $meta[Lesson::META_ATTACHMENTS] = array_map(function ($item) {
                return is_array($item) ? array_merge($item, ['id' => 0]) : $item;
            }, $meta[Lesson::META_ATTACHMENTS]);
        }

        foreach (self::lesson_meta_keys() as $key => $sanitizer) {
            if (array_key_exists($key, $meta)) {
                $value = self::sanitize_value($sanitizer, $meta[$key]);
                if ( ! is_null($value)) update_post_meta($lesson_id, $key, wp_slash($value));
            }
        }

        return (int)$lesson_id;
    }

    /**
     * Runs a sanitizer on an imported value. A value of the wrong shape (e.g. an array where text belongs) is skipped
     * rather than stopping the import halfway.
     *
     * @return mixed|null null to skip.
     */
    private static function sanitize_value($sanitizer, $value)
    {
        try {
            return call_user_func($sanitizer, $value);
        } catch (\TypeError $e) {
            return null;
        }
    }

    /**
     * Assigns categories by name. Missing categories are created when the user can manage them.
     */
    private static function import_categories($course_id, $names)
    {
        $term_ids = [];

        foreach (array_filter(array_map('sanitize_text_field', $names)) as $name) {

            $term = term_exists($name, PostTypes::COURSE_CATEGORY);

            if ( ! $term && current_user_can(get_taxonomy(PostTypes::COURSE_CATEGORY)->cap->manage_terms)) {
                $term = wp_insert_term($name, PostTypes::COURSE_CATEGORY);
            }

            if ($term && ! is_wp_error($term)) {
                $term_ids[] = (int)$term['term_id'];
            }
        }

        if ( ! empty($term_ids)) {
            wp_set_object_terms($course_id, $term_ids, PostTypes::COURSE_CATEGORY);
        }
    }

    /**
     * Copies a course with its lessons and settings. Students, progress and reviews aren't copied.
     *
     * @return Course|\WP_Error
     */
    public static function duplicate(Course $course)
    {
        return self::import(self::export($course), [
            /* translators: %s: course title */
            'title'     => sprintf(__('%s (copy)', 'wp-user-avatar'), $course->post->post_title),
            'status'    => 'draft',
            'same_site' => true,
            // new slugs from the titles, instead of "my-course-2".
            'slugs'     => false,
            // modules copy settings that never go in an export file.
            'duplicate_of' => $course->get_id(),
        ]);
    }
}
