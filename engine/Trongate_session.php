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
 */
final class Trongate_session {

    private static ?string $target_class = null;
    private static string $target_method = '';

    /** @var array<string, bool> Stateless lookups, keyed by 'Class::method'. */
    private static array $stateless_cache = [];

    /**
     * Record the controller and method this request will dispatch to.
     *
     * @param string|null $class Target controller class, or null when there is none.
     * @param string $method Target method name.
     * @return void
     */
    public static function set_target(?string $class, string $method = ''): void {
        self::$target_class = $class;
        self::$target_method = $method;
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
     * @return void
     */
    public static function start(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        $class = self::$target_class;
        if ($class !== null && method_exists($class, '_start_session')) {
            $class::_start_session(self::$target_method);
            return;
        }

        session_start();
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
