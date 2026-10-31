<?php

namespace ProfilePress\Core\LMS\Quizzes;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Quiz engine: question types, sanitization, the student-facing payload and grading.
 *
 * Question structure by type:
 * - single, multiple, truefalse: options => [['text' => '', 'correct' => bool]]
 * - fill_blank: answers => ['accepted answer', ...] (case and surrounding space insensitive)
 * - matching: pairs => [['left' => '', 'right' => '']]
 * - ordering: items => ['first', 'second', ...] in the correct order
 *
 * Every question also has id, type, question (HTML), explanation (HTML) and points.
 *
 * Add-ons can add question types (ppress_lms_quiz_question_types). This class leaves a type it doesn't know to the
 * filters: ppress_lms_sanitize_quiz_question (return false to reject it), ppress_lms_public_quiz_question and
 * ppress_lms_grade_quiz_question. A graded result with 'pending' => true is marked by hand later: the quiz then
 * neither passes nor fails until it is (see QuizAttempts and the WrittenAnswers module).
 */
class Quiz
{
    const BUILT_IN_TYPES = ['single', 'multiple', 'truefalse', 'fill_blank', 'matching', 'ordering'];

    public static function defaults()
    {
        return apply_filters('ppress_lms_quiz_defaults', [
            'pass_mark'    => 70,
            'show_answers' => 'yes',
            'allow_retake' => 'yes',
            'random_count' => 0,
            'shuffle'      => 'no',
            'time_limit'   => 0,
            'max_attempts' => 0,
            'questions'    => []
        ]);
    }

    public static function question_types()
    {
        return apply_filters('ppress_lms_quiz_question_types', [
            'single'     => __('Single choice', 'wp-user-avatar'),
            'multiple'   => __('Multiple choice', 'wp-user-avatar'),
            'truefalse'  => __('True / False', 'wp-user-avatar'),
            'fill_blank' => __('Fill in the blank', 'wp-user-avatar'),
            'matching'   => __('Matching', 'wp-user-avatar'),
            'ordering'   => __('Ordering', 'wp-user-avatar'),
        ]);
    }

    /**
     * Plain text that is always escaped on output. sanitize_text_field() encodes "<" as &lt;, so decode it back.
     */
    private static function text($value)
    {
        return wp_specialchars_decode(sanitize_text_field((string)$value), ENT_QUOTES);
    }

    /**
     * kses treats "<" followed by a space or digit as the start of a tag and drops the rest of the text,
     * which mangles questions like "Is 1 < 2?".
     */
    private static function html($value)
    {
        return wp_kses_post(preg_replace('/<(?![a-zA-Z\/!])/', '&lt;', (string)$value));
    }

    /**
     * Sanitizes quiz data from the course builder. Expects unslashed input.
     */
    public static function sanitize($quiz)
    {
        $quiz     = is_array($quiz) ? $quiz : [];
        $defaults = self::defaults();

        $clean = [
            'pass_mark'    => min(100, absint($quiz['pass_mark'] ?? $defaults['pass_mark'])),
            'show_answers' => ($quiz['show_answers'] ?? '') == 'yes' ? 'yes' : 'no',
            'allow_retake' => ($quiz['allow_retake'] ?? '') == 'yes' ? 'yes' : 'no',
            'random_count' => absint($quiz['random_count'] ?? 0),
            'shuffle'      => ($quiz['shuffle'] ?? '') == 'yes' ? 'yes' : 'no',
            'time_limit'   => min(600, absint($quiz['time_limit'] ?? 0)),
            'max_attempts' => absint($quiz['max_attempts'] ?? 0),
            'questions'    => []
        ];

        foreach ((array)($quiz['questions'] ?? []) as $question) {
            $question = self::sanitize_question($question);
            if ($question) $clean['questions'][] = $question;
        }

        return apply_filters('ppress_lms_sanitize_quiz', $clean, $quiz);
    }

