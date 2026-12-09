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
 * Runs twice: once with INTERCEPTORS configured (an auth guard that starts
 * the session itself and denies a protected module asset without a logged-in
 * session), once without.
 *
 * Exits 1 if any response contains a PHP error or a required behaviour
 * (listed in $required) fails, otherwise 0. Other differences are printed,
 * not failed: some are expected (that is the point of the change), and you
 * read them.
 */

$root = dirname(__DIR__, 2);
$base_ref = $argv[1] ?? 'origin/master';

// Guard interceptor: reports the session in a header. It protects probe_state's
// assets, and since assets get no session, it starts one itself to check the login.
$probe_guard_header = "if (strpos(ASSUMED_URL, 'probe_state_module') !== false && session_status() !== PHP_SESSION_ACTIVE) { session_start(); }"
    . " header('X-Guard: ' . (session_status() === PHP_SESSION_ACTIVE ? 'session' : 'none') . ' uid=' . (\$_SESSION['uid'] ?? '-'));"
    . " if (strpos(ASSUMED_URL, 'probe_state_module') !== false && !isset(\$_SESSION['uid'])) { http_response_code(403); die('denied'); }";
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
    // Protected asset: the guard interceptor denies it without a logged-in session
    'modules/probe_state/css/x.css' => "/* probe_state css */\n",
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
    // Interceptor: reports the session in a header, guards probe_state's assets
    'modules/probe_guard/Probe_guard.php' => <<<PHP
<?php
class Probe_guard extends Trongate {
    public function check(): void { {$probe_guard_header} }
}
PHP,
    'vendor/probe/x.css' => "/* vendor css */\n",
];

$config_lists = "\ndefine('STATELESS_ROUTES', ['probe_api', 'probe_hybrid/feed']);\n";
$rounds = [
    'with INTERCEPTORS' => $config_lists . "define('INTERCEPTORS', ['probe_guard' => 'check']);\n",
    'without INTERCEPTORS' => $config_lists,
];

$routes = <<<'PHP'
<?php
$routes = [
    'tg-admin' => 'login/login/tg-admin',
    'api/v1/items/(:num)' => 'probe_api/item/$1',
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
    ['BOM controller', '/probe_bom', false],
    ['constructor guard', '/probe_ctor', false],
    ['unknown module', '/zzz', false],
    ['private-ish method', '/probe_state/_secret', false],
    ['module asset', '/probe_api_module/css/x.css', false],
    ['module asset, logged in', '/probe_api_module/css/x.css', true],
    ['vendor asset', '/vendor/probe/x.css', false],
    ['protected asset', '/probe_state_module/css/x.css', false],
    ['protected asset, logged in', '/probe_state_module/css/x.css', true],
];

// Behaviour the working tree must show: [round, case label, text the summary must start with]
$required = [
    // A guard that starts the session itself still authenticates a logged-in user's asset
    ['with INTERCEPTORS', 'protected asset, logged in', '200 cookie=no guard=[session uid=42]'],
    ['with INTERCEPTORS', 'protected asset', '403'],
    // Assets start no session, with or without interceptors
    ['with INTERCEPTORS', 'module asset', '200 cookie=no guard=[none uid=-]'],
    ['with INTERCEPTORS', 'vendor asset', '200 cookie=no guard=[none uid=-]'],
    ['without INTERCEPTORS', 'module asset', '200 cookie=no guard=[-]'],
    ['without INTERCEPTORS', 'vendor asset', '200 cookie=no guard=[-]'],
    ['without INTERCEPTORS', 'protected asset, logged in', '200 cookie=no guard=[-]'],
    // Listed routes start no session
    ['with INTERCEPTORS', 'listed module', '200 cookie=no guard=[none uid=-]'],
    ['without INTERCEPTORS', 'listed module', '200 cookie=no guard=[-]'],
];

require __DIR__ . '/smoke_support.php';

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
$servers = [];
$errors = 0;
$failures = 0;

try {
    // Base: base_ref's engine and config; this tree's modules and public, so only engine/config differ
    $base_src = $tmp . '/base_src';
    mkdir($base_src, 0700, true);
    $tar = $tmp . '/base.tar';
    exec('git -C ' . escapeshellarg($root) . ' archive -o ' . escapeshellarg($tar) . ' ' . escapeshellarg($base_ref) . ' engine config', $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException("git archive {$base_ref} failed");
    }
    exec('tar -xf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($base_src), $out, $rc);
    foreach (['modules', 'public'] as $d) {
        smoke_copy($root . '/' . $d, $base_src . '/' . $d);
    }

    $round_no = 0;
    foreach ($rounds as $round => $config_append) {
        $round_no++;
        $round_servers = [];
        $base_dir = "{$tmp}/base{$round_no}";
        $head_dir = "{$tmp}/head{$round_no}";
        smoke_copy($base_src, $base_dir);
        foreach (['config', 'engine', 'modules', 'public'] as $d) {
            smoke_copy($root . '/' . $d, $head_dir . '/' . $d);
        }
        $servers[] = $round_servers['base'] = smoke_start($base_dir, $fixtures, $config_append, $routes);
        $servers[] = $round_servers['head'] = smoke_start($head_dir, $fixtures, $config_append, $routes);

        // Log in once on each variant to get a session cookie
        $cookies = [];
        foreach ($round_servers as $name => [, $port]) {
            $cookies[$name] = smoke_get($port, '/probe_state/login')['set_cookie'];
        }

        echo "\n== {$round}\n";
        printf("  %-30s | %-50s | %s\n", 'case', $base_ref, 'working tree');
        echo str_repeat('-', 140), "\n";
        foreach ($cases as [$label, $path, $with_cookie]) {
            $line = [];
            foreach ($round_servers as $name => [, $port]) {
                $res = smoke_get($port, $path, $with_cookie ? $cookies[$name] : null);
                $line[$name] = smoke_summary($res);
                if (str_contains($line[$name], 'PHP-ERROR')) {
                    $errors++;
                }
            }
            $mark = $line['base'] === $line['head'] ? ' ' : '*';
            foreach ($required as [$req_round, $req_label, $req_text]) {
                if ($req_round === $round && $req_label === $label && !str_starts_with($line['head'], $req_text)) {
                    $failures++;
                    $mark = '✗';
                    $line['head'] .= "   (required: {$req_text}…)";
                }
            }
            printf("%s %-30s | %-50s | %s\n", $mark, $label, $line['base'], $line['head']);
        }
    }

    echo "\n* = differs from {$base_ref}, ✗ = required behaviour missing.\n";
    echo $errors ? "{$errors} PHP error(s).\n" : "No PHP errors.\n";
    echo $failures ? "{$failures} required behaviour(s) missing.\n" : "All required behaviours present.\n";
} finally {
    foreach ($servers as $server) {
        smoke_stop($server);
    }
    smoke_remove($tmp);
}

exit($errors || $failures ? 1 : 0);
