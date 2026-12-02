<?php

namespace ProfilePress\Core\Classes;

use WP_Error;

/**
 * Throttles login, registration and password reset requests made through ProfilePress forms.
 *
 * ---------------------------------------------------------------------------------------------------------------
 * HOW IT WORKS
 * ---------------------------------------------------------------------------------------------------------------
 *
 * Every protected action has one or more "counters". A counter counts attempts for one subject (an IP address, or
 * an IP address + username) inside a fixed time window. For example, the login_ip_user counter for
 * "203.0.113.5|jane" might hold: 3 attempts, window ends at 14:15.
 *
 * Callers use three methods:
 *
 *   1. check()  Before doing the work. If any counter for the action has reached its max, it returns a WP_Error
 *               ("Too many attempts. Please try again in N minutes.") and the caller stops there.
 *   2. hit()    Records one attempt on every counter for the action. The first hit starts the window.
 *   3. clear()  Optional. Resets the IP + username counter, e.g. after a successful login.
 *
 * When a window ends, its counter is treated as gone and the next hit starts a new window from zero. This is a
 * "fixed window" limiter: simple and cheap, but someone can make up to 2x max attempts across the boundary of two
 * windows (max at the end of one, max at the start of the next). That's acceptable for slowing brute force.
 *
 * ---------------------------------------------------------------------------------------------------------------
 * WHERE IT'S CALLED
 * ---------------------------------------------------------------------------------------------------------------
 *
 *   Login            LoginAuth::login_auth() calls check() before wp_signon(). LoginAuth::record_login_failure()
 *                    (a wp_login_failed callback) calls hit(), so only FAILED logins are counted.
 *                    LoginAuth::record_login_success() (a wp_login callback) calls clear().
 *                    Covers every ProfilePress login: login forms, ajax login, melange, tabbed widget, checkout.
 *
 *   Registration     RegistrationAuth::register_new_user() and the checkout account creation in
 *                    CheckoutTrait::register_update_user() call check() then hit(). EVERY attempt is counted,
 *                    including ones that fail validation, because bots also probe with invalid data (e.g. to find
 *                    out which emails are registered) and each successful one sends emails.
 *
 *   Password reset   PasswordReset::rate_limited_retrieve_password() calls check() then hit() before sending the
 *                    reset email. Used by the password reset form, melange and the tabbed widget. The reset email
 *                    sent internally after registration (no password field on the form) is not limited.
 *
 * Once an action is blocked, blocked attempts aren't counted (check() returns before hit() runs, and a blocked
 * login never reaches wp_signon()). So the lockout always ends when the window that triggered it ends; it isn't
 * extended by an attacker who keeps trying.
 *
 * ---------------------------------------------------------------------------------------------------------------
 * WHY NOT LIMIT BY USERNAME ALONE?
 * ---------------------------------------------------------------------------------------------------------------
 *
 * A username-only counter would let anyone lock a known user out of their own account by failing logins with that
 * username. So login counters are IP + username (5 per 15 minutes) and IP (20 per 15 minutes). An attacker
 * guessing one account from one IP is stopped after 5 tries; one IP trying many accounts is stopped after 20.
 * The real user, on a different IP, is never affected.
 *
 * The trade-off: an attacker spreading attempts across many IPs (a botnet) isn't stopped by this. CAPTCHA
 * (reCAPTCHA / Turnstile in Pro) or a firewall is the answer to that.
 *
 * ---------------------------------------------------------------------------------------------------------------
 * STORAGE
 * ---------------------------------------------------------------------------------------------------------------
 *
 * With a persistent object cache (Redis, Memcached), counters live there in the "ppress_rate_limiter" group.
 * Otherwise they're transients in the options table. Transients that have an expiration aren't autoloaded, so they
 * don't slow down every page load. Keys look like "ppress_rl_<md5>" (see storage_key()).
 *
 * The read-then-write in hit() isn't atomic. Two requests arriving at the same moment can both read 3 and both
 * write 4, so a burst of parallel requests may be slightly under-counted. Fine for this purpose; it's not a
 * billing meter.
 *
 * ---------------------------------------------------------------------------------------------------------------
 * CUSTOMISING
 * ---------------------------------------------------------------------------------------------------------------
 *
 *   Setting  ProfilePress → Settings → General → Login Settings → "Disable Rate Limiting".
 *   Filters  ppress_rate_limiter_enabled   bool, turn the whole limiter on or off.
 *            ppress_rate_limiter_limits    array, change max/window per counter (see limits()). Removing a
 *                                          counter from the array disables just that counter.
 *            ppress_rate_limiter_ip        string, supply the real visitor IP behind a proxy/CDN (see ip()).
 *            ppress_rate_limited_message   string, change the error message.
 *   Action   ppress_rate_limited           fires when a request is blocked, e.g. for logging.
 */
