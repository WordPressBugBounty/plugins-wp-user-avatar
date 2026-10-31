<?php

namespace ProfilePress\Core\LMS\Downloads;

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Lesson;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Protects lesson resources (downloadable files).
 *
 * - Resources are linked through ?ppress_lms_download={lesson ID}&file={index}, which checks lesson access with
 *   Access::lesson_access() before streaming the file, so only students who can open the lesson can download it.
 * - Files uploaded from the course builder go to the protected ppress_uploads folder used by digital products
 *   (direct access is denied with .htaccess on Apache; see the digital products notice for Nginx).
 * - Files picked from the regular Media Library are still served through the access check, but their direct URL stays
 *   public. External URLs are redirected to after the access check; they can't be protected.
 */
class Downloads
{
    const QUERY_VAR = 'ppress_lms_download';

    /** the upload type that makes UploadHandler store files in the protected ppress_uploads folder. */
    const PROTECTED_UPLOAD_TYPE = 'ppress_downloadable_plan';

    public function __construct()
    {
        add_action('init', [$this, 'maybe_serve'], 99);
    }

    public static function get_url(Lesson $lesson, $index)
    {
        return add_query_arg([self::QUERY_VAR => $lesson->get_id(), 'file' => absint($index)], home_url('/'));
    }

    /**
     * Whether the file is in the protected ppress_uploads folder.
     */
    public static function is_protected_file($url)
    {
        $uploads = wp_upload_dir();

        return strpos((string)$url, trailingslashit($uploads['baseurl']) . 'ppress_uploads/') === 0;
    }

    /**
     * Cleans lesson resources before they're saved. The download link streams whatever file a resource points to, so a
     * resource may only point to files the person saving it is allowed to use:
     * - a Media Library item they can edit (its URL is taken from the attachment, so ID and URL always match);
     * - another file in the uploads folder only if they manage the site;
     * - any external URL (students are redirected to it).
     *
     * Resources the lesson already has are kept as they are, so a co-instructor saving the lesson doesn't lose files
     * the course owner added.
     *
     * @param array $attachments [['id' => int, 'url' => string, 'title' => string]]
     * @param int|null $user_id defaults to the current user.
     * @param array $existing the lesson's current resources.
     *
     * @return array
     */
    public static function sanitize_attachments($attachments, $user_id = null, $existing = [])
    {
        $user_id = is_null($user_id) ? get_current_user_id() : (int)$user_id;
        $uploads = trailingslashit(wp_upload_dir()['baseurl']);
        $clean   = [];

        $kept = [];
        foreach ((array)$existing as $item) {
            if (is_array($item) && ! empty($item['url'])) $kept[absint($item['id'] ?? 0) . '|' . $item['url']] = true;
        }

        foreach ((array)$attachments as $attachment) {

            if ( ! is_array($attachment) || empty($attachment['url'])) continue;

            $id  = absint($attachment['id'] ?? 0);
            $url = esc_url_raw(trim((string)$attachment['url']));

            if (isset($kept[$id . '|' . $url])) {
                $clean[] = ['id' => $id, 'url' => $url, 'title' => sanitize_text_field($attachment['title'] ?? '')];
                continue;
            }

            if ($id && ! self::can_use_attachment($user_id, $id)) {
                $id = 0;
            }

            if ($id) {
                $url = (string)wp_get_attachment_url($id) ?: $url;
            } elseif (strpos($url, $uploads) === 0 || (self::is_local_url($url) && strpos((string)wp_parse_url($url, PHP_URL_PATH), (string)wp_parse_url($uploads, PHP_URL_PATH)) === 0)) {

                $found = attachment_url_to_postid($url);

                if ($found && self::can_use_attachment($user_id, $found)) {
                    $id = $found;
                } elseif ( ! user_can($user_id, 'manage_options')) {
                    // a file someone else uploaded, e.g. another course's protected resource.
                    continue;
                }
            }

            if ($url === '') continue;

            $clean[] = [
                'id'    => $id,
                'url'   => $url,
                'title' => sanitize_text_field($attachment['title'] ?? ''),
            ];
        }

        return $clean;
    }

    /**
     * Whether a user may use a Media Library item as a lesson resource: they uploaded it, or can edit it. Course
     * instructors don't have edit_posts, so ownership is checked first.
     */
    public static function can_use_attachment($user_id, $attachment_id)
    {
        $attachment = get_post($attachment_id);

        if ( ! $attachment || $attachment->post_type != 'attachment' || ! $user_id) return false;

        return (int)$attachment->post_author === (int)$user_id || user_can($user_id, 'edit_post', $attachment->ID);
    }

