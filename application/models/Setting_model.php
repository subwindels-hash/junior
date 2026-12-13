<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Setting_model extends MY_Model {
    protected $table = 'settings';
    protected $primary_key = 'setting_key';

    private static $cache = NULL;

    /** Memo for "does the settings table exist yet" (pre-migration installs). */
    private static $table_present = NULL;

    /**
     * Whether $cache was filled while no database connection existed.
     *
     * The empty map is the correct answer for a request that has no database
     * *yet* — but "yet" is the whole problem. `marvy_facebook_pixel_id()` (via
     * MY_Controller::send_security_headers()) reads a setting while the
     * constructor is still running, before marvy_load_database() connects.
     * That read used to memoise an empty map for the rest of the request, so
     * every later reader — the HTML shell, Admin → Settings — saw defaults:
     * the screen rendered the shipped values and a successful save looked
     * like it had not saved at all. The memo is only valid once a connection
     * exists, so remember how it was filled and discard it when the database
     * appears.
     */
    private static $cache_without_db = FALSE;

    /** Whether $table_present was decided while no connection existed. */
    private static $table_present_without_db = FALSE;

    /**
     * A single setting, read through the per-request memo (Session 18).
     *
     * This used to issue its own point query every time. The settings table is
     * a handful of rows and there are ~16 call sites — placing an order or
     * sending mail hits several — so one cached full read is strictly cheaper
     * than N round-trips, and it keeps get()/all() from disagreeing within a
     * request.
     */
    public function get($key, $default = NULL) {
        $all = $this->all();
        if (!array_key_exists($key, $all)) return $default;
        return $all[$key] === NULL ? $default : $all[$key];
    }

    public function set($key, $value, $category = 'general', $is_public = NULL) {
        // Re-probe rather than trusting the memo: a migration inside this same
        // process (install wizard, `migrate` then `seed`) creates the table
        // after an earlier read cached its absence.
        self::$table_present = NULL;
        self::$table_present_without_db = FALSE;
        if (!$this->settings_table_exists()) return FALSE;
        $payload = json_encode(array('value' => $value));
        $exists = $this->db->where('setting_key', $key)->get($this->table)->row();
        $data = array('setting_value' => $payload, 'category' => $category);
        if ($is_public !== NULL) $data['is_public'] = (int)$is_public;

        if ($exists) {
            $ok = $this->db->where('setting_key', $key)->update($this->table, $data);
        } else {
            $ok = $this->db->insert($this->table, array_merge(array('setting_key' => $key), $data));
        }
        // Report a refused write (a constraint, an unwritable database) as a
        // failure instead of TRUE. SettingsService uses this result to decide
        // what the screen says; claiming a save that never happened is the
        // bug this whole file exists to prevent.
        if ($ok === FALSE) return FALSE;

        // Only a committed write invalidates the memo. Dropping it up front
        // (as this used to) left a failed write with no cache and no message.
        self::$cache = NULL;
        self::$cache_without_db = FALSE;
        return TRUE;
    }

    /**
     * All settings as key => value, cached per request.
     *
     * Tolerates the table not existing. Every request path — the maintenance
     * gate, the branded header, MailService — reads settings, so on a database
     * that has not been migrated yet an unguarded read turns the *first* page
     * of a new install into a CodeIgniter database-error page, including the
     * `migrate` command that would have created the table. An empty settings
     * map is the correct answer for "no schema yet": callers already supply
     * defaults.
     *
     * The memo is only reused while it is still true. A map filled before the
     * database was connected (`$cache_without_db`) is discarded as soon as a
     * connection exists — see $cache_without_db for the bug this prevents.
     */
    public function all() {
        if (self::$cache !== NULL) {
            // Reuse the memo unless it was filled while there was no database
            // and one has since connected. Then it is stale (it is an empty
            // map standing in for "no connection"), so discard it and read the
            // real rows — everything after this point, including the settings
            // screen, sees the stored values.
            if (!self::$cache_without_db || !$this->database_is_connected()) return self::$cache;
            self::$cache = NULL;
            self::$cache_without_db = FALSE;
        }
        if (!$this->settings_table_exists()) {
            self::$cache_without_db = !$this->database_is_connected();
            return self::$cache = array();
        }

        $out = array();
        foreach ($this->db->get($this->table)->result() as $row) {
            $val = json_decode($row->setting_value, TRUE);
            $out[$row->setting_key] = (is_array($val) && array_key_exists('value', $val)) ? $val['value'] : $val;
        }
        self::$cache_without_db = FALSE;
        return self::$cache = $out;
    }

    /**
     * Whether the CI super-object holds a real, connected database.
     *
     * Same probe marvy_load_database() uses: Loader::database() puts the
     * driver on the super-object (or '' when the connect failed), so this is
     * the honest "is there a database right now" answer inside a model.
     */
    private function database_is_connected() {
        if (!function_exists('get_instance')) return FALSE;
        $ci =& get_instance();
        return isset($ci->db) && is_object($ci->db) && !empty($ci->db->conn_id);
    }

    /**
     * Whether the settings table is present, memoised for the request.
     *
     * Checked through table_exists() rather than by catching the failure: with
     * db_debug on (development) CI3 renders its own error page and exits, so a
     * try/catch around the query would never run.
     *
     * The probe goes through the CI super-object, not $this->db: CI 3.1.13's
     * CI_Model hands the database out through __get() magic only, and
     * isset($this->db) never calls __get (only __isset() would, and it is not
     * defined), so a property probe on the model is ALWAYS false — it looked
     * like "no database" on every request and the guard below could never see
     * the schema. The super-object is where Loader::database() puts the real
     * $CI->db property (or '' when the connect failed), the same probe
     * marvy_load_database() uses.
     */
    private function settings_table_exists() {
        if (self::$table_present !== NULL) {
            // A memo taken with no connection ("table absent") is only a
            // statement about that moment. Once the database connects, probe
            // again instead of trusting it — see $cache_without_db.
            if (!self::$table_present_without_db || !$this->database_is_connected()) {
                return self::$table_present;
            }
            self::$table_present = NULL;
            self::$table_present_without_db = FALSE;
        }

        $db = NULL;
        if (function_exists('get_instance')) {
            $ci =& get_instance();
            if (isset($ci->db) && is_object($ci->db)) $db = $ci->db;
        }

        // No database at all — the pre-migration install, or a failed connect.
        // "Table absent" is the honest answer here: the settings map is empty,
        // the callers' defaults apply, and public pages keep degrading when
        // MySQL does not answer (MY_Controller::$db_ready). A dead database
        // must not turn the first page of a fresh install into a database
        // error page — that is exactly what this guard exists for (see all()).
        if (!is_object($db)) {
            self::$table_present_without_db = TRUE;
            return self::$table_present = FALSE;
        }
        self::$table_present_without_db = FALSE;

        // Only a driver that can positively report the table is missing may
        // suppress the read. Anything else — a driver without table_exists(),
        // a probe that throws — is treated as "present" so the normal query
        // still runs and reports its own error. Failing open here matters:
        // this guard exists for the pre-migration install, not to silently
        // swallow settings on a working database.
        if (!method_exists($db, 'table_exists')) {
            return self::$table_present = TRUE;
        }
        try {
            return self::$table_present = (bool) $db->table_exists($this->table);
        } catch (Throwable $e) {
            return self::$table_present = TRUE;
        }
    }

    /**
     * Drop the memo.
     *
     * set() does this already; this exists for tests and for the cron CLI,
     * where one process can outlive a settings change made elsewhere.
     */
    public static function flush_cache() {
        self::$cache = NULL;
        self::$cache_without_db = FALSE;
        self::$table_present = NULL;
        self::$table_present_without_db = FALSE;
    }

    public function by_category($category) {
        // Not memoised: category listings are admin-screen only, and caching
        // them per category would just duplicate all().
        if (!$this->settings_table_exists()) return array();
        $out = array();
        foreach ($this->db->where('category', $category)->get($this->table)->result() as $row) {
            $val = json_decode($row->setting_value, TRUE);
            $out[$row->setting_key] = (is_array($val) && array_key_exists('value', $val)) ? $val['value'] : $val;
        }
        return $out;
    }

    /** Only settings marked is_public — safe to expose to the browser. */
    public function public_settings() {
        if (!$this->settings_table_exists()) return array();
        $out = array();
        foreach ($this->db->where('is_public', 1)->get($this->table)->result() as $row) {
            $val = json_decode($row->setting_value, TRUE);
            $out[$row->setting_key] = (is_array($val) && array_key_exists('value', $val)) ? $val['value'] : $val;
        }
        return $out;
    }
}
