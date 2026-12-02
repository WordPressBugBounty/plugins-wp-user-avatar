<?php
/**
 * WordPress session management.
 *
 * Standardizes WordPress session data using a custom database table for storage.
 *
 * Based on WP Session Manager 2.0.2 by Eric Mann.
 *
 * @package WordPress
 * @subpackage Session
 */

/**
 * WordPress Session class for managing user session data.
 *
 * The cookie is only sent when it is needed: when a new session first gets data (or
 * ensure_cookie() is called before output starts), when a session holding data has its
 * expiry refreshed, when the ID is regenerated, and to expire it on destroy(). Visitors
 * without session data are never sent a cookie, and an empty session's cookie is left to
 * expire, so their pages stay cacheable.
 *
 * @package WordPress
 */
final class WP_PPress_Session extends PPRESS_Recursive_ArrayAccess
{
    /**
     * ID of the current session.
     *
     * @var string
     */
    public $session_id;

    /**
     * Unix timestamp when session expires.
     *
     * @var int
     */
    protected $expires;

    /**
     * Unix timestamp indicating when the expiration time needs to be reset.
     *
     * @var int
     */
    protected $exp_variant;

    /**
     * True when the browser does not hold a cookie for this session yet.
     *
     * @var bool
     */
    protected $is_new = false;

    /**
     * True once the session cookie has been sent in this request.
     *
     * @var bool
     */
    protected $cookie_sent = false;

    /**
     * True when this session's row is known to exist in storage (it was loaded from, or written to, it).
     *
     * @var bool
     */
    protected $stored = false;

    /**
     * Top-level keys set or unset in this request. Only these are merged into the latest stored copy on
     * write, so a concurrent request's changes to other keys survive. Best-effort: two requests writing at
     * the same instant can still race between the merge read and the write.
     *
     * @var array key => true
     */
    protected $changed_keys = array();

    /**
     * True when the whole container was replaced (reset, json_in, regenerate_id) and
     * must overwrite the stored session instead of being merged into it.
     *
     * @var bool
     */
    protected $replace_all = false;

    /**
     * Singleton instance.
     *
     * @var bool|WP_PPress_Session
     */
    private static $instance = false;

