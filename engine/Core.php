<?php
/**
 * Core Framework Dispatcher
 * 
 * The main request router that handles three types of requests:
 * 1. Vendor assets (/vendor/library/file.css) - serves third-party library files
 * 2. Module assets (module_module/js/script.js) - serves assets from module directories
 * 3. Controller requests - standard MVC routing to controllers and methods
 * 
 * Supports complex module structures including parent/child modules (e.g., cars-accessories).
 * Instantiated on every request immediately after framework bootstrap.
 *
 * REQUEST LIFECYCLE (controller requests):
 * 1. Resolve the route: module, controller, method, or the ERROR_404 route.
 * 2. Make the session decision once, through Trongate_session, for that target.
 * 3. Run INTERCEPTORS. They see the session the route asked for, and can call
 *    Trongate_session::start() if they need one on a stateless route.
 * 4. Dispatch: error page, dev-mode SQL transfer, or the controller method.
 *
 * Asset requests run INTERCEPTORS but never start a session automatically.
 */
class Core {

    protected $current_module = DEFAULT_MODULE;
    protected $current_controller;
    protected $current_method = DEFAULT_METHOD;
    protected ?\ReflectionMethod $current_method_reflection = null;

    /**
     * True when the route fell back to the ERROR_404 route. The 404 status is
     * sent after INTERCEPTORS run, exactly as before routes were resolved early.
     */
    private bool $serving_error_page = false;

    /**
     * Constructor for the Core class.
     * Depending on the URL, serves either vendor assets, controller content, or module assets.
     */
    public function __construct() {
        // Initialize controller name based on module name
        $this->current_controller = ucfirst($this->current_module);

        if (strpos(ASSUMED_URL, '/vendor/')) {
            Trongate_session::set_target(null);
            $this->run_interceptors();
            $this->serve_vendor_asset();
        } elseif (strpos(ASSUMED_URL, MODULE_ASSETS_TRIGGER) === false) {
            $this->serve_controller();
        } else {
            Trongate_session::set_target(null);
            $this->run_interceptors();
            $this->serve_module_asset();
        }
    }

    /**
     * Serve controller class.
     * Optimized for Trongate v2: Handles query params, dev-mode SQL transfers, 
     * and strictly blocks underscore methods from URL access.
     *
     * The route is resolved before INTERCEPTORS run, so the session decision is
     * made once, for the controller and method that will actually be dispatched:
     * the requested one, or the ERROR_404 route.
     */
    private function serve_controller(): void {
        $controller_path = $this->resolve_route();

        Trongate_session::set_target($this->current_controller, $this->current_method);
        Trongate_session::start_for_target();
        $this->run_interceptors();

        if ($this->serving_error_page) {
            http_response_code(404);
        } elseif (strtolower(ENV) === 'dev') {
            $this->attempt_sql_transfer($controller_path);
        }

        $this->invoke_controller_method();
    }

    /**
     * Resolve the module, controller and method for this request.
     *
     * Loads the controller file and checks that the method exists and is public.
     * Anything that can't be dispatched falls back to the ERROR_404 route, which
     * becomes the current route. Nothing is output here, so this can run before
     * INTERCEPTORS; the 404 status is sent in serve_controller().
     *
     * @return string The path to the controller file that will be dispatched
     */
    private function resolve_route(): string {
        $segments = SEGMENTS;

        // Parse and sanitize module from segments
        if (isset($segments[1])) {
            $module_with_no_params = explode('?', $segments[1])[0];
            // Security: Ensure module name is only alphanumeric/hyphen/underscore
            $this->current_module = !empty($module_with_no_params) ? preg_replace('/[^a-z0-9-_]/', '', strtolower($module_with_no_params)) : $this->current_module;
            $this->current_controller = ucfirst($this->current_module);
        }

        // Parse and validate method from segments  
        if (isset($segments[2])) {
            $method_with_no_params = explode('?', $segments[2])[0];
            $this->current_method = !empty($method_with_no_params) ? strtolower($method_with_no_params) : $this->current_method;

            // Security: Explicitly block methods starting with _ from URL access
            if (str_starts_with($this->current_method, '_')) {
                return $this->route_to_error_404();
            }
        }

        $controller_path = $this->get_controller_path();
        if ($this->serving_error_page) {
            return $controller_path;
        }

        require_once $controller_path;

        if (!method_exists($this->current_controller, $this->current_method)) {
            return $this->route_to_error_404();
        }

        // Private and protected methods can never be invoked via the URL.
        // Only public methods are reachable from the dispatcher — anything
        // else is treated as a non-existent page (404), exactly like the
        // underscore shortcut above.
        $method = new \ReflectionMethod($this->current_controller, $this->current_method);
        if (!$method->isPublic()) {
            return $this->route_to_error_404();
        }

        $this->current_method_reflection = $method;
        return $controller_path;
    }