    /**
     * @return array|false false when the question is incomplete.
     */
    public static function sanitize_question($question)
    {
        if ( ! is_array($question)) return false;

        $text = self::html($question['question'] ?? '');

        if (trim(wp_strip_all_tags($text)) === '') return false;

        $type = sanitize_key($question['type'] ?? 'single') ?: 'single';

        $clean = [
            'id'          => sanitize_key($question['id'] ?? '') ?: 'q_' . strtolower(wp_generate_password(8, false)),
            'type'        => $type,
            'question'    => $text,
            'points'      => max(1, min(100, absint($question['points'] ?? 1))),
            'explanation' => self::html($question['explanation'] ?? ''),
        ];

        // a type whose module is turned off: kept as it is (its fields sanitized as text), so nothing is lost when the
        // quiz is saved meanwhile. The quiz is closed to students until the module is back (Lesson::is_unavailable()).
        if ( ! array_key_exists($type, self::question_types())) {
            return $clean + self::sanitize_unknown_fields(array_diff_key($question, $clean));
        }

        // a type an add-on registered: its sanitize filter adds the fields and decides whether the question is complete.
        if ( ! in_array($type, self::BUILT_IN_TYPES, true)) {
            $clean = apply_filters('ppress_lms_sanitize_quiz_question', $clean, $question);

            return is_array($clean) && ! empty($clean) ? $clean : false;
        }

        switch ($type) {
            case 'truefalse':
                $correct_is_true = ($question['answer'] ?? 'true') != 'false';
                if (isset($question['options'][0]['correct']) && ! isset($question['answer'])) {
                    $correct_is_true = ! empty($question['options'][0]['correct']);
                }
                $clean['options'] = [
                    ['text' => __('True', 'wp-user-avatar'), 'correct' => $correct_is_true],
                    ['text' => __('False', 'wp-user-avatar'), 'correct' => ! $correct_is_true],
                ];
                break;

            case 'fill_blank':
                $clean['answers'] = array_values(array_unique(array_filter(array_map(function ($answer) {
                    return trim(self::text($answer));
                }, (array)($question['answers'] ?? [])), 'strlen')));
                if (empty($clean['answers'])) return false;
                break;

            case 'matching':
                $clean['pairs'] = [];
                foreach ((array)($question['pairs'] ?? []) as $pair) {
                    $left  = trim(self::text($pair['left'] ?? ''));
                    $right = trim(self::text($pair['right'] ?? ''));
                    if ($left !== '' && $right !== '') $clean['pairs'][] = ['left' => $left, 'right' => $right];
                }
                if (count($clean['pairs']) < 2) return false;
                break;

            case 'ordering':
                $clean['items'] = array_values(array_filter(array_map(function ($item) {
                    return trim(self::text($item));
                }, (array)($question['items'] ?? [])), 'strlen'));
                if (count($clean['items']) < 2) return false;
                break;

            default:
                $options = [];
                foreach ((array)($question['options'] ?? []) as $option) {
                    $option_text = self::text($option['text'] ?? '');
                    if ($option_text === '') continue;
                    $options[] = ['text' => $option_text, 'correct' => ! empty($option['correct']) && $option['correct'] !== 'false'];
                }

                if ($type == 'single') {
                    // only the first option marked correct counts for single choice questions.
                    $found = false;
                    foreach ($options as $i => $option) {
                        if ($option['correct'] && ! $found) {
                            $found = true;
                        } else {
                            $options[$i]['correct'] = false;
                        }
                    }
                }

                if (empty($options)) return false;

                $clean['options'] = $options;
        }

        return apply_filters('ppress_lms_sanitize_quiz_question', $clean, $question);
    }