class RateLimiter
{
    // the actions callers pass to check(), hit() and clear().
    const LOGIN = 'login';
    const REGISTRATION = 'registration';
    const PASSWORD_RESET = 'password_reset';
    const VISIT = 'visit';

    // object cache group, used only when the site has a persistent object cache.
    const CACHE_GROUP = 'ppress_rate_limiter';

    /**
     * Whether rate limiting is on. On by default; the setting is a "Check to Disable" checkbox, so it's on unless
     * the box is ticked.
     *
     * When off, check() always passes and hit() records nothing. clear() still deletes counters, which is harmless.
     *
     * @return bool
     */
    public static function is_enabled()
    {
        return (bool)apply_filters('ppress_rate_limiter_enabled', ppress_get_setting('disable_auth_rate_limiting') != 'true');
    }

    /**
     * Max attempts allowed per window (in seconds) for each counter.
     *
     *   login_ip_user           failed logins for one username from one IP.
     *   login_ip                failed logins from one IP, any username.
     *   registration_ip         registration attempts (successful or not) from one IP.
     *   password_reset_ip       reset email requests from one IP, any username.
     *   password_reset_ip_user  reset email requests for one username or email from one IP. Kept low because each
     *                           one emails a real user.
     *   visit_ip                affiliate visit requests from one IP, any affiliate.
     *
     * Example, via the ppress_rate_limiter_limits filter: allow 10 registrations per day instead of per hour.
     *
     *   add_filter('ppress_rate_limiter_limits', function ($limits) {
     *       $limits['registration_ip'] = ['max' => 10, 'window' => DAY_IN_SECONDS];
     *       return $limits;
     *   });
     *
     * @return array counter name => ['max' => int, 'window' => seconds]
     */
    public static function limits()
    {
        return apply_filters('ppress_rate_limiter_limits', [
            'login_ip_user'          => ['max' => 5, 'window' => 15 * MINUTE_IN_SECONDS],
            'login_ip'               => ['max' => 20, 'window' => 15 * MINUTE_IN_SECONDS],
            'registration_ip'        => ['max' => 10, 'window' => HOUR_IN_SECONDS],
            'password_reset_ip'      => ['max' => 10, 'window' => HOUR_IN_SECONDS],
            'password_reset_ip_user' => ['max' => 3, 'window' => 15 * MINUTE_IN_SECONDS],
            'visit_ip'               => ['max' => 30, 'window' => 10 * MINUTE_IN_SECONDS],
        ]);
    }

    /**
     * The visitor's IP address.
     *
     * Uses REMOTE_ADDR only: the address of whatever connected to the web server. Headers like X-Forwarded-For are
     * ignored on purpose, because a client can send any value in them and would get a fresh counter with every
     * fake IP, which defeats the limiter. (Geolocation::get_ip_address() trusts those headers, so it isn't used.)
     *
     * Behind a proxy or CDN (Cloudflare, a load balancer), REMOTE_ADDR is the proxy's IP, so every visitor would
     * share one counter and get locked out together. Such sites must return the real visitor IP with the
     * ppress_rate_limiter_ip filter, taken from the header their proxy sets and that clients can't override,
     * e.g. CF-Connecting-IP on Cloudflare.
     *
     * If no IP can be found, counters() returns nothing and the request isn't limited.
     *
     * @return string
     */
    public static function ip()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

