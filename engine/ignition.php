<?php
// Config files
require_once '../config/config.php';
require_once '../config/custom_routing.php';
require_once '../config/database.php';
require_once '../config/site_owner.php';

// Make the $databases array globally accessible
// This is required for multi-database functionality
if (isset($databases)) {
    $GLOBALS['databases'] = $databases;
}

// Enhanced autoloader - supports both engine classes and module classes
spl_autoload_register(function ($class_name) {
    // Priority 1: Check engine directory for core framework classes
    $file = __DIR__ . '/' . $class_name . '.php';
    if (file_exists($file)) {
        require_once $file;
        return true;
    }
    
    // Priority 2: Check modules directory for module-based classes
    // This enables "everything is a module" philosophy (e.g., Db, future SQLite, Postgres, etc.)
    $module_name = strtolower($class_name);
    $module_file = __DIR__ . '/../modules/' . $module_name . '/' . $class_name . '.php';
    if (file_exists($module_file)) {
        require_once $module_file;
        return true;
    }
    
    return false;
});

/**
 * Retrieves the URL segments after processing custom routes.
 *
 * @return array Returns an associative array with 'assumed_url' and 'segments'.
 */
function get_segments(): array {
    // Figure out how many segments need to be ditched
    $pseudo_url = str_replace('://', '', BASE_URL);
    $pseudo_url = rtrim($pseudo_url, '/');
    $bits = explode('/', $pseudo_url);
    $num_bits = count($bits);
    if ($num_bits > 1) {
        $num_segments_to_ditch = $num_bits - 1;
    } else {
        $num_segments_to_ditch = 0;
    }
    $assumed_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    $assumed_url = attempt_custom_routing($assumed_url);
    $data['assumed_url'] = $assumed_url;
    $assumed_url = str_replace('://', '', $assumed_url);
    $assumed_url = rtrim($assumed_url, '/');
    $segments = explode('/', $assumed_url);
    // Remove base segments efficiently
    $data['segments'] = array_slice($segments, $num_segments_to_ditch);
    return $data;
}

/**
 * Cached custom-route matching with support for (:num), (:any) and (:all) wildcards.
 *
 * Wildcards and their named backreferences:
 *   (:num) → (\d+)          — matches numeric segments, accessible via $1 or $num
 *   (:any) → ([^\/]+)       — matches single segments, accessible via $2 or $any
 *   (:all) → (.*)           — matches everything (must be final segment), accessible via $3 or $all
 *
 * @param string $url The original target URL to potentially replace.
 * @return string Returns the updated URL if a custom route match is found, otherwise returns the original URL.
 */
function attempt_custom_routing(string $url): string {
    static $routes = [];
    if (empty($routes)) {
        if (!defined('CUSTOM_ROUTES') || empty(CUSTOM_ROUTES)) {
            return $url;
        }
        foreach (CUSTOM_ROUTES as $pattern => $dest) {
            // Wildcard definitions: token => [regex_pattern, short_name]
            $wildcard_specs = [
                '(:num)' => ['(\d+)', 'num'],
                '(:any)' => ['([^\/]+)', 'any'],
                '(:all)' => ['(.*)', 'all']
            ];
            $regex_pattern = $pattern;
            $wildcard_order = [];
            foreach ($wildcard_specs as $token => [$regex_part, $name]) {
                $pos = strpos($regex_pattern, $token);
                if ($pos !== false) {
                    $wildcard_order[$name] = $pos;
                }
                $regex_pattern = str_replace($token, $regex_part, $regex_pattern);
            }
            $regex = '#^' . strtr($regex_pattern, ['/' => '\/']) . '$#';
            asort($wildcard_order);
            $routes[] = [$regex, $dest, array_keys($wildcard_order)];
        }
    }
    $path = ltrim(parse_url($url, PHP_URL_PATH) ?: '/', '/');
    $base_path = ltrim(parse_url(BASE_URL, PHP_URL_PATH) ?: '/', '/');
    if ($base_path !== '' && strpos($path, $base_path) === 0) {
        $path = substr($path, strlen($base_path));
    }
    foreach ($routes as [$regex, $dest, $wildcard_names]) {
        if (preg_match($regex, $path, $matches)) {
            $match_count = count($matches);
            for ($i = 1; $i < $match_count; $i++) {
                $dest = str_replace('$' . $i, $matches[$i], $dest);
            }
            foreach ($wildcard_names as $idx => $name) {
                $dest = str_replace('$' . $name, $matches[$idx + 1], $dest);
            }
            return rtrim(BASE_URL . $dest, '/');
        }
    }
    return $url;
}