    /**
     * Get the correct controller path, handling child modules and 404 fallbacks.
     *
     * @return string The path to the controller file
     */
    private function get_controller_path(): string {
        $controller_path = '../modules/' . $this->current_module . '/' . $this->current_controller . '.php';

        if (file_exists($controller_path)) {
            return $controller_path;
        }

        // Try child controller
        $child_path = $this->try_child_controller();
        if ($child_path !== null) {
            return $child_path;
        }

        // All options exhausted
        return $this->route_to_error_404();
    }

    /**
     * Attempt to find a child controller.
     *
     * @return string|null The controller path if found, null otherwise
     */
    private function try_child_controller(): ?string {
        $bits = explode('-', $this->current_controller);

        if (count($bits) === 2 && strlen($bits[1]) > 0) {
            $parent_module = strtolower($bits[0]);
            $child_module = strtolower($bits[1]);
            $this->current_controller = ucfirst($bits[1]);
            
            $controller_path = '../modules/' . $parent_module . '/' . $child_module . '/' . ucfirst($bits[1]) . '.php';
            
            if (file_exists($controller_path)) {
                return $controller_path;
            }
        }

        return null;
    }

    /**
     * Point the current route at the ERROR_404 route (module/method) defined in config.
     *
     * Its controller then goes through the same session decision, INTERCEPTORS
     * and invocation as any other route.
     *
     * @return string The path to the ERROR_404 controller file
     */
    private function route_to_error_404(): string {
        list($module, $method) = explode('/', ERROR_404);
        $controller_path = '../modules/' . $module . '/' . ucfirst($module) . '.php';

        require_once $controller_path;

        $this->serving_error_page = true;
        $this->current_module = $module;
        $this->current_controller = ucfirst($module);
        $this->current_method = $method;
        $this->current_method_reflection = new \ReflectionMethod($this->current_controller, $method);

        return $controller_path;
    }

    /**
     * Invoke the target controller method.
     * 
     * Checks required parameters via reflection, instantiates the controller class
     * with the module name, and executes the requested method. If the method requires
     * arguments that the framework does not provide, a 403 response is returned
     * matching block_url() behavior.
     * 
     * ARCHITECTURE:
     * Controllers extending Trongate receive the module name via constructor parameter.
     * They must call parent::__construct($module_name) to initialize framework features.
     * Any session was started in serve_controller(), before instantiation, so
     * controller constructors can still read $_SESSION on stateful routes.
     * 
     * V2 AND METHOD ARGUMENTS:
     * URL segments are no longer passed as method arguments, so a public method that
     * requires arguments can never be reached from a URL. That case is detected from the
     * method signature and rejected before the call is made, leaving any ArgumentCountError
     * raised by the application itself to surface as the genuine error that it is.
     * 
     * PERFORMANCE:
     * Near-zero overhead - direct instantiation and method invocation, plus one
     * required-parameter count on the ReflectionMethod that resolve_route() has
     * already built (for the ERROR_404 route too). No exception handling on the normal execution path.
     * 
     * @return void
     */
    private function invoke_controller_method(): void {
        $controller_class = $this->current_controller;
        $method = $this->current_method_reflection;

        // A public method that requires arguments can never be reached from a URL,
        // because the dispatcher supplies none. This is decided here, from the method
        // signature, rather than by catching \ArgumentCountError around the call: a
        // catch at this level also swallows the ArgumentCountError raised by the
        // application's own code (a model method called with too few arguments is the
        // usual case) and reports it as direct URL access, which sends developers
        // looking in the wrong place.
        if ($method->getNumberOfRequiredParameters() > 0) {
            if (defined('ENV') && strtolower(ENV) === 'dev') {
                $num_required = $method->getNumberOfRequiredParameters();
                http_response_code(500);
                die('ArgumentCountError: ' . $this->current_module . '/' . $this->current_method . ' requires ' . $num_required . ' argument(s) and can never be reached by direct URL access. Use segment() to read values from the URL, or call this method from another controller.');
            } else {
                http_response_code(403);
                die('403 Forbidden - Direct URL access not permitted');
            }
        }

        $controller_instance = new $controller_class($this->current_module);
        $controller_instance->{$this->current_method}();
    }

