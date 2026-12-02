<?php

namespace ProfilePress\Core\Classes;

use WP_PPress_Session;

/**
 * This is a wrapper class for WP_PPress_Session / PHP $_SESSION
 *
 * @copyright   Copyright (c) 2015, Pippin Williamson
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */
class PPRESS_Session
{
    /**
     * The session, or a plain array holding values for the current request only when sessions are off
     * (WP-CLI, cron, admin, the ppress_should_start_session filter), so set() then get() still works within
     * a request, as it always did.
     *
     * @var WP_PPress_Session|array|null
     */
    private $session;

    /**
     * Get things started
     *
     * Defines our WP_PPress_Session constants, includes the necessary libraries and
     * retrieves the WP Session instance
     */
    public function __construct()
    {
        if ( ! $this->should_start_session()) {
            return;
        }

        if ( ! defined('WP_PPRESS_SESSION_COOKIE')) {
            define('WP_PPRESS_SESSION_COOKIE', $this->get_session_cookie_name());
        }

        if ( ! class_exists('PPRESS_Recursive_ArrayAccess')) {
            require_once PROFILEPRESS_SRC . 'lib/wp_session/class-recursive-arrayaccess.php';
        }

        // Include utilities class
        if ( ! class_exists('WP_PPress_Session_Utils')) {
            require_once PROFILEPRESS_SRC . 'lib/wp_session/class-wp-session-utils.php';
        }

        if ( ! class_exists('WP_PPress_Session')) {
            require_once PROFILEPRESS_SRC . 'lib/wp_session/class-wp-session.php';
            require_once PROFILEPRESS_SRC . 'lib/wp_session/wp-session.php';
        }

        // Runs before wp_ppress_session_start (plugins_loaded, priority 10). Fall back to init if plugins_loaded has already fired.
        if (did_action('plugins_loaded')) {
            add_action('init', [$this, 'init'], -1);
        } else {
            add_action('plugins_loaded', [$this, 'init'], -1);
        }
    }

    public function get_session_cookie_name()
    {
        $name = 'ppwp_wp_session';

        /** @see https://docs.pantheon.io/cookies#cache-busting-cookies */
        if ( ! empty($_ENV['PANTHEON_ENVIRONMENT'])) $name = 'wp-' . $name;

        /** @see https://wpengine.com/support/cache/#Default_Cache_Exclusions */
        if (function_exists('is_wpe') && is_wpe()) $name = 'wordpress_' . $name;

        return $name;
    }

    /**
     * Setup the WP_PPress_Session instance
     *
     * @return mixed
     */
    public function init()
    {
        $this->session = WP_PPress_Session::get_instance();

        add_action('template_redirect', [$this, 'maybe_send_cookie_early'], 1);
        add_action('wp_logout', [$this, 'end_session_on_logout']);

        // A checkout AJAX handler may write the session after output has started (e.g. a PHP notice with
        // display_errors on), when the cookie can no longer be sent. AJAX responses are never page-cached, so
        // send it up front for ProfilePress actions only: other plugins' AJAX shouldn't hand every visitor a cookie.
        if (wp_doing_ajax() && isset($_REQUEST['action']) && is_string($_REQUEST['action']) && 0 === strpos($_REQUEST['action'], 'ppress_')) {
            if (apply_filters('ppress_session_send_cookie_early', true)) {
                $this->session->ensure_cookie();
            }
        }

        return $this->session;
    }

    /**
     * On a shared browser, the next person must not inherit the previous user's checkout state (coupon, tax
     * country, plan-change order type, referrer). Discard the data and move to a fresh session ID.
     *
     * Not done on login: checkout auto-login happens mid-checkout, and the success page still needs the referrer.
     */
    public function end_session_on_logout()
    {
        if ( ! $this->session instanceof WP_PPress_Session) return;

        $this->session->destroy();
    }

    /**
     * The session cookie is only sent once a session gets data, but the checkout page writes session data from its
     * shortcode, after output has started and headers can't be sent. Send the cookie before output on those pages.
     */
    public function maybe_send_cookie_early()
    {
        if ( ! $this->session instanceof WP_PPress_Session) return;

        if (apply_filters('ppress_session_send_cookie_early', ppress_is_checkout())) {
            $this->session->ensure_cookie();
        }
    }