    private static function is_local_url($url)
    {
        return strtolower((string)wp_parse_url($url, PHP_URL_HOST)) === strtolower((string)wp_parse_url(home_url(), PHP_URL_HOST));
    }

    public function maybe_serve()
    {
        if ( ! isset($_GET[self::QUERY_VAR])) return;

        $lesson = new Lesson(absint($_GET[self::QUERY_VAR]));
        $index  = absint($_GET['file'] ?? 0);

        $attachments = $lesson->exists() ? $lesson->get_attachments() : [];

        if ( ! isset($attachments[$index])) {
            wp_die(esc_html__('This file doesn’t exist.', 'wp-user-avatar'), esc_html__('File not found', 'wp-user-avatar'), ['response' => 404]);
        }

        $user_id = get_current_user_id();
        $access  = Access::lesson_access($user_id, $lesson);

        if ( ! Access::lesson_password_ok($user_id, $lesson)) $access['access'] = false;

        if ( ! apply_filters('ppress_lms_can_download_file', $access['access'], $user_id, $lesson, $attachments[$index])) {

            if ( ! $user_id) {
                wp_safe_redirect(ppress_login_url($lesson->get_permalink()));
                exit;
            }

            wp_die(
                sprintf(
                    '%s <a href="%s">%s</a>',
                    esc_html__('You don’t have access to this file.', 'wp-user-avatar'),
                    esc_url($lesson->get_permalink()),
                    esc_html__('Go to the lesson', 'wp-user-avatar')
                ),
                esc_html__('Access denied', 'wp-user-avatar'),
                ['response' => 403]
            );
        }

        $attachment = $attachments[$index];

        do_action('ppress_lms_file_downloaded', $user_id, $lesson, $attachment);

        $path = self::get_local_path($attachment);

        if ($path) {
            self::stream($path);
        }

        // not a file on this server: send the student to it. A local URL that didn't resolve to a servable file is
        // never redirected to.
        $url = $attachment['url'];

        if (in_array(wp_parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) && ! self::is_local_url($url)) {
            nocache_headers();
            wp_redirect(esc_url_raw($url));
            exit;
        }

        wp_die(esc_html__('This file isn’t available.', 'wp-user-avatar'), esc_html__('File not found', 'wp-user-avatar'), ['response' => 404]);
    }

    /**
     * Path of a resource stored in the uploads folder.
     *
     * @return string|false
     */
    public static function get_local_path($attachment)
    {
        $uploads = wp_upload_dir();
        $basedir = realpath($uploads['basedir']);

        if ( ! $basedir) return false;

        $path = '';

        if ( ! empty($attachment['id'])) {
            $path = (string)get_attached_file(absint($attachment['id']));
        }

        $url = (string)($attachment['url'] ?? '');

        // the attachment may have been replaced; trust the URL when it points elsewhere in uploads.
        if ($url !== '' && strpos($url, trailingslashit($uploads['baseurl'])) === 0) {
            $relative = rawurldecode(substr($url, strlen(trailingslashit($uploads['baseurl']))));
            $from_url = trailingslashit($uploads['basedir']) . strtok($relative, '?');

            if ($path === '' || wp_normalize_path($path) !== wp_normalize_path($from_url)) {
                $path = $from_url;
            }
        }

        if ($path === '') return false;

        $real = realpath($path);

        // never serve anything outside the uploads folder, e.g. via ../ in a URL.
        if ( ! $real || ! is_file($real) || strpos(wp_normalize_path($real), trailingslashit(wp_normalize_path($basedir))) !== 0) {
            return false;
        }

        // don't hand out PHP or other executable files even if they were uploaded.
        $type = wp_check_filetype($real);
        if (empty($type['ext'])) return false;

        return $real;
    }

    private static function stream($path)
    {
        $type     = wp_check_filetype($path);
        $filename = wp_basename($path);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        nocache_headers();
        header('Content-Type: ' . ($type['type'] ?: 'application/octet-stream'));
        header(sprintf(
            'Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s',
            str_replace(['"', "\r", "\n"], '', $filename),
            rawurlencode($filename)
        ));
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow', true);

        if (function_exists('ppress_set_time_limit')) ppress_set_time_limit(false);

        $handle = fopen($path, 'rb');

        if ($handle) {
            while ( ! feof($handle)) {
                echo fread($handle, 1024 * 1024);
                flush();
                if (connection_status() != 0) break;
            }
            fclose($handle);
        }

        exit;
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
