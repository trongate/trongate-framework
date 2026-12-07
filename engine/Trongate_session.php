<?php
/**
 * Central PHP session lifecycle.
 *
 * Every session the framework starts goes through this class, so one
 * decision covers the whole request:
 *
 * - Core resolves the route before any interceptor runs and records the
 *   target controller and method here with set_target().
 * - start_for_target() then starts the session automatically, unless the
 *   target is marked #[Trongate_stateless] or there is no target (asset requests).
 * - Anything that needs a session regardless, such as an authentication
 *   interceptor on a stateless route, calls start() explicitly.
 *
 * Whoever triggers it, the session is always started through the target
 * controller's static _start_session() hook, so per-module session names,
 * cookie parameters and save handlers apply predictably.
 *
 * It also offers a small data API (get, set, has, forget, pull, all, flash,
 * get_flash, regenerate, destroy). The data lives in $_SESSION through PHP's native
 * sessions, so code that uses $_SESSION directly keeps working alongside it.
 * The first read or write starts the session lazily through start(), which
 * is what lets a stateless route use the session only when it needs to.
 */
final class Trongate_session {

    private static ?string $target_class = null;
    private static string $target_method = '';

    /** @var array<string, bool> Stateless lookups, keyed by 'Class::method'. */
    private static array $stateless_cache = [];

    /**
     * Session key holding flash data: 'new' for values flashed this request,
     * 'old' for values flashed on the previous one. Kept apart from other keys
     * so direct writes to $_SESSION, such as set_flashdata(), are never aged.
     */
    private const FLASH_KEY = 'trongate_flash';

    /** Whether start() has started a session during this request. */
    private static bool $started = false;

    /** Whether flash data has been aged during this request. */
    private static bool $flash_aged = false;

    /**
     * Record the controller and method this request will dispatch to.
     *
     * Core calls it once per request, with null on asset requests, which also
     * resets the per-request state for long-running workers.
     *
     * @param string|null $class Target controller class, or null when there is none.
     * @param string $method Target method name.
     * @return void
     */
    public static function set_target(?string $class, string $method = ''): void {
        self::$target_class = $class;
        self::$target_method = $method;

        // A new target means a new request, which matters for long-running workers.
        self::$started = false;
        self::$flash_aged = false;
    }

    /**
     * Start the session unless the target route is stateless or there is no target.
     *
     * @return void
     */
    public static function start_for_target(): void {
        if (self::$target_class === null) {
            return;
        }

        if (self::is_stateless(self::$target_class, self::$target_method)) {
            return;
        }

        self::start();
    }

    /**
     * Start the session if one is not already active.
     *
     * Delegates to the target controller's _start_session() hook when it has
     * one, and falls back to a plain session_start() otherwise. Works on
     * stateless routes too: an explicit request always wins.
     *
     * Flash data from the previous request is aged as soon as the session
     * starts, so it stays readable for exactly one request.
     *
     * @return void
     */
    public static function start(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        $class = self::$target_class;
        if ($class !== null && method_exists($class, '_start_session')) {
            $class::_start_session(self::$target_method);
        } else {
            session_start();
        }

        // A hook may decline to start a session, or session_start() may fail.
        if (session_status() === PHP_SESSION_ACTIVE || session_id() !== '') {
            self::$started = true;
            self::age_flash();
        }
    }

    /**
     * Get a value from the session.
     *
     * Starts the session lazily if it isn't active yet. Flash data is read
     * with get_flash().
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
     * Starts the session lazily if it isn't active yet.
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
     * Store a value for this request and the next one only.
     *
     * Read it back with get_flash(). It is removed when the session starts on
     * the request after next, whether or not it was read. Flash data is kept
     * apart from $_SESSION['flashdata'], which the flashdata module and the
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
     * still destroys the visitor's session, and reopens it if it was closed
     * earlier this request (for example by a read_and_close hook). Writing to
     * the session later in the same request starts a new one with a new ID.
     *
     * @return void
     */
    public static function destroy(): void {
        if (session_status() === PHP_SESSION_NONE) {
            if (self::$started) {
                // Same name, ID and handler as before it was closed.
                session_start();
            } else {
                self::start();
            }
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

        // Without the old cookie, a later start() is given a fresh ID.
        unset($_COOKIE[$name]);
        self::$started = false;
        self::$flash_aged = false;
    }

    /**
     * Make sure session data can be read and written.
     *
     * Starts the session through start() the first time it's needed. If the
     * session was already started and then closed this request (for example by
     * a hook using read_and_close), it isn't reopened: reads still work, but
     * writes are not saved.
     *
     * @return void
     */
    private static function open(): void {
        if (session_status() === PHP_SESSION_NONE && !self::$started) {
            self::start();
        }

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        // Covers a session started outside start(), e.g. by session_start().
        self::age_flash();
    }

    /**
     * Age flash data once per request.
     *
     * Values flashed on the previous request become 'old' and stay readable
     * for this request. Values that were already old are removed.
     *
     * A session started outside start(), by a direct session_start(), is aged
     * on the first call to this API, so if a request never calls it, flash
     * data lasts one request longer.
     *
     * @return void
     */
    private static function age_flash(): void {
        if (self::$flash_aged || !isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        self::$flash_aged = true;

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

    /**
     * Determine whether a controller method is marked #[Trongate_stateless],
     * directly or through its class or any parent class.
     *
     * Results are cached per class and method, which matters for long-running
     * workers that serve many requests from one process.
     *
     * @param string $class Controller class name.
     * @param string $method Method name on the controller.
     * @return bool True if the framework should not start a session automatically.
     */
    public static function is_stateless(string $class, string $method): bool {
        $key = $class . '::' . $method;
        if (isset(self::$stateless_cache[$key])) {
            return self::$stateless_cache[$key];
        }

        $stateless = method_exists($class, $method)
            && !empty((new \ReflectionMethod($class, $method))->getAttributes(Trongate_stateless::class));

        $ref_class = new \ReflectionClass($class);
        while (!$stateless && $ref_class !== false) {
            $stateless = !empty($ref_class->getAttributes(Trongate_stateless::class));
            $ref_class = $ref_class->getParentClass();
        }

        return self::$stateless_cache[$key] = $stateless;
    }

}