        return (string)apply_filters('ppress_rate_limiter_ip', $ip);
    }

    /**
     * Which counters an action uses, and the subject each one counts.
     *
     * Example: counters(self::LOGIN, 'Jane ') from IP 203.0.113.5 returns
     *
     *   ['login_ip' => '203.0.113.5', 'login_ip_user' => '203.0.113.5|jane']
     *
     * The identifier is lowercased and trimmed so "Jane", "jane" and " jane" share one counter. Without it (e.g. an
     * empty username), only the IP-wide counter is used.
     *
     * Counters removed from limits() via the filter are dropped here, which disables them everywhere.
     *
     * @param string $action self::LOGIN, self::REGISTRATION or self::PASSWORD_RESET
     * @param string $identifier submitted username or email, if any.
     *
     * @return array counter name => subject
     */
    protected static function counters($action, $identifier = '')
    {
        $ip = self::ip();

        if (empty($ip)) return [];

        $identifier = strtolower(trim((string)$identifier));

        switch ($action) {
            case self::LOGIN:
                $counters = ['login_ip' => $ip];
                if ('' !== $identifier) $counters['login_ip_user'] = $ip . '|' . $identifier;
                break;
            case self::PASSWORD_RESET:
                $counters = ['password_reset_ip' => $ip];
                if ('' !== $identifier) $counters['password_reset_ip_user'] = $ip . '|' . $identifier;
                break;
            case self::REGISTRATION:
                // registration has no identifier worth counting: bots use a new username and email every time.
                $counters = ['registration_ip' => $ip];
                break;
            case self::VISIT:
                $counters = ['visit_ip' => $ip];
                break;
            default:
                $counters = [];
        }

        $limits = self::limits();

        return array_intersect_key($counters, $limits);
    }

    /**
     * Cache/transient key for one counter + subject.
     *
     * Hashed because transient names are limited to 172 characters (usernames and emails can be long) and so raw
     * IPs and usernames aren't stored as readable option names.
     *
     * @param string $counter
     * @param string $subject
     *
     * @return string
     */
    protected static function storage_key($counter, $subject)
    {
        return 'ppress_rl_' . md5($counter . '|' . $subject);
    }

    /**
     * Read a counter.
     *
     * Each counter is stored as ['count' => attempts so far, 'expires' => unix time the window ends]. The window's
     * end is stored alongside the count (rather than relying only on the cache/transient expiry) so check() can
     * tell the user how long to wait, and so an entry the cache hasn't evicted yet is still treated as expired.
     *
     * @param string $key
     *
     * @return array|false ['count' => int, 'expires' => int], or false if there's no counter or its window ended.
     */
    protected static function get($key)
    {
        $data = wp_using_ext_object_cache() ? wp_cache_get($key, self::CACHE_GROUP) : get_transient($key);

        if ( ! is_array($data) || ! isset($data['count'], $data['expires']) || $data['expires'] <= time()) {
            return false;
        }

        return $data;
    }

    /**
     * Write a counter. It expires from storage when its window ends, so old counters clean themselves up.
     *
     * @param string $key
     * @param array $data
     */
    protected static function set($key, $data)
    {
        // seconds left in the window. Never 0: a transient with expiration 0 would never expire.
        $ttl = max(1, $data['expires'] - time());

        if (wp_using_ext_object_cache()) {
            wp_cache_set($key, $data, self::CACHE_GROUP, $ttl);
        } else {
            set_transient($key, $data, $ttl);
        }
    }

    /**
     * Delete a counter.
     *
     * @param string $key
     */
    protected static function delete($key)
    {
        if (wp_using_ext_object_cache()) {
            wp_cache_delete($key, self::CACHE_GROUP);
        } else {
            delete_transient($key);
        }
    }

    /**
     * Is the action allowed right now?
     *
     * Looks at every counter for the action. If any has reached its max, the request is blocked until the LATEST
     * of the blocking windows ends, and that wait is shown in the message, rounded up to whole minutes.
     *
     * Example: login_ip_user is at 5/5 with 9 minutes left in its window, so check(self::LOGIN, 'jane') returns
     * "Too many attempts. Please try again in 9 minutes."
     *
     * check() only reads. It doesn't count the attempt; call hit() for that.
     *
     * @param string $action self::LOGIN, self::REGISTRATION or self::PASSWORD_RESET
     * @param string $identifier submitted username or email, if any.
     *
     * @return true|WP_Error true if allowed, or a WP_Error with code "ppress_rate_limited".
     */
    public static function check($action, $identifier = '')
    {
        if ( ! self::is_enabled()) return true;

        $limits = self::limits();

        // seconds until every blocking counter's window has ended. 0 means nothing is blocking.
        $retry_after = 0;

        foreach (self::counters($action, $identifier) as $counter => $subject) {
            $data = self::get(self::storage_key($counter, $subject));

            if ($data && $data['count'] >= absint($limits[$counter]['max'])) {
                $retry_after = max($retry_after, $data['expires'] - time());
            }
        }

        if ($retry_after > 0) {

            $minutes = max(1, (int)ceil($retry_after / MINUTE_IN_SECONDS));

            $message = sprintf(
                _n(
                    'Too many attempts. Please try again in %d minute.',
                    'Too many attempts. Please try again in %d minutes.',
                    $minutes,
                    'wp-user-avatar'
                ),
                $minutes
            );

            do_action('ppress_rate_limited', $action, $identifier, self::ip());

            return new WP_Error('ppress_rate_limited', apply_filters('ppress_rate_limited_message', esc_html($message), $action, $minutes));
        }

        return true;
    }

    /**
     * Count one attempt against every counter for the action.
     *
     * If a counter has no current window (first attempt, or the last window ended), a new window starts now and
     * runs for that counter's "window" seconds. Later hits inside that window only increase the count; they don't
     * push the window's end back.
     *
     * Example: with login_ip_user at 5 per 15 minutes, failures at 14:00, 14:02 and 14:10 make the count 3. The
     * window still ends at 14:15. At 14:15 the counter expires and the next failure starts a new window at 1.
     *
     * @param string $action self::LOGIN, self::REGISTRATION or self::PASSWORD_RESET
     * @param string $identifier submitted username or email, if any.
     */
    public static function hit($action, $identifier = '')
    {
        if ( ! self::is_enabled()) return;

        $limits = self::limits();

        foreach (self::counters($action, $identifier) as $counter => $subject) {
            $key  = self::storage_key($counter, $subject);
            $data = self::get($key);

            // no counter, or its window ended: start a new window.
            if ( ! $data) {
                $data = ['count' => 0, 'expires' => time() + absint($limits[$counter]['window'])];
            }

            $data['count']++;

            self::set($key, $data);
        }
    }

    /**
     * Reset the IP + identifier counter, e.g. after a successful login, so a user who mistyped their password a few
     * times isn't locked out by a later typo in the same window.
     *
     * The IP-wide counter is kept on purpose. Otherwise an attacker with one valid account could log into it every
     * few attempts to keep resetting the counter while guessing other accounts' passwords from the same IP.
     *
     * @param string $action self::LOGIN or self::PASSWORD_RESET
     * @param string $identifier the username or email used in check()/hit().
     */
    public static function clear($action, $identifier)
    {
        foreach (self::counters($action, $identifier) as $counter => $subject) {
            // the IP-only counter's subject is the bare IP; every other counter's subject is "IP|identifier".
            if ($subject === self::ip()) continue;
            self::delete(self::storage_key($counter, $subject));
        }
    }
}
