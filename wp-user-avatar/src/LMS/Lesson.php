<?php

namespace ProfilePress\Core\LMS;

use ProfilePress\Core\LMS\Quizzes\Quiz;

if ( ! defined('ABSPATH')) {
    exit;
}

class Lesson
{
    const TYPE_TEXT = 'text';
    const TYPE_VIDEO = 'video';
    const TYPE_QUIZ = 'quiz';

    const META_TYPE = '_ppress_lesson_type';
    const META_VIDEO = '_ppress_lesson_video';
    const META_DURATION = '_ppress_lesson_duration';
    const META_PREVIEW = '_ppress_lesson_preview';
    const META_DRIP_DAYS = '_ppress_lesson_drip_days';
    const META_ATTACHMENTS = '_ppress_lesson_attachments';
    const META_QUIZ = '_ppress_lesson_quiz';

    /** @var \WP_Post|null */
    public $post;

    public $id = 0;

    public function __construct($lesson)
    {
        $post = get_post($lesson);

        if ($post instanceof \WP_Post && $post->post_type == PostTypes::LESSON) {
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

    public function is_published()
    {
        return $this->exists() && $this->post->post_status == 'publish';
    }

    public function get_course_id()
    {
        return $this->exists() ? (int)$this->post->post_parent : 0;
    }

    /**
     * @return Course
     */
    public function get_course()
    {
        return new Course($this->get_course_id());
    }

    public static function types()
    {
        return apply_filters('ppress_lms_lesson_types', [
            self::TYPE_TEXT  => esc_html__('Text', 'wp-user-avatar'),
            self::TYPE_VIDEO => esc_html__('Video', 'wp-user-avatar'),
            self::TYPE_QUIZ  => esc_html__('Quiz', 'wp-user-avatar'),
        ]);
    }

    public function get_type()
    {
        $type = get_post_meta($this->id, self::META_TYPE, true);

        return array_key_exists($type, self::types()) ? $type : self::TYPE_TEXT;
    }

    /**
     * Whether the lesson uses a lesson type or quiz question type that no running module registers, e.g. an assignment
     * while the Advanced Courses add-on is turned off. Students can't open it until the module is back, and saving it
     * in the builder keeps what the module stored.
     */
    public function is_unavailable()
    {
        $stored = (string)get_post_meta($this->id, self::META_TYPE, true);

        if ($stored !== '' && ! array_key_exists($stored, self::types())) return true;

        if ( ! $this->is_quiz()) return false;

        $types = self::question_types();

        foreach ($this->get_quiz()['questions'] as $question) {
            if ( ! array_key_exists($question['type'] ?? '' ?: 'single', $types)) return true;
        }

        return false;
    }

    public function is_quiz()
    {
        return $this->get_type() == self::TYPE_QUIZ;
    }

    /**
     * Students can't complete a quiz with no questions, so such quizzes are hidden from them.
     */
    public function is_visible_to_students()
    {
        return $this->is_published() && ( ! $this->is_quiz() || ! empty($this->get_quiz()['questions']));
    }

    public function get_video_url()
    {
        return (string)get_post_meta($this->id, self::META_VIDEO, true);
    }

    /**
     * @return int duration in minutes.
     */
    public function get_duration()
    {
        return absint(get_post_meta($this->id, self::META_DURATION, true));
    }

    public function is_preview()
    {
        return get_post_meta($this->id, self::META_PREVIEW, true) == 'yes';
    }

    public function get_drip_days()
    {
        return absint(get_post_meta($this->id, self::META_DRIP_DAYS, true));
    }

    /**
     * @return array [['id' => 12, 'url' => '', 'title' => '']]
     */
    public function get_attachments()
    {
        $val = get_post_meta($this->id, self::META_ATTACHMENTS, true);

        if ( ! is_array($val)) return [];

        return array_values(array_filter($val, function ($item) {
            return is_array($item) && ! empty($item['url']);
        }));
    }

    public static function default_quiz()
    {
        return Quiz::defaults();
    }

    /**
     * @return array
     */
    public function get_quiz()
    {
        $val = get_post_meta($this->id, self::META_QUIZ, true);

        if ( ! is_array($val)) $val = [];

        $quiz = wp_parse_args($val, self::default_quiz());

        $quiz['questions'] = array_values(array_filter((array)$quiz['questions'], function ($q) {
            return is_array($q) && ! empty($q['question']);
        }));

        return $quiz;
    }

    public static function question_types()
    {
        return Quiz::question_types();
    }

    /**
     * Sanitizes quiz data coming from the course builder. Expects unslashed input.
     */
    public static function sanitize_quiz($quiz)
    {
        return Quiz::sanitize($quiz);
    }

    /**
     * Number of questions a student answers per attempt (a random subset when the quiz draws from a question bank).
     */
    public function get_quiz_question_count()
    {
        $quiz  = $this->get_quiz();
        $total = count($quiz['questions']);

        return $quiz['random_count'] > 0 ? min($total, (int)$quiz['random_count']) : $total;
    }
}