    /**
     * Run the INTERCEPTORS defined in config, in order.
     *
     * Interceptors never start a session themselves: the session decision was
     * already made for the target route. One that needs a session on a stateless
     * route (or on an asset request) calls Trongate_session::start().
     *
     * @return void
     */
    private function run_interceptors(): void {
        if (!defined('INTERCEPTORS') || !is_array(INTERCEPTORS)) {
            return;
        }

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

    /**
     * Attempt SQL transfer for Module Import Wizard.
     *
     * @param string $controller_path The path to the controller
     * @return void
     */
    private function attempt_sql_transfer(string $controller_path): void {
        $ditch = $this->current_controller . '.php';
        $dir_path = str_replace($ditch, '', $controller_path);

        $files = [];
        foreach (glob($dir_path . "*.sql") as $file) {
            $files[] = $file;
        }

        if (count($files) > 0) {
            Trongate_session::start();
            $_SESSION['tg_return_url'] = current_url();      // For redirecting back
            $_SESSION['tg_target_module'] = $this->current_module;  // For finding SQL files
            redirect('trongate_control');
        }
    }

    /**
     * Serve vendor assets from the vendor directory.
     *
     * @return void
     */
    private function serve_vendor_asset(): void {
        $vendor_file_path = explode('/vendor/', ASSUMED_URL)[1];
        $vendor_file_path = '../vendor/' . $vendor_file_path;
        
        try {
            $vendor_file_path = $this->sanitize_file_path($vendor_file_path, '../vendor/');
            
            if (file_exists($vendor_file_path)) {
                if (strpos($vendor_file_path, '.css')) {
                    $content_type = 'text/css';
                } else {
                    $content_type = 'text/plain';
                }

                header('Content-type: ' . $content_type);
                $contents = file_get_contents($vendor_file_path);
                echo $contents;
                die();
            } else {
                die('Vendor file not found.');
            }
        } catch (Exception $e) {
            die($e->getMessage());
        }
    }

    /**
     * Serve module assets with comprehensive security validation.
     *
     * @return void
     */
    private function serve_module_asset(): void {
        $url_segments = SEGMENTS;

        foreach ($url_segments as $url_segment_key => $url_segment_value) {
            $pos = strpos($url_segment_value, MODULE_ASSETS_TRIGGER);

            if (is_numeric($pos)) {
                $target_module = str_replace(MODULE_ASSETS_TRIGGER, '', $url_segment_value);
                $file_name = $url_segments[count($url_segments) - 1];

                // URL Decoding & Initial Validation
                $target_module = urldecode($target_module);
                $file_name = urldecode($file_name);
                
                // Check for null byte injection attacks
                if (strpos($target_module, "\0") !== false || strpos($file_name, "\0") !== false) {
                    http_response_code(400);
                    die('Invalid request');
                }
                
                // Validate module name - only alphanumeric, hyphens, underscores allowed
                if (!preg_match('/^[a-zA-Z0-9_-]+$/', $target_module)) {
                    http_response_code(400);
                    die('Invalid module name');
                }
                
                // Validate filename - prevent directory traversal in filename itself
                if (strpos($file_name, '..') !== false || 
                    strpos($file_name, './') !== false || 
                    strpos($file_name, '\\') !== false) {
                    http_response_code(400);
                    die('Invalid file name');
                }

                // Build target directory path with validation
                $target_dir = '';
                for ($i = $url_segment_key + 1; $i < count($url_segments) - 1; $i++) {
                    $segment = urldecode($url_segments[$i]);
                    
                    // Validate each directory segment for traversal attempts
                    if (strpos($segment, '..') !== false || 
                        strpos($segment, "\0") !== false ||
                        strpos($segment, '\\') !== false) {
                        http_response_code(400);
                        die('Invalid path');
                    }
                    
                    $target_dir .= $segment;
                    if ($i < count($url_segments) - 2) {
                        $target_dir .= '/';
                    }
                }

                // Require Subdirectories
                if (empty($target_dir)) {
                    http_response_code(403);
                    die('Access denied: assets must be in subdirectories');
                }

                // Directory Allowlist - Define allowed asset directories
                $allowed_asset_dirs = [
                  'assets',      // catch-all for miscellaneous assets
                  'audio',
                  'css',
                  'documents',
                  'download',
                  'downloads',
                  'files',
                  'fonts',
                  'icons',
                  'images',
                  'img',
                  'javascript',
                  'js',
                  'media',
                  'svg',
                  'uploads',
                  'video'
                ];
                
                // Extract first directory from path
                $dir_parts = explode('/', $target_dir);
                $first_dir = strtolower($dir_parts[0]);
                
                // Validate first directory is in allowlist
                if (!in_array($first_dir, $allowed_asset_dirs, true)) {
                    http_response_code(403);
                    die('Access denied: directory not allowed');
                }

                // Build asset path
                $asset_path = '../modules/' . strtolower($target_module) . '/' . $target_dir . '/' . $file_name;
                
                try {
                    // Sanitize path (handles realpath resolution and traversal)
                    $asset_path = $this->sanitize_file_path($asset_path, '../modules/');
                    
                    if (is_file($asset_path)) {
                        
                        // Post-Sanitization Path Validation
                        $real_modules_path = realpath('../modules/');
                        if (strpos($asset_path, $real_modules_path) !== 0) {
                            http_response_code(403);
                            die('Access denied: path outside modules directory');
                        }
                        
                        // Block symbolic links
                        if (is_link($asset_path)) {
                            http_response_code(403);
                            die('Access denied: symbolic links not allowed');
                        }
                        
                        // File Extension & Type Validation
                        $file_extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
                        $file_name_lower = strtolower($file_name);
                        
                        // Require file extension
                        if (empty($file_extension)) {
                            http_response_code(403);
                            die('Access denied: no file extension');
                        }
                        
                        // Comprehensive list of forbidden extensions
                        $forbidden_extensions = [
                            // PHP variants
                            'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps',
                            'pht', 'phar', 'inc',
                            // Server-side scripts
                            'sh', 'bash', 'cgi', 'pl', 'py', 'rb', 'asp', 'aspx', 'jsp',
                            // Configuration and sensitive files
                            'sql', 'env', 'ini', 'conf', 'config',
                            // Server configuration
                            'htaccess', 'htpasswd',
                            // Backup/temp files
                            'bak', 'backup', 'old', 'tmp', 'temp', 'swp',
                            // Executables
                            'exe', 'dll', 'so', 'bat', 'cmd', 'com'
                        ];
                        
                        // Block forbidden extensions
                        if (in_array($file_extension, $forbidden_extensions, true)) {
                            http_response_code(403);
                            die('Access denied: forbidden file type');
                        }
                        
                        // Block files with PHP in extension chain (e.g., file.php.txt)
                        if (preg_match('/\.php[^\/]*$/i', $file_name)) {
                            http_response_code(403);
                            die('Access denied: forbidden file type');
                        }
                        
                        // Block specific sensitive filenames
                        $sensitive_files = [
                            'api.json',
                            '.env',
                            '.env.local',
                            '.env.production',
                            '.htaccess',
                            '.htpasswd',
                            'config.php',
                            'database.php',
                            'config.ini',
                            'settings.php',
                            'composer.json',
                            'composer.lock',
                            'package.json',
                            'package-lock.json'
                        ];
                        
                        if (in_array($file_name_lower, $sensitive_files, true)) {
                            http_response_code(403);
                            die('Access denied: sensitive file');
                        }
                        
                        // Block hidden files (starting with .)
                        if (strpos(basename($file_name), '.') === 0) {
                            http_response_code(403);
                            die('Access denied: hidden file');
                        }
                        
                        // Browser Cache Headers
                        if (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && 
                            strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= filemtime($asset_path)) {
                                header('Last-Modified: '.gmdate('D, d M Y H:i:s',  filemtime($asset_path)).' GMT', true, 304);
                                die;
                        }
                        
                        // MIME Type Detection
                        $content_type = match($file_extension) {
                            // Text-based formats
                            'css' => 'text/css',
                            'js' => 'text/javascript',
                            'json' => 'application/json',
                            'xml' => 'application/xml',
                            'txt' => 'text/plain',
                            'html', 'htm' => 'text/html',
                            'md' => 'text/markdown',
                            
                            // Images
                            'svg' => 'image/svg+xml',
                            'jpg', 'jpeg' => 'image/jpeg',
                            'png' => 'image/png',
                            'gif' => 'image/gif',
                            'webp' => 'image/webp',
                            'ico' => 'image/x-icon',
                            'bmp' => 'image/bmp',
                            'tiff', 'tif' => 'image/tiff',
                            'avif' => 'image/avif',
                            
                            // Fonts
                            'woff' => 'font/woff',
                            'woff2' => 'font/woff2',
                            'ttf' => 'font/ttf',
                            'eot' => 'application/vnd.ms-fontobject',
                            'otf' => 'font/otf',
                            
                            // Audio/Video
                            'mp3' => 'audio/mpeg',
                            'mp4' => 'video/mp4',
                            'webm' => 'video/webm',
                            'ogg' => 'audio/ogg',
                            'wav' => 'audio/wav',
                            'avi' => 'video/x-msvideo',
                            'mov' => 'video/quicktime',
                            
                            // Documents
                            'pdf' => 'application/pdf',
                            'doc' => 'application/msword',
                            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                            'xls' => 'application/vnd.ms-excel',
                            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'ppt' => 'application/vnd.ms-powerpoint',
                            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                            
                            // Archives
                            'zip' => 'application/zip',
                            'rar' => 'application/x-rar-compressed',
                            'tar' => 'application/x-tar',
                            'gz' => 'application/gzip',
                            
                            // Fallback to mime_content_type for unknown extensions
                            default => mime_content_type($asset_path)
                        };

                        // Content Type Validation - Block dangerous content types
                        if (strpos(strtolower($content_type), 'php') !== false) {
                            http_response_code(403);
                            die('Access denied: forbidden content type');
                        }

                        // Send Headers and Content
                        header('Content-type: ' . $content_type);
                        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($asset_path)) . ' GMT');
                        header('X-Frame-Options: SAMEORIGIN');
                        header('X-Content-Type-Options: nosniff');
                        
                        // SVG-specific: Content Security Policy
                        if ($file_extension === 'svg') {
                            header("Content-Security-Policy: script-src 'none'; object-src 'none'; sandbox");
                        }
                        
                        // Send file content
                        readfile($asset_path);
                        die;
                    }

                    // Never expose directory existence through a successful response.
                    http_response_code(404);
                    die('Asset not found');
                } catch (Exception $e) {
                    // Don't expose internal paths in error messages
                    http_response_code(404);
                    die('Asset not found');
                }
            }
        }
    }

    /**
     * Sanitize and validate file paths to prevent directory traversal attacks.
     * 
     * Resolves paths to absolute real paths and ensures they remain within the
     * specified base directory. Supports parent-child module structure resolution
     * (converts 'parent-child' directory names to 'parent/child' paths).
     * 
     * SECURITY:
     * - Prevents directory traversal (../, ..\, etc.)
     * - Validates paths stay within base directory
     * - Handles symbolic links via realpath()
     * 
     * @param string $path Raw file path from URL
     * @param string $base_dir Allowed base directory (e.g., '../modules/')
     * @param bool $is_child_module Internal recursion flag for parent-child resolution
     * @return string Absolute validated real path
     * @throws Exception If path is invalid or outside base directory
     */
    private function sanitize_file_path(string $path, string $base_dir, bool $is_child_module = false): string {
        $real_base_dir = realpath($base_dir);
        $real_path = realpath($path);

        // Security Guard: Check if path exists and is within the allowed base directory
        if ((!$real_path || !str_starts_with($real_path, $real_base_dir)) && !$is_child_module) {
            
            // Priority 2: Standard resolution failed, attempt parent-child translation
            $real_path = $this->sanitize_file_path($path, $base_dir, true);

        } else if ($is_child_module) {

            // Essential v2 logic: Convert 'parent-child' in segment 2 to 'parent/child'
            $path_bits = explode('/', $path);
            if (isset($path_bits[2])) {
                $path_bits[2] = str_replace('-', '/', $path_bits[2]);
                $real_path = realpath(implode('/', $path_bits));
            }

            // Final Security Verification: Ensure the child path is valid and within bounds
            if (!$real_path || !str_starts_with($real_path, $real_base_dir)) {
                http_response_code(404);
                throw new Exception('Invalid file path or directory traversal detected.');
            }
        }

        return $real_path;
    }

}