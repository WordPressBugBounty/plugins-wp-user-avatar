<?php

namespace ProfilePress\Core\LMS\VideoProgress;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Ajax;
use ProfilePress\Core\LMS\Frontend;
use ProfilePress\Core\LMS\Lesson;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\UserMeta;
use ProfilePress\Core\RegisterScripts;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Tracks how much of a lesson video each student has watched.
 *
 * - Resumes playback where the student left off.
 * - Completes the lesson automatically when the video ends.
 * - Optionally requires watching a share of the video before the lesson can be completed.
 *
 * Works with YouTube and Vimeo embeds (through their postMessage APIs) and self-hosted videos.
 */
class VideoProgress
{
    const META_AUTOCOMPLETE = '_ppress_lesson_video_autocomplete';

    const USER_META_PREFIX = '_ppress_lms_video_';

    public function __construct()
    {
        add_action('ppress_lms_builder_lesson_main_fields', [$this, 'builder_fields']);
        add_filter('ppress_lms_lesson_builder_data', [$this, 'builder_data'], 10, 2);
        add_action('ppress_lms_lesson_saved', [$this, 'save_builder_fields'], 10, 2);

        add_filter('ppress_lms_video_embed', [$this, 'enable_player_api'], 10, 2);
        add_action('wp_enqueue_scripts', [$this, 'enqueue'], 30);

        add_action('wp_ajax_ppress_lms_video_progress', [$this, 'save_progress']);
    }

    public static function autocomplete_enabled(Lesson $lesson)
    {
        return get_post_meta($lesson->get_id(), self::META_AUTOCOMPLETE, true) != 'no';
    }

    /**
     * @return array ['position' => float, 'played' => float, 'duration' => float, 'updated' => int]
     */
    public static function get_user_progress($user_id, $lesson_id)
    {
        $data = UserMeta::get($user_id, self::USER_META_PREFIX . $lesson_id, true);

        return wp_parse_args(is_array($data) ? $data : [], ['position' => 0, 'played' => 0, 'duration' => 0, 'updated' => 0]);
    }

    /**
     * Length in seconds of a lesson video uploaded to the Media Library, 0 when unknown (e.g. YouTube or Vimeo).
     */
    public static function known_duration(Lesson $lesson)
    {
        $url = $lesson->get_video_url();

        if ($url === '') return 0;

        $id   = attachment_url_to_postid($url);
        $meta = $id ? wp_get_attachment_metadata($id) : false;

        return is_array($meta) && ! empty($meta['length']) ? (float)$meta['length'] : 0;
    }

    public static function watched_percent($progress)
    {
        if (empty($progress['duration'])) return 0;

        return (int)min(100, floor($progress['played'] / $progress['duration'] * 100));
    }

    /** ---------------------------------- Builder ---------------------------------- */

    public function builder_fields()
    {
        ?>
        <div class="plb-video-progress-fields" data-plb-show-for="video">
            <label class="plb-toggle plb-toggle-sm">
                <input type="checkbox" data-plb-extra="video_autocomplete" value="yes">
                <span class="plb-toggle-ui"></span>
                <span>
                    <strong><?php esc_html_e('Complete the lesson when the video ends', 'wp-user-avatar'); ?></strong>
                    <span class="description"><?php esc_html_e('Students resume where they left off, and the lesson is marked complete when they finish the video.', 'wp-user-avatar'); ?></span>
                </span>
            </label>
        </div>
        <?php
    }

    public function builder_data($data, Lesson $lesson)
    {
        $data['video_autocomplete'] = self::autocomplete_enabled($lesson) ? 'yes' : 'no';

        return $data;
    }

    public function save_builder_fields($lesson_id, $data)
    {
        $extra = isset($data['extra']) && is_array($data['extra']) ? $data['extra'] : null;

        if (is_null($extra)) return;

        if (isset($extra['video_autocomplete'])) {
            update_post_meta($lesson_id, self::META_AUTOCOMPLETE, $extra['video_autocomplete'] == 'yes' ? 'yes' : 'no');
        }
    }

    /** ---------------------------------- Frontend ---------------------------------- */

    /**
     * The YouTube player only reports playback through postMessage when enablejsapi=1 is set.
     */
    public function enable_player_api($html, $url)
    {
        return preg_replace_callback('#<iframe([^>]+)src=(["\'])([^"\']+)\2#i', function ($m) {

            $src = html_entity_decode($m[3]);

            if (preg_match('#youtube(-nocookie)?\.com/embed/#i', $src)) {
                $src = add_query_arg(['enablejsapi' => 1, 'origin' => rawurlencode(home_url())], $src);
            } elseif (preg_match('#player\.vimeo\.com/video/#i', $src)) {
                $src = add_query_arg(['api' => 1], $src);
            } else {
                return $m[0];
            }

            return '<iframe' . $m[1] . 'src=' . $m[2] . esc_url($src) . $m[2];

        }, $html);
    }