    private static function sanitize_unknown_fields($fields, $depth = 0)
    {
        $clean = [];

        foreach ((array)$fields as $key => $value) {
            $key = is_int($key) ? $key : sanitize_key($key);

            if ($key === '') continue;

            if (is_array($value)) {
                if ($depth < 3) $clean[$key] = self::sanitize_unknown_fields($value, $depth + 1);
            } elseif (is_bool($value) || is_int($value) || is_float($value)) {
                $clean[$key] = $value;
            } elseif (is_scalar($value)) {
                $clean[$key] = self::html($value);
            }
        }

        return $clean;
    }

    /**
     * What the student sees for a question: correct answers stripped, choices optionally shuffled. Choices carry
     * their original index as "id" so shuffling never changes grading.
     */
    /**
     * The question as the quiz player gets it, without what reveals the answer.
     *
     * @param array $tokens for matching and ordering: index => the id the player gets for that choice or item (see
     *                      answer_tokens()). Without them the ids are the indexes, which give the answer away.
     */
    public static function public_question($question, $shuffle = false, $tokens = [])
    {
        $public = [
            'id'       => $question['id'],
            'type'     => $question['type'],
            'question' => $question['question'],
            'points'   => (int)($question['points'] ?? 1),
        ];

        $with_ids = function ($texts) use ($tokens) {
            $list = [];
            foreach (array_values($texts) as $index => $text) {
                $list[] = ['id' => $tokens[$index] ?? $index, 'text' => $text];
            }

            return $list;
        };

        switch ($question['type']) {
            case 'fill_blank':
                break;

            case 'matching':
                $public['prompts'] = array_column($question['pairs'], 'left');
                // the right-hand choices are always shuffled, otherwise the answer is the default order.
                $public['choices'] = $with_ids(array_column($question['pairs'], 'right'));
                shuffle($public['choices']);
                break;

            case 'ordering':
                $public['items'] = $with_ids($question['items']);
                // never present the items already in the correct order.
                $tries = 0;
                do {
                    shuffle($public['items']);
                } while (++$tries < 10 && array_column($public['items'], 'id') === self::item_ids($question, $tokens));
                break;

            case 'single':
            case 'multiple':
            case 'truefalse':
                $public['options'] = $with_ids(array_column($question['options'], 'text'));
                if ($shuffle && $question['type'] != 'truefalse') {
                    shuffle($public['options']);
                }
                break;

            // other types are an add-on's: its filter below adds what the player needs.
        }

        return apply_filters('ppress_lms_public_quiz_question', $public, $question);
    }

    /**
     * Random ids for a matching question's choices or an ordering question's items, one set per attempt: the indexes
     * are the answer (choice i matches prompt i, items are stored in order), so the player never gets them.
     *
     * @return int[] index => token, or [] for other question types.
     */
    public static function answer_tokens($question)
    {
        $count = $question['type'] == 'matching' ? count((array)($question['pairs'] ?? [])) : ($question['type'] == 'ordering' ? count((array)($question['items'] ?? [])) : 0);

        $tokens = [];

        while (count($tokens) < $count) {
            $tokens[random_int(100000, 999999999)] = true;
        }

        return array_keys($tokens);
    }

    /**
     * Turns the player's answer for a matching or ordering question back into indexes; unknown ids become -1.
     */
    public static function untokenize_answer($question, $given, $tokens)
    {
        if (empty($tokens) || ! in_array($question['type'], ['matching', 'ordering'], true)) return $given;

        $index_of = array_flip(array_map('intval', $tokens));
        $to_index = function ($id) use ($index_of) {
            return is_scalar($id) && isset($index_of[(int)$id]) ? $index_of[(int)$id] : -1;
        };

        return is_array($given) ? array_map($to_index, $given) : $given;
    }

    /**
     * The ordering items' ids in the correct order.
     */
    private static function item_ids($question, $tokens)
    {
        return array_map(function ($index) use ($tokens) {
            return $tokens[$index] ?? $index;
        }, array_keys(array_values((array)$question['items'])));
    }