    public function get_all()
    {
        if (is_object($this->session) && method_exists($this->session, 'toArray')) {
            return $this->session->toArray();
        }

        return is_array($this->session) ? $this->session : [];
    }

    /**
     * Retrieve a session variable
     *
     * @param string $key Session key
     *
     * @return mixed Session variable
     */
    public function get($key)
    {
        $key    = sanitize_key($key);
        $return = false;

        if (isset($this->session[$key]) && ! empty($this->session[$key])) {

            // The wrapper only ever stores strings; anything else is foreign data, so drop it.
            if ( ! is_string($this->session[$key]) && ! is_numeric($this->session[$key])) {
                $this->set($key, null);

                return false;
            }

            preg_match('/[oO]\s*:\s*\d+\s*:\s*"\s*(?!(?i)(stdClass))/', $this->session[$key], $matches);
            if ( ! empty($matches)) {
                $this->set($key, null);

                return false;
            }

            if (is_numeric($this->session[$key])) {
                $return = $this->session[$key];
            } else {

                $maybe_json = json_decode($this->session[$key]);

                // Since json_last_error is PHP 5.3+, we have to rely on a `null` value for failing to parse JSON.
                if (is_null($maybe_json)) {
                    $is_serialized = is_serialized($this->session[$key]);
                    if ($is_serialized) {
                        $value = @unserialize($this->session[$key], ['allowed_classes' => false]);
                        $this->set($key, (array)$value);
                        $return = $value;
                    } else {
                        $return = $this->session[$key];
                    }
                } else {
                    $return = json_decode($this->session[$key], true);
                }
            }
        }

        return $return;
    }

    /**
     * Set a session variable
     *
     * @param string $key Session key
     * @param int|string|array $value Session variable
     *
     * @return mixed Session variable
     */
    public function set($key, $value)
    {
        $key = sanitize_key($key);

        if (null === $this->session) $this->session = [];

        // Clearing a value removes the key, so a cleared session is deleted rather than kept as empty strings.
        if (null === $value) {
            unset($this->session[$key]);

            return null;
        }

        if (is_array($value)) {
            $this->session[$key] = wp_json_encode($value);
        } else {
            $this->session[$key] = esc_attr($value);
        }

        return $this->session[$key];
    }

    /**
     * Determines if we should start sessions
     *
     * @return bool
     */
    public function should_start_session()
    {
        $start_session = true;

        if ( ! empty($_SERVER['REQUEST_URI'])) {

            $blacklist = $this->get_blacklist();
            $uri       = ltrim($_SERVER['REQUEST_URI'], '/');
            $uri       = untrailingslashit($uri);

            if (in_array($uri, $blacklist)) {
                $start_session = false;
            }

            if (false !== strpos($uri, 'feed=')) {
                $start_session = false;
            }

            if (is_admin() && false === strpos($uri, 'wp-admin/admin-ajax.php')) {
                // We do not want to start sessions in the admin unless we're processing an ajax request
                $start_session = false;
            }

            if (false !== strpos($uri, 'wp_scrape_key')) {
                // Starting sessions while saving the file editor can break the save process, so don't start
                $start_session = false;
            }
        }

        if (defined('DOING_CRON') && DOING_CRON) {
            $start_session = false;
        }

        // No browser to hold the cookie: any session data written here could never be read back.
        if (defined('WP_CLI') && WP_CLI) {
            $start_session = false;
        }

        if ( ! ppress_is_any_active_plan() && ! ExtensionManager::is_enabled(ExtensionManager::SOCIAL_LOGIN)) {
            $start_session = false;
        }

        return apply_filters('ppress_should_start_session', $start_session);
    }

    /**
     * Retrieve the URI blacklist
     *
     * These are the URIs where we never start sessions
     *
     * @return array
     */
    public function get_blacklist()
    {
        $blacklist = array(
            'feed',
            'feed/rss',
            'feed/rss2',
            'feed/rdf',
            'feed/atom',
            'comments/feed'
        );

        // Look to see if WordPress is in a sub folder or this is a network site that uses sub folders
        $folder = str_replace(network_home_url(), '', get_site_url());

        if ( ! empty($folder)) {
            foreach ($blacklist as $path) {
                $blacklist[] = $folder . '/' . $path;
            }
        }

        return $blacklist;
    }

    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
