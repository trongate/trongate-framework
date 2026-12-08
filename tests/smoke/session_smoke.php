<?php
/**
 * Session smoke test: master's engine vs this working tree.
 *
 * Builds two copies of the app that differ only in engine/ (and the
 * STATELESS_ROUTES default in config.php), adds the same probe modules to both,
 * serves each with PHP's built-in server and crawls the same URLs on both.
 * Prints one line per request side by side and marks the lines that differ.
 *
 * Usage: php tests/smoke/session_smoke.php [base-ref]   (default: origin/master)
 *
 * Exits 1 if any response contains a PHP error, otherwise 0. Differences are
 * printed, not failed: some are expected (that is the point of the change),
 * and you read them.
 */

$root = dirname(__DIR__, 2);
$base_ref = $argv[1] ?? 'origin/master';

$probe_guard_header = "header('X-Guard: ' . (session_status() === PHP_SESSION_ACTIVE ? 'session' : 'none') . ' uid=' . (\$_SESSION['uid'] ?? '-'));";
$report = "echo static::class . '::' . __FUNCTION__ . ' session=' . (session_status() === PHP_SESSION_ACTIVE ? 'ACTIVE' : 'NONE');";

$fixtures = [
    // Stateful module: counts visits, can "log in"
    'modules/probe_state/Probe_state.php' => <<<PHP
<?php
class Probe_state extends Trongate {
    public function index(): void { \$_SESSION['n'] = (\$_SESSION['n'] ?? 0) + 1; {$report} echo ' n=' . \$_SESSION['n']; }
    public function login(): void { \$_SESSION['uid'] = 42; {$report} }
}
PHP,
    // Whole module listed in STATELESS_ROUTES
    'modules/probe_api/Probe_api.php' => <<<PHP
<?php
class Probe_api extends Trongate {
    public function index(): void { {$report} }
    public function item(): void { {$report} echo ' id=' . segment(3); }
}
PHP,
    'modules/probe_api/css/x.css' => "/* probe_api css */\n",
    // One method listed in STATELESS_ROUTES
    'modules/probe_hybrid/Probe_hybrid.php' => <<<PHP
<?php
class Probe_hybrid extends Trongate {
    public function index(): void { {$report} }
    public function feed(): void { {$report} }
}
PHP,
    // Child module of probe_hybrid (probe_hybrid-probe_kid)
    'modules/probe_hybrid/probe_kid/Probe_kid.php' => <<<PHP
<?php
class Probe_kid extends Trongate {
    public function index(): void { {$report} }
}
PHP,
    // Controller file with a UTF-8 BOM before <?php (output at load)
    'modules/probe_bom/Probe_bom.php' => "\xEF\xBB\xBF" . <<<PHP
<?php
class Probe_bom extends Trongate {
    public function index(): void { {$report} }
}
PHP,
    // Constructor guard
    'modules/probe_ctor/Probe_ctor.php' => <<<PHP
<?php
class Probe_ctor extends Trongate {
    public function __construct(?string \$module_name = null) {
        parent::__construct(\$module_name);
        http_response_code(403);
        echo 'ctor-denied';
        die();
    }
    public function index(): void { {$report} }
}
PHP,
    // Interceptor that observes the session in a response header
    'modules/probe_guard/Probe_guard.php' => <<<PHP
<?php
class Probe_guard extends Trongate {
    public function check(): void { {$probe_guard_header} }
}
PHP,
    'vendor/probe/x.css' => "/* vendor css */\n",
];

$config_append = <<<'PHP'

define('STATELESS_ROUTES', ['probe_api', 'probe_hybrid/feed', 'feeds/*']);
define('INTERCEPTORS', ['probe_guard' => 'check']);
PHP;

$routes = <<<'PHP'
<?php
$routes = [
    'tg-admin' => 'login/login/tg-admin',
    'api/v1/items/(:num)' => 'probe_api/item/$1',
    'feeds/latest' => 'probe_hybrid/index',
];
define('CUSTOM_ROUTES', $routes);
PHP;

// Each case: [label, path, send the cookie from /probe_state/login?]
$cases = [
    ['welcome', '/welcome', false],
    ['stateful', '/probe_state', false],
    ['stateful, logged in', '/probe_state', true],
    ['listed module', '/probe_api', false],
    ['listed module, logged in', '/probe_api', true],
    ['listed module method + arg', '/probe_api/item/7', false],
    ['listed module, query string', '/probe_api?page=2', false],
    ['listed module, upper case', '/PROBE_API', false],
    ['listed module, unknown method', '/probe_api/nosuchmethod', false],
    ['custom route to listed module', '/api/v1/items/9', false],
    ['listed method', '/probe_hybrid/feed', false],
    ['unlisted method, same module', '/probe_hybrid', false],
    ['child module', '/probe_hybrid-probe_kid', false],
    ['wildcard on request path', '/feeds/latest', false],
    ['BOM controller', '/probe_bom', false],
    ['constructor guard', '/probe_ctor', false],
    ['unknown module', '/zzz', false],
    ['private-ish method', '/probe_state/_secret', false],
    ['module asset', '/probe_api_module/css/x.css', false],
    ['module asset, logged in', '/probe_api_module/css/x.css', true],
    ['vendor asset', '/vendor/probe/x.css', false],
];

/**
 * Copy a directory tree.
 */
function smoke_copy(string $from, string $to): void {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    if (!is_dir($to)) {
        mkdir($to, 0700, true);
    }
    foreach ($items as $item) {
        $target = $to . '/' . $items->getSubPathname();
        $item->isDir() ? @mkdir($target, 0700, true) : copy($item->getPathname(), $target);
    }
}

/**
 * Recursively delete a directory.
 */
