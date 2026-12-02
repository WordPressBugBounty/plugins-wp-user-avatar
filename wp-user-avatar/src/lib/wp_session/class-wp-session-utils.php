<?php

/**
 * Utility class for session utilities
 *
 * Based on WP Session Manager 2.0.2 by Eric Mann. Sessions are read straight from the table by primary key;
 * there is deliberately no object cache layer, as keeping it consistent with concurrent writers isn't worth
 * saving one indexed lookup.
 *
 * THIS CLASS SHOULD NEVER BE INSTANTIATED
 */
class WP_PPress_Session_Utils
{
    /**
     * @return string
     */
    protected static function table()
    {
        global $wpdb;

        return "{$wpdb->prefix}ppress_sessions";
    }

    /**
     * Count the total sessions in the database.
     *
     * @return int
     * @global wpdb $wpdb
     *
     */
    public static function count_sessions()
    {
        global $wpdb;

        $query = "SELECT COUNT(*) FROM " . self::table();

        /**
         * Filter the query in case tables are non-standard.
         *
         * @param string $query Database count query
         */
        $query = apply_filters('wp_ppress_session_count_query', $query);

        $sessions = $wpdb->get_var($query);

        return absint($sessions);
    }

    /**
     * Delete old sessions from the database.
     *
     * @param int $limit Maximum number of sessions to delete.
     *
     * @return int Sessions deleted.
     * @global wpdb $wpdb
     *
     */
    public static function delete_old_sessions($limit = 1000)
    {
        global $wpdb;

        $table = self::table();

        // Find the expired keys first (uses the session_expiry index), then delete them by primary key.
        // Portable to SQLite (no DELETE ... LIMIT) and only locks the rows being deleted.
        $keys = $wpdb->get_col(
            $wpdb->prepare("SELECT session_key FROM $table WHERE session_expiry < %d LIMIT %d", time(), max(1, absint($limit)))
        );

        if (empty($keys)) return 0;

        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));

        $count = $wpdb->query(
            $wpdb->prepare("DELETE FROM $table WHERE session_key IN ($placeholders) AND session_expiry < %d", array_merge($keys, [time()]))
        );

        return (int)$count;
    }

    /**
     * Remove all sessions from the database, regardless of expiration.
     *
     * @return int Sessions deleted
     * @global wpdb $wpdb
     *
     */
    public static function delete_all_sessions()
    {
        global $wpdb;

        return $wpdb->query("TRUNCATE TABLE " . self::table());
    }

    /**
     * Generate a new, cryptographically random session ID (32 hex characters).
     *
     * @return string
     */
    public static function generate_id()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Exception $e) {
            return md5(wp_generate_password(32, true, true) . microtime());
        }
    }

    /**
     * Get session from database.
     *
     * @param string $session_id The session ID to retrieve
     * @param mixed $default The default value to return if the session does not exist or has expired.
     *
     * @return array|mixed Session data, or $default.
     */
    public static function get_session($session_id, $default = array())
    {
        global $wpdb;

        $session = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT session_value FROM " . self::table() . " WHERE session_key = %s AND session_expiry >= %d ORDER BY session_id DESC LIMIT 1",
                $session_id,
                time()
            ),
            ARRAY_A
        );

        if (null === $session) {
            return $default;
        }

        // Session data is always stored as plain arrays/scalars; never instantiate objects from storage.
        $data = @unserialize($session['session_value'], ['allowed_classes' => false]);

        return is_array($data) ? $data : $default;
    }

    /**
     * Test whether or not a session exists
     *
     * @param string $session_id The session ID to retrieve
     *
     * @return bool
     */
    public static function session_exists($session_id)
    {
        global $wpdb;

        $exists = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE session_key = %s", $session_id));

        return $exists > 0;
    }

    /**
     * Read a session row straight from the database, including an expired one that GC hasn't removed yet.
     * Used to merge into the latest stored copy before a write.
     *
     * @param string $session_id
     *
     * @return array|null ['data' => array, 'expiry' => int], or null if there is no row.
     */
    public static function get_session_row($session_id)
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT session_value, session_expiry FROM " . self::table() . " WHERE session_key = %s ORDER BY session_id DESC LIMIT 1",
                $session_id
            ),
            ARRAY_A
        );

        if (null === $row) return null;

        $data = @unserialize($row['session_value'], ['allowed_classes' => false]);

        return ['data' => is_array($data) ? $data : [], 'expiry' => (int)$row['session_expiry']];
    }

    /**
     * Insert or update a session. If a concurrent request inserted the same session first, the
     * duplicate-key insert fails quietly and we update instead.
     *
     * session_expiry only ever moves forward: a request that started with an older cookie can neither
     * shorten a session another request extended, nor leave a row it writes to in an expired state.
     *
     * Not using REPLACE INTO: it would churn the auto-increment session_id, and on SQLite (WordPress
     * Playground, the test suite) session_key is not a unique key, so REPLACE would add duplicate rows.
     *
     * @param string $session_id
     * @param array $data Session data to store.
     * @param int $expires Unix timestamp the session expires at, at the earliest.
     * @param bool|null $exists Whether the row is known to exist; null to look it up.
     *
     * @return bool|int
     */
    public static function write_session($session_id, $data, $expires, $exists = null)
    {
        global $wpdb;

        if (empty($session_id)) {
            return false;
        }

        $table   = self::table();
        $value   = serialize($data);
        $expires = (int)$expires;
        $result  = false;

        if (null === $exists) {
            $exists = self::session_exists($session_id);
        }

        $update = function () use ($wpdb, $table, $value, $expires, $session_id) {
            return $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET session_value = %s, session_expiry = CASE WHEN session_expiry < %d THEN %d ELSE session_expiry END WHERE session_key = %s",
                    $value,
                    $expires,
                    $expires,
                    $session_id
                )
            );
        };

        if ($exists) {
            $result = $update();

            // 0 rows: either nothing changed (MySQL counts changed rows) or the row vanished since the caller
            // looked, e.g. GC removed it. Only the latter needs the insert below.
            if (0 === $result && ! self::session_exists($session_id)) {
                $exists = false;
            }
        }

        if ( ! $exists) {
            $suppress = $wpdb->suppress_errors(true);
            $result   = $wpdb->insert(
                $table,
                array('session_key' => $session_id, 'session_value' => $value, 'session_expiry' => $expires),
                array('%s', '%s', '%d')
            );
            $wpdb->suppress_errors($suppress);

            // A concurrent request inserted it first: update theirs instead (once; no retry loop).
            if (false === $result) {
                $result = $update();
            }
        }

        return $result;
    }

    /**
     * Move a session's expiry forward. Never moves it back, so concurrent refreshes can't shorten a session.
     *
     * @param string $session_id
     * @param int $expires
     *
     * @return bool|int
     */
    public static function extend_session($session_id, $expires)
    {
        global $wpdb;

        return $wpdb->query(
            $wpdb->prepare(
                "UPDATE " . self::table() . " SET session_expiry = %d WHERE session_key = %s AND session_expiry < %d",
                (int)$expires,
                $session_id,
                (int)$expires
            )
        );
    }

    /**
     * Add session in database.
     *
     * @param array $data Data to update (in column => value pairs). Both $data columns and $data values should be "raw" (neither should be SQL escaped).
     *
     * @return bool|int false if the row could not be inserted or the number of affected rows (which will always be 1).
     */
    public static function add_session($data = array())
    {
        global $wpdb;

        if (empty($data)) {
            return false;
        }

        return $wpdb->insert(self::table(), $data);
    }

    /**
     * Delete session in database.
     *
     * @param string $session_id The session ID to delete
     *
     * @return bool
     */
    public static function delete_session($session_id = '')
    {
        global $wpdb;

        if ($session_id == '') {
            return false;
        }

        $wpdb->delete(self::table(), array('session_key' => $session_id));

        return true;
    }

    /**
     * Update session in database.
     *
     * @param string $session_id The session ID to update
     * @param array $data Data to update (in column => value pairs). Both $data columns and $data values should be "raw" (neither should be SQL escaped).
     *
     * @return bool|int the number of rows updated, or false if there is an error.
     */
    public static function update_session($session_id = '', $data = array())
    {
        global $wpdb;

        if ($session_id == '' || empty($data)) {
            return false;
        }

        return $wpdb->update(self::table(), $data, array('session_key' => $session_id));
    }
}