// Define core constants
define('APPPATH', str_replace("\\", "/", dirname(dirname(__FILE__)) . '/'));
define('REQUEST_TYPE', $_SERVER['REQUEST_METHOD']);

// Process URL and routing
$data = get_segments();
define('SEGMENTS', $data['segments']);
define('ASSUMED_URL', $data['assumed_url']);

/**
 * Decide whether this request runs without a session.
 *
 * Asset requests (vendor and module assets) run without one unless
 * INTERCEPTORS are configured, since an interceptor may check the session
 * before serving a protected asset. Other requests are checked against the
 * STATELESS_ROUTES config list, matching both the requested path and the
 * routed module/method path (after custom routing), without the query string.
 * An entry matches that path and everything below it, so 'chirps' covers every
 * method on the chirps module and 'reports/feed' covers that one method.
 * '*' matches any characters, including '/', so 'api/*' covers everything
 * under api/. A requested-path entry applies to whatever that URL routes to.
 *
 * @return bool True if no session should be started.
 */
function is_stateless_request(): bool {
    $url_path = parse_url(ASSUMED_URL, PHP_URL_PATH) ?: '';
    $is_asset = strpos($url_path, '/vendor/') !== false
        || strpos($url_path, MODULE_ASSETS_TRIGGER) !== false;

    if ($is_asset) {
        // A malformed INTERCEPTORS value counts as configured: keep the session.
        $has_interceptors = defined('INTERCEPTORS')
            && (!is_array(INTERCEPTORS) || INTERCEPTORS !== []);
        return !$has_interceptors;
    }

    if (!defined('STATELESS_ROUTES') || !is_array(STATELESS_ROUTES) || STATELESS_ROUTES === []) {
        return false;
    }

    // Requested path, relative to BASE_URL
    $request_path = trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '', '/');
    $base_path = trim(parse_url(BASE_URL, PHP_URL_PATH) ?: '', '/');
    if ($base_path !== '' && strpos($request_path, $base_path) === 0) {
        $rest = substr($request_path, strlen($base_path));
        if ($rest === '' || $rest[0] === '/') {
            $request_path = trim($rest, '/');
        }
    }

    // Routed path, as Core will resolve it
    $segments = array_slice(SEGMENTS, 1);
    $last = count($segments) - 1;
    if ($last >= 0) {
        $segments[$last] = explode('?', $segments[$last])[0];
    }
    $segments[0] = ($segments[0] ?? '') !== '' ? $segments[0] : DEFAULT_MODULE;
    $segments[1] = ($segments[1] ?? '') !== '' ? $segments[1] : DEFAULT_METHOD;
    $routed_path = implode('/', $segments);

    $paths = [strtolower($request_path), strtolower(rtrim($routed_path, '/'))];

    foreach (STATELESS_ROUTES as $route) {
        if (!is_string($route)) {
            continue;
        }
        $route = strtolower(trim($route, '/'));
        if ($route === '') {
            continue;
        }

        if (strpos($route, '*') !== false) {
            $regex = '#^' . str_replace('\\*', '.*', preg_quote($route, '#')) . '$#';
        } else {
            $regex = '#^' . preg_quote($route, '#') . '(/.*)?$#';
        }

        foreach ($paths as $path) {
            if (preg_match($regex, $path)) {
                return true;
            }
        }
    }

    return false;
}

if (!is_stateless_request()) {
    session_start();
}

// Helper files - Load after constants are defined
require_once 'tg_helpers/flashdata_helper.php';
require_once 'tg_helpers/form_helper.php';
require_once 'tg_helpers/string_helper.php';
require_once 'tg_helpers/url_helper.php';
require_once 'tg_helpers/utilities_helper.php';

/* --------------------------------------------------------------
 * Interceptor execution (early hooks)
 * -------------------------------------------------------------- */
if (defined('INTERCEPTORS') && is_array(INTERCEPTORS)) {
    foreach (INTERCEPTORS as $module => $method) {
        $controller_path = APPPATH . "modules/{$module}/" . ucfirst($module) . '.php';

        if (!is_file($controller_path)) {
            throw new RuntimeException("Interceptor controller not found: {$controller_path}");
        }

        require_once $controller_path;

        $class = ucfirst($module);
        if (!class_exists($class, false)) {
            throw new RuntimeException("Interceptor class {$class} not defined");
        }

        $instance = new $class($module);

        if (!is_callable([$instance, $method])) {
            throw new RuntimeException("Interceptor method {$class}::{$method} is not callable");
        }

        $instance->{$method}();
    }
}