function smoke_remove(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

/**
 * Build one app variant, start a server for it and return [dir, port, process, pipes].
 */
function smoke_start(string $dir, array $fixtures, string $config_append, string $routes): array {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);

    $config = file_get_contents($dir . '/config/config.php');
    $config = preg_replace("/define\('BASE_URL',[^;]*;/", "define('BASE_URL', 'http://127.0.0.1:{$port}/');", $config);
    $config = preg_replace("/define\('STATELESS_ROUTES',[^;]*;/", '', $config);
    file_put_contents($dir . '/config/config.php', $config . $config_append);
    file_put_contents($dir . '/config/custom_routing.php', $routes);

    foreach ($fixtures as $path => $contents) {
        if (!is_dir(dirname($dir . '/' . $path))) {
            mkdir(dirname($dir . '/' . $path), 0700, true);
        }
        file_put_contents($dir . '/' . $path, $contents);
    }

    // Router: serve real files under public/, send the rest to index.php
    file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$file = __DIR__ . '/public' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_URI'] !== '/' && is_file($file)) {
    return false;
}
chdir(__DIR__ . '/public');
require 'index.php';
PHP);

    $sessions = $dir . '/sessions';
    mkdir($sessions, 0700);
    $proc = proc_open([
        PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-d', 'display_errors=1',
        '-d', 'error_reporting=' . E_ALL, '-S', "127.0.0.1:{$port}", '-t', $dir . '/public', $dir . '/router.php',
    ], [1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes);

    for ($i = 0; $i < 50; $i++) {
        $c = @fsockopen('127.0.0.1', $port);
        if ($c) {
            fclose($c);
            break;
        }
        usleep(100000);
    }

    return [$dir, $port, $proc];
}

/**
 * GET a path; returns status, set-cookie, guard header, body.
 */
function smoke_get(int $port, string $path, ?string $cookie = null): array {
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'follow_location' => 0,
        'ignore_errors' => true,
        'header' => $cookie ? "Cookie: {$cookie}\r\n" : '',
        'timeout' => 10,
    ]]);
    $body = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $headers = $http_response_header ?? [];
    $status = 0;
    $set_cookie = null;
    $guard = '-';
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $set_cookie = trim(explode(';', substr($h, 11))[0]);
        } elseif (stripos($h, 'X-Guard:') === 0) {
            $guard = trim(substr($h, 8));
        }
    }
    return ['status' => $status, 'set_cookie' => $set_cookie, 'guard' => $guard, 'body' => (string) $body];
}

/**
 * One-line summary of a response.
 */
function smoke_summary(array $r): string {
    $body = $r['body'];
    if (preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)\b/', $body)) {
        $shown = 'PHP-ERROR';
    } elseif (preg_match('/\w+::\w+ session=\w+( n=\d+| id=\d*)?/', $body, $m)) {
        $shown = $m[0];
    } elseif (str_contains($body, 'Enjoy Trongate!')) {
        $shown = 'welcome-page';
    } elseif (str_contains($body, '/* ')) {
        $shown = 'css';
    } else {
        $shown = trim(substr(preg_replace('/\s+/', ' ', strip_tags($body)), 0, 24));
    }
    return sprintf('%d cookie=%s guard=[%s] %s', $r['status'], $r['set_cookie'] ? 'set' : 'no', $r['guard'], $shown);
}

$tmp = sys_get_temp_dir() . '/trongate_smoke_' . bin2hex(random_bytes(6));
$base_dir = $tmp . '/base';
$head_dir = $tmp . '/head';
$servers = [];
$errors = 0;

try {
    // Base: the whole app at base_ref, then this tree's modules/public so only engine/config differ
    mkdir($base_dir, 0700, true);
    $tar = $tmp . '/base.tar';
    exec('git -C ' . escapeshellarg($root) . ' archive -o ' . escapeshellarg($tar) . ' ' . escapeshellarg($base_ref) . ' engine config', $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException("git archive {$base_ref} failed");
    }
    exec('tar -xf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($base_dir), $out, $rc);
    foreach (['modules', 'public'] as $d) {
        smoke_copy($root . '/' . $d, $base_dir . '/' . $d);
    }
    // Head: this working tree
    foreach (['config', 'engine', 'modules', 'public'] as $d) {
        smoke_copy($root . '/' . $d, $head_dir . '/' . $d);
    }

    $servers['base'] = smoke_start($base_dir, $fixtures, $config_append, $routes);
    $servers['head'] = smoke_start($head_dir, $fixtures, $config_append, $routes);

    // Log in once on each variant to get a session cookie
    $cookies = [];
    foreach ($servers as $name => [, $port]) {
        $cookies[$name] = smoke_get($port, '/probe_state/login')['set_cookie'];
    }

    printf("%-32s | %-50s | %s\n", 'case', $base_ref, 'working tree');
    echo str_repeat('-', 140), "\n";
    foreach ($cases as [$label, $path, $with_cookie]) {
        $line = [];
        foreach ($servers as $name => [, $port]) {
            $res = smoke_get($port, $path, $with_cookie ? $cookies[$name] : null);
            $line[$name] = smoke_summary($res);
            if (str_contains($line[$name], 'PHP-ERROR')) {
                $errors++;
            }
        }
        printf("%s %-30s | %-50s | %s\n", $line['base'] === $line['head'] ? ' ' : '*', $label, $line['base'], $line['head']);
    }
    echo "\n* = differs. ", $errors ? "{$errors} PHP error(s).\n" : "No PHP errors.\n";
} finally {
    foreach ($servers as [, , $proc]) {
        proc_terminate($proc);
        proc_close($proc);
    }
    smoke_remove($tmp);
}

exit($errors ? 1 : 0);