    /**
     * Retrieve the current session instance.
     *
     * @return bool|WP_PPress_Session
     */
    public static function get_instance()
    {
        if ( ! self::$instance) {
            /**
             * Initialize the session object and wire up any storage.
             *
             * Some operations (like database migration) need to be performed
             * before the session is able to actually be populated with data.
             * Ensure these operations are finished by wiring them to the
             * session object's initialization hool.
             */
            do_action('wp_ppress_session_init');
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Cookie value: id||expires||variant||signature. The HMAC signature stops clients from choosing
     * their own session ID or extending its expiry.
     *
     * @param string $id
     * @param int $expires
     * @param int $exp_variant
     *
     * @return string
     */
    public static function cookie_value($id, $expires, $exp_variant)
    {
        return $id . '||' . $expires . '||' . $exp_variant . '||' . self::sign($id, $expires, $exp_variant);
    }

    /**
     * @return string
     */
    protected static function sign($id, $expires, $exp_variant)
    {
        return hash_hmac('sha256', $id . '|' . $expires . '|' . $exp_variant, wp_salt('auth') . WP_PPRESS_SESSION_COOKIE);
    }

    /**
     * Default constructor.
     *
     * Resumes the session named by the cookie when the cookie is unexpired and either carries a valid
     * signature, or is an unsigned cookie from before signing was added whose session exists in storage
     * (re-issued signed). Anything else starts a new session with a server-generated ID.
     *
     * @uses apply_filters Calls `wp_ppress_session_expiration` to determine how long until sessions expire.
     */
    protected function __construct()
    {
        parent::__construct();

        $crumbs = array();

        if (isset($_COOKIE[WP_PPRESS_SESSION_COOKIE]) && is_string($_COOKIE[WP_PPRESS_SESSION_COOKIE])) {
            $crumbs = explode('||', stripslashes($_COOKIE[WP_PPRESS_SESSION_COOKIE]));
        }

        $resume = false;
        $legacy = false;
        $data   = array();

        if (
            in_array(count($crumbs), [3, 4], true) &&
            preg_match('/^[a-f0-9]{32}$/', $crumbs[0]) &&
            ctype_digit($crumbs[1]) && ctype_digit($crumbs[2]) &&
            (int)$crumbs[1] >= time()
        ) {
            if (count($crumbs) === 4) {
                // A validly signed ID is ours even if no data was stored under it yet.
                $resume = hash_equals(self::sign($crumbs[0], $crumbs[1], $crumbs[2]), $crumbs[3]);
                $data   = $resume ? WP_PPress_Session_Utils::get_session($crumbs[0], null) : null;
            } else {
                // @todo remove after 4.18.x: unsigned cookies expire within 30 minutes of the update.
                $data   = WP_PPress_Session_Utils::get_session($crumbs[0], null);
                $resume = $legacy = is_array($data);
            }
        }

        if ($resume) {
            $this->session_id = $crumbs[0];
            $this->stored     = is_array($data);
            $this->container  = is_array($data) ? $data : array();

            // Unsigned legacy cookies are client-controlled: never let them push expiry beyond the configured lifetime.
            $this->expires     = min((int)$crumbs[1], time() + $this->expiration());
            $this->exp_variant = min((int)$crumbs[2], $this->expires);

            // Only sessions holding data are kept alive; an empty one's cookie is left to expire, so it
            // doesn't keep the visitor out of the page cache.
            if ( ! empty($this->container) && time() > $this->exp_variant) {
                $this->refresh();
            } elseif ($legacy) {
                // @todo remove after 4.18.x: re-issues unsigned cookies signed.
                $this->set_cookie();
            }
        } else {
            $this->session_id = WP_PPress_Session_Utils::generate_id();
            $this->is_new     = true;
            $this->set_expiration();
        }
    }

    /**
     * Extend the session. The stored expiry only moves once the browser has the matching cookie, or the two
     * drift apart and the session dies at the old time.
     *
     * @return bool Whether the session was extended.
     */
    protected function refresh()
    {
        $old = [$this->expires, $this->exp_variant];

        $this->set_expiration();

        if ( ! $this->set_cookie()) {
            list($this->expires, $this->exp_variant) = $old;

            return false;
        }

        if ($this->stored) {
            WP_PPress_Session_Utils::extend_session($this->session_id, $this->expires);
        }

        return true;
    }

    /**
     * @return int Session lifetime in seconds.
     */
    protected function expiration()
    {
        return (int)apply_filters('wp_ppress_session_expiration', 30 * 60);
    }

    /**
     * Set both the expiration time and the expiration variant.
     *
     * If the current time is below the variant, we don't update the session's expiration time. If it's
     * greater than the variant, then we update the expiration time in the database.  This prevents
     * writing to the database on every page load for active sessions and only updates the expiration
     * time if we're nearing when the session actually expires.
     *
     * By default, the expiration time is set to 30 minutes.
     * By default, the expiration variant is set to 24 minutes.
     *
     * @uses apply_filters Calls `wp_ppress_session_expiration_variant` to get the max update window for session data.
     * @uses apply_filters Calls `wp_ppress_session_expiration` to get the standard expiration time for sessions.
     */
    protected function set_expiration()
    {
        $this->expires     = time() + $this->expiration();
        $this->exp_variant = min(time() + (int)apply_filters('wp_ppress_session_expiration_variant', 24 * 60), $this->expires);
    }

    /**
     * Set the session cookie
     *
     * @param bool $expire Send an already-expired cookie, which makes the browser delete it.
     *
     * @return bool Whether the cookie was sent.
     * @uses apply_filters Calls `wp_ppress_session_cookie_secure` to set the $secure parameter of setcookie()
     * @uses apply_filters Calls `wp_ppress_session_cookie_httponly` to set the $httponly parameter of setcookie()
     * @uses apply_filters Calls `wp_ppress_session_cookie_samesite` to set the SameSite attribute (Lax, Strict or None).
     * @uses apply_filters Calls `pre_wp_ppress_session_set_cookie` to short-circuit sending (return true/false for sent/not sent).
     */
    protected function set_cookie($expire = false)
    {
        $secure   = (bool)apply_filters('wp_ppress_session_cookie_secure', is_ssl());
        $httponly = (bool)apply_filters('wp_ppress_session_cookie_httponly', true);
        $samesite = (string)apply_filters('wp_ppress_session_cookie_samesite', 'Lax');

        // Browsers reject SameSite=None cookies that are not Secure.
        if ('none' === strtolower($samesite) && ! $secure) {
            $samesite = 'Lax';
        }

        $value   = $expire ? '' : self::cookie_value($this->session_id, $this->expires, $this->exp_variant);
        $options = [
            'expires'  => $expire ? time() - YEAR_IN_SECONDS : $this->expires,
            'path'     => COOKIEPATH ?: '/',
            'domain'   => COOKIE_DOMAIN ?: '',
            'secure'   => $secure,
            'httponly' => $httponly,
            'samesite' => $samesite,
        ];

        $sent = apply_filters('pre_wp_ppress_session_set_cookie', null, WP_PPRESS_SESSION_COOKIE, $value, $options);

        if (null === $sent) {
            $sent = ! headers_sent() && setcookie(WP_PPRESS_SESSION_COOKIE, $value, $options);
        }

        if ($expire) {
            return (bool)$sent;
        }

        $this->cookie_sent = (bool)$sent;

        if ($this->cookie_sent) {
            $this->is_new = false;
        }

        return $this->cookie_sent;
    }

    /**
     * Make sure the browser will hold this session's cookie. Call it before output starts on requests
     * that write session data while rendering (e.g. from a shortcode), when the cookie can no longer be sent.
     *
     * @return bool Whether the browser has, or will receive, the cookie.
     */
    public function ensure_cookie()
    {
        if ($this->cookie_sent) {
            return true;
        }

        if ($this->is_new) {
            return $this->set_cookie();
        }

        // An empty session wasn't refreshed on load. Now that it is getting data, extend it if it's due.
        if (time() > $this->exp_variant) {
            $this->refresh();
        }

        return true;
    }

    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $data)
    {
        parent::offsetSet($offset, $data);

        if (null !== $offset) {
            $this->changed_keys[$offset] = true;
        } else {
            $this->replace_all = true;
        }

        $this->ensure_cookie();
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset($offset)
    {
        // Unsetting a missing key changes nothing; don't make the session dirty for it.
        if ( ! array_key_exists($offset, $this->container)) return;

        parent::offsetUnset($offset);

        $this->changed_keys[$offset] = true;
    }

    /**
     * Write the data from the current session to the data storage system.
     */
    public function write_data()
    {
        // Nothing has changed, don't update the session
        if ( ! $this->dirty) {
            return;
        }

        $this->dirty = false;

        // The browser never got a cookie for this session, so nobody could ever read it back.
        if ($this->is_new) {
            return;
        }

        $row = WP_PPress_Session_Utils::get_session_row($this->session_id);

        // The row this request started from is gone: the session was destroyed (e.g. logout in another tab).
        // Don't bring it back with this request's leftovers.
        if (null === $row && $this->stored) {
            $this->changed_keys = array();
            $this->replace_all  = false;
            $this->stored       = false;

            return;
        }

        $data = $this->toArray();

        // Merge only the keys this request changed into the latest stored copy (expired or not), so a
        // concurrent request's changes to other keys survive.
        if ( ! $this->replace_all) {
            $stored = $row ? $row['data'] : array();

            foreach (array_keys($this->changed_keys) as $key) {
                if (array_key_exists($key, $data)) {
                    $stored[$key] = $data[$key];
                } else {
                    unset($stored[$key]);
                }
            }

            $data = $stored;
        }

        $this->changed_keys = array();
        $this->replace_all  = false;

        // Nothing to store and nothing stored: don't create an empty row.
        if (empty($data) && null === $row) {
            return;
        }

        // An emptied session keeps its (empty) row until GC removes it after expiry. Only destroy() deletes a
        // live row, so a missing row above reliably means "destroyed", not "emptied by a concurrent request".
        $this->stored = false !== WP_PPress_Session_Utils::write_session($this->session_id, $data, $this->expires, null !== $row);
    }

    /**
     * Output the current container contents as a JSON-encoded string.
     *
     * @return string
     */
    public function json_out()
    {
        return json_encode($this->toArray());
    }

    /**
     * Decodes a JSON string and, if the object is an array, overwrites the session container with its contents.
     *
     * @param string $data
     *
     * @return bool
     */
    public function json_in($data)
    {
        $array = json_decode($data, true);

        if (is_array($array)) {
            $this->container   = $array;
            $this->dirty       = true;
            $this->replace_all = true;

            $this->ensure_cookie();

            return true;
        }

        return false;
    }

    /**
     * Regenerate the current session's ID.
     *
     * @param bool $delete_old Flag whether or not to delete the old session data from the server.
     */
    public function regenerate_id($delete_old = false)
    {
        if ($delete_old) {
            WP_PPress_Session_Utils::delete_session($this->session_id);
        }

        $this->session_id  = WP_PPress_Session_Utils::generate_id();
        $this->is_new      = true;
        $this->cookie_sent = false;
        $this->stored      = false;

        // Persist the current data under the new ID on shutdown, if the browser gets the new cookie.
        $this->dirty       = true;
        $this->replace_all = true;

        $this->set_cookie();
    }

    /**
     * Discard the session: delete its stored data and, if the browser holds a cookie for it, move the
     * browser to a fresh, empty session ID. Visitors without a session cookie get no new cookie.
     */
    public function destroy()
    {
        $had_cookie = ! $this->is_new;

        $this->container    = array();
        $this->changed_keys = array();
        $this->replace_all  = false;
        $this->dirty        = false;

        if ( ! $had_cookie) return;

        WP_PPress_Session_Utils::delete_session($this->session_id);

        // Expire the browser's cookie rather than issuing a new one: a visitor without session data
        // shouldn't carry a session cookie. Anything written later in this request starts a new session.
        $this->set_cookie(true);

        $this->session_id  = WP_PPress_Session_Utils::generate_id();
        $this->is_new      = true;
        $this->cookie_sent = false;
        $this->stored      = false;
        $this->set_expiration();
    }

    /**
     * Check if a session has been initialized.
     *
     * @return bool
     */
    public function session_started()
    {
        return ! ! self::$instance;
    }

    /**
     * Return the read-only cache expiration value.
     *
     * @return int
     */
    public function cache_expiration()
    {
        return $this->expires;
    }

    /**
     * Flushes all session variables.
     */
    public function reset()
    {
        $this->container   = array();
        $this->dirty       = true;
        $this->replace_all = true;
    }
}