    public static function normalize_text($value)
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string)$value));

        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    /**
     * @param array $question
     * @param mixed $given the student's answer as sent by the quiz player.
     *
     * @return array ['correct' => bool, 'given' => mixed, 'expected' => mixed], plus 'pending' => true for an answer that is
     *               marked by hand later.
     */
    public static function grade_question($question, $given)
    {
        // a type an add-on registered grades through the filter below.
        if ( ! in_array($question['type'], self::BUILT_IN_TYPES, true)) {
            return apply_filters('ppress_lms_grade_quiz_question', ['correct' => false, 'given' => $given, 'expected' => null], $question, $given);
        }

        switch ($question['type']) {
            case 'fill_blank':
                $given    = is_scalar($given) ? substr((string)$given, 0, 500) : '';
                $accepted = array_map([__CLASS__, 'normalize_text'], $question['answers']);
                $result   = [
                    'correct'  => $given !== '' && in_array(self::normalize_text($given), $accepted, true),
                    'given'    => $given,
                    'expected' => $question['answers'],
                ];
                break;

            case 'matching':
                // prompt index => chosen choice id; a prompt is matched correctly when its choice id equals its index.
                $given   = is_array($given) ? array_map('intval', $given) : [];
                $correct = true;
                foreach (array_keys($question['pairs']) as $index) {
                    if ( ! isset($given[$index]) || $given[$index] !== $index) {
                        $correct = false;
                        break;
                    }
                }
                $result = [
                    'correct'  => $correct,
                    'given'    => $given,
                    'expected' => array_keys($question['pairs']),
                ];
                break;

            case 'ordering':
                $given  = array_values(array_map('intval', (array)$given));
                $result = [
                    'correct'  => $given === array_keys($question['items']),
                    'given'    => $given,
                    'expected' => array_keys($question['items']),
                ];
                break;

            default:
                $expected = [];
                foreach ($question['options'] as $index => $option) {
                    if ( ! empty($option['correct'])) $expected[] = $index;
                }

                $given = array_values(array_unique(array_map('intval', (array)$given)));
                sort($given);

                $result = [
                    'correct'  => ! empty($expected) && $given === $expected,
                    'given'    => $given,
                    'expected' => $expected,
                ];
        }

        return apply_filters('ppress_lms_grade_quiz_question', $result, $question, $given);
    }

    /**
     * Grades answers against a set of questions, weighting each by its points. Answers marked by hand later ('pending')
     * count towards the maximum but earn nothing yet, and a quiz with any of them doesn't pass until they're marked.
     *
     * @return array ['score' => float, 'correct' => int, 'total' => int, 'points' => int, 'max_points' => int, 'passed' => bool,
     *               'pending' => int answers waiting to be marked, 'pending_points' => int, 'results' => array]
     */
    public static function grade($questions, $answers, $pass_mark)
    {
        $answers = is_array($answers) ? $answers : [];

        $correct        = 0;
        $points         = 0;
        $max_points     = 0;
        $pending        = 0;
        $pending_points = 0;
        $results        = [];

        foreach ($questions as $question) {

            $weight = max(1, (int)($question['points'] ?? 1));
            $max_points += $weight;

            $result = self::grade_question($question, $answers[$question['id']] ?? null);

            if ( ! empty($result['pending'])) {
                $result['correct'] = false;
                $pending++;
                $pending_points += $weight;
            } elseif ($result['correct']) {
                $correct++;
                $points += $weight;
            }

            $result['explanation']     = $question['explanation'] ?? '';
            $result['points']          = $weight;
            $results[$question['id']] = $result;
        }

        $score = $max_points > 0 ? round($points / $max_points * 100, 2) : 0;

        return [
            'score'          => $score,
            'correct'        => $correct,
            'total'          => count($questions),
            'points'         => $points,
            'max_points'     => $max_points,
            'passed'         => ! $pending && $max_points > 0 && $score >= (int)$pass_mark,
            'pending'        => $pending,
            'pending_points' => $pending_points,
            'results'        => $results
        ];
    }
}