    public function enqueue()
    {
        if ( ! is_singular(PostTypes::LESSON) || ! is_user_logged_in()) return;

        $lesson = new Lesson(get_queried_object_id());

        if ( ! $lesson->exists() || $lesson->get_video_url() === '') return;

        $user_id = get_current_user_id();
        $course  = $lesson->get_course();

        // progress is only recorded for students with course access (not free-preview visitors).
        if ( ! Access::can_view_lesson($user_id, $lesson, $course) || ! Access::has_course_access($user_id, $course)) return;

        $progress = self::get_user_progress($user_id, $lesson->get_id());

        $suffix = RegisterScripts::asset_suffix();

        Frontend::register_assets();

        wp_enqueue_script('ppress-lms-video', PPRESS_ASSETS_URL . "/js/lms-video{$suffix}.js", ['ppress-lms'], PPRESS_VERSION_NUMBER, true);

        wp_localize_script('ppress-lms-video', 'ppress_lms_video', [
            'lesson_id'    => $lesson->get_id(),
            'position'     => (float)$progress['position'],
            'played'       => (float)$progress['played'],
            'duration'     => (float)$progress['duration'],
            'autocomplete' => self::autocomplete_enabled($lesson) ? 1 : 0,
            'completed'    => Progress::is_lesson_completed($user_id, $lesson->get_id(), $course->get_id()) ? 1 : 0,
            'i18n'         => [
                'resumed'   => __('Resumed from %s.', 'wp-user-avatar'),
                'restart'   => __('Start over', 'wp-user-avatar'),
                'completed' => __('Lesson complete!', 'wp-user-avatar'),
                'next'      => __('Next lesson', 'wp-user-avatar'),
            ]
        ]);
    }

    /**
     * Records playback. "played" is a delta of seconds actually played since the last report, so seeking ahead
     * doesn't count as watching.
     */
    public function save_progress()
    {
        check_ajax_referer(Ajax::FRONTEND_NONCE, 'nonce');

        $user_id = get_current_user_id();
        $lesson  = new Lesson(absint($_POST['lesson_id'] ?? 0));

        if ( ! $lesson->exists() || ! Access::can_view_lesson($user_id, $lesson) || ! Access::has_course_access($user_id, $lesson->get_course()) || ! Access::lesson_password_ok($user_id, $lesson)) {
            wp_send_json_error(['message' => esc_html__('You do not have access to this lesson.', 'wp-user-avatar')], 403);
        }

        // only lessons with a video are tracked here. Quizzes complete by passing; other requirements (e.g. an
        // assignment's grade) are enforced through ppress_lms_can_complete_lesson below.
        if ($lesson->get_video_url() === '' || $lesson->is_quiz()) {
            wp_send_json_error(['message' => esc_html__('This lesson has no video.', 'wp-user-avatar')], 400);
        }

        $progress = self::get_user_progress($user_id, $lesson->get_id());
        $now      = time();

        $duration = (float)($_POST['duration'] ?? 0);
        $position = (float)($_POST['position'] ?? 0);
        $delta    = max(0, (float)($_POST['played'] ?? 0));

        // a client can't report more playback than has elapsed (allowing for 2x speed and request latency).
        $limit = $progress['updated'] ? ($now - $progress['updated']) * 2 + 5 : 30;
        $delta = min($delta, $limit);

        // the duration decides the watched percentage, so it's taken from the file when we can read it, and a reported
        // one can only grow (a request claiming a 1-second video mustn't count as fully watched).
        $known = self::known_duration($lesson);

        if ($known > 0) {
            $progress['duration'] = $known;
        } elseif ($duration > 0 && $duration < 24 * HOUR_IN_SECONDS) {
            $progress['duration'] = max((float)$progress['duration'], $duration);
        }

        if ($progress['duration'] > 0) {
            $progress['position'] = max(0, min($position, $progress['duration']));
            $progress['played']   = min($progress['duration'], $progress['played'] + $delta);
        }

        $progress['updated'] = $now;

        UserMeta::update($user_id, self::USER_META_PREFIX . $lesson->get_id(), $progress);

        $watched  = self::watched_percent($progress);
        $response = ['watched' => $watched, 'completed' => false];

        $course = $lesson->get_course();

        if (($_POST['ended'] ?? '') == 'yes' && self::autocomplete_enabled($lesson)) {

            // the same completion rules as the "Mark complete" button (e.g. modules adding requirements).
            $can_complete = apply_filters('ppress_lms_can_complete_lesson', true, $user_id, $lesson);

            if (is_wp_error($can_complete)) {
                $response['message'] = $can_complete->get_error_message();
                wp_send_json_success($response);
            }

            if ( ! Progress::is_lesson_completed($user_id, $lesson->get_id(), $course->get_id())) {
                Progress::mark_complete($user_id, $lesson);
            }

            $next = $course->get_adjacent_lesson($lesson->get_id());

            $response['completed'] = true;
            $response['progress']  = Progress::get_course_progress($user_id, $course);
            $response['next_url']  = $next ? $next->get_permalink() : '';
        }

        wp_send_json_success($response);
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
