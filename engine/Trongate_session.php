<?php
/**
 * Session data API.
 *
 * A small set of static helpers over PHP's native session, in the spirit of
 * Laravel's and Symfony's session objects: get, set, has, forget, pull, all,
 * flash, get_flash, regenerate and destroy.
 *
 * The data lives in $_SESSION, so code that reads or writes $_SESSION
 * directly keeps working and can be mixed freely with this API.
 *
 * The framework starts the session for every route that isn't in
 * STATELESS_ROUTES and isn't an asset request. On those requests, the first
 * call to this API starts the session with session_start(), so a stateless
 * route that only sometimes needs a session gets one only when it uses it.
 */
final class Trongate_session {

    /**
     * Session key holding flash data: 'new' for values flashed this request,
     * 'old' for values flashed on the previous one. Kept apart from other keys
     * so direct writes to $_SESSION, such as set_flashdata(), are never aged.
     */
    private const FLASH_KEY = 'trongate_flash';

    /**
     * The request whose flash data has been aged, identified by its
     * REQUEST_TIME_FLOAT, so long-running workers age it once per request.
     */
    private static ?float $flash_aged_for = null;

    /**
     * Get a value from the session.
     *
     * Flash data is read with get_flash().
     *
     * @param string $key The session key.
     * @param mixed $default Returned when the key isn't set.
     * @return mixed The stored value, or $default.
     */
    public static function get(string $key, mixed $default = null): mixed {
        self::open();
        return array_key_exists($key, $_SESSION) ? $_SESSION[$key] : $default;
    }

    /**
     * Store a value in the session.
     *
     * @param string $key The session key.
     * @param mixed $value The value to store. It must be serializable.
     * @return void
     */
    public static function set(string $key, mixed $value): void {
        self::open();
        $_SESSION[$key] = $value;
    }

    /**
     * Determine whether a key is present in the session.
     *
     * A key holding null counts as present, matching array_key_exists().
     *
     * @param string $key The session key.
     * @return bool True if the key is set.
     */
    public static function has(string $key): bool {
        self::open();
        return array_key_exists($key, $_SESSION);
    }

    /**
     * Remove a value from the session.
     *
     * @param string $key The session key.
     * @return void
     */
    public static function forget(string $key): void {
        self::open();
        unset($_SESSION[$key]);
    }

    /**
     * Get a value from the session and remove it.
     *
     * Suits read-once values, the same way flashdata() consumes
     * $_SESSION['flashdata'].
     *
     * @param string $key The session key.
     * @param mixed $default Returned when the key isn't set.
     * @return mixed The stored value, or $default.
     */
    public static function pull(string $key, mixed $default = null): mixed {
        $value = self::get($key, $default);
        self::forget($key);
        return $value;
    }

    /**
     * Get all session data, without flash data (read that with get_flash()).
     *
     * @return array<string, mixed> The session data.
     */
    public static function all(): array {
        self::open();
        $data = $_SESSION;
        unset($data[self::FLASH_KEY]);
        return $data;
    }

    /**
     * Store a value for this request and the next one that uses this API.
     *
     * Read it back with get_flash(). Flash data is aged on the first call to
     * this API in each request, so a value stays readable on the request that
     * flashed it and the next request that uses the API, then it is removed
     * whether or not it was read. It is kept apart from
     * $_SESSION['flashdata'], which the flashdata module and the
     * set_flashdata()/flashdata() helpers keep managing as before.
     *
     * @param string $key The flash key.
     * @param mixed $value The value to store. It must be serializable.
     * @return void
     */
    public static function flash(string $key, mixed $value): void {
        self::open();
        $flash = self::flash_data();
        $flash['new'][$key] = $value;
        $_SESSION[self::FLASH_KEY] = $flash;
    }

    /**
     * Get a value flashed on this request or the previous one.
     *
     * A value flashed this request takes precedence over one flashed on the
     * previous request under the same key.
     *
     * @param string $key The flash key.
     * @param mixed $default Returned when nothing was flashed under the key.
     * @return mixed The flashed value, or $default.
     */
    public static function get_flash(string $key, mixed $default = null): mixed {
        self::open();
        $flash = self::flash_data();

        if (array_key_exists($key, $flash['new'])) {
            return $flash['new'][$key];
        }

        return array_key_exists($key, $flash['old']) ? $flash['old'][$key] : $default;
    }

    /**
     * Give the session a new ID and delete the old session data file.
     *
     * Call it when authentication changes, to prevent session fixation. The
     * session data is kept. Mirrors Trongate_tokens::rotate_session_id(): it
     * does nothing unless a session is active.
     *
     * @return bool True if the ID was regenerated.
     */
    public static function regenerate(): bool {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        if (headers_sent($file, $line)) {
            error_log('Trongate: session ID not regenerated, headers already sent at ' . $file . ':' . $line);
            return false;
        }

        if (!session_regenerate_id(true)) {
            error_log('Trongate: session_regenerate_id() failed.');
            return false;
        }

        return true;
    }

    /**
     * Destroy the session: its data, its stored file and its cookie.
     *
     * Starts the session first if needed, so a logout on a stateless route
     * still destroys the visitor's session. Writing to the session later in
     * the same request starts a new one with a new ID.
     *
     * @return void
     */
    public static function destroy(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $name = session_name();
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies') && !headers_sent()) {
                $params = session_get_cookie_params();
                setcookie($name, '', [
                    'expires' => time() - 42000,
                    'path' => $params['path'],
                    'domain' => $params['domain'],
                    'secure' => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite'],
                ]);
            }
            session_destroy();
        }

        // Without the old cookie, a later session_start() is given a fresh ID.
        unset($_COOKIE[$name]);
    }

    /**
     * Make sure session data can be read and written.
     *
     * Starts the session if there isn't one yet (a STATELESS_ROUTES route or
     * an asset request), and ages flash data once per request.
     *
     * @return void
     */
    private static function open(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        self::age_flash();
    }

    /**
     * Age flash data once per request.
     *
     * Values flashed on the previous request become 'old' and stay readable
     * for this request. Values that were already old are removed.
     *
     * @return void
     */
    private static function age_flash(): void {
        $request = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
        if (self::$flash_aged_for === $request) {
            return;
        }
        self::$flash_aged_for = $request;

        if (!isset($_SESSION[self::FLASH_KEY])) {
            return;
        }

        $flash = self::flash_data();
        if ($flash['new'] === []) {
            unset($_SESSION[self::FLASH_KEY]);
            return;
        }

        $_SESSION[self::FLASH_KEY] = ['new' => [], 'old' => $flash['new']];
    }

    /**
     * Read the flash data, tolerating missing or malformed data.
     *
     * @return array{new: array<string, mixed>, old: array<string, mixed>}
     */
    private static function flash_data(): array {
        $flash = $_SESSION[self::FLASH_KEY] ?? [];
        return [
            'new' => is_array($flash['new'] ?? null) ? $flash['new'] : [],
            'old' => is_array($flash['old'] ?? null) ? $flash['old'] : [],
        ];
    }

}
