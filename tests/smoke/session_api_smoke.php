<?php
/**
 * Session data API smoke test.
 *
 * Serves a copy of this working tree with probe modules and sends real HTTP
 * requests, carrying the session cookie from one request to the next like a
 * browser. Compares every response line with the expected output below.
 *
 * Usage: php tests/smoke/session_api_smoke.php
 *
 * Exits 1 on any mismatch or PHP error, otherwise 0.
 */

require __DIR__ . '/smoke_support.php';

$root = dirname(__DIR__, 2);
$status = "(session_status() === PHP_SESSION_ACTIVE ? 'ACTIVE' : 'NONE')";

$fixtures = [
    // Listed in STATELESS_ROUTES, so every session here starts lazily
    'modules/lazy/Lazy.php' => <<<PHP
<?php
class Lazy extends Trongate {
    public function idle(): void { echo 'idle session=' . {$status}; }
    public function read(): void {
        \$before = {$status};
        \$value = Trongate_session::get('missing', 'dflt');
        echo "before={\$before} after=" . {$status} . " value={\$value}";
    }
    public function data(): void {
        Trongate_session::set('a', 1);
        Trongate_session::set('n', null);
        \$out = [];
        \$out[] = 'get(a)=' . var_export(Trongate_session::get('a'), true);
        \$out[] = 'get(nope)=' . var_export(Trongate_session::get('nope', 'dflt'), true);
        \$out[] = 'get(n)=' . var_export(Trongate_session::get('n', 'dflt'), true);
        \$out[] = 'has(n)=' . var_export(Trongate_session::has('n'), true);
        \$out[] = 'has(nope)=' . var_export(Trongate_session::has('nope'), true);
        \$out[] = 'raw(a)=' . var_export(\$_SESSION['a'], true);
        Trongate_session::forget('a');
        \$out[] = 'forgot(a)=' . var_export(!Trongate_session::has('a'), true);
        Trongate_session::set('p', 'once');
        \$out[] = 'pull(p)=' . var_export(Trongate_session::pull('p'), true);
        \$out[] = 'has(p)=' . var_export(Trongate_session::has('p'), true);
        \$_SESSION['direct'] = 'yes';
        Trongate_session::flash('f', 'x');
        \$out[] = 'all=' . json_encode(array_keys(Trongate_session::all()));
        echo implode(' ', \$out);
    }
    public function flash_set(): void {
        Trongate_session::flash('notice', 'saved');
        Trongate_session::set('notice', 'plain');
        echo 'get_flash=' . Trongate_session::get_flash('notice', '-') . ' get=' . Trongate_session::get('notice', '-');
    }
    public function flash_read(): void {
        echo 'get_flash=' . Trongate_session::get_flash('notice', '-') . ' get=' . Trongate_session::get('notice', '-');
    }
    public function legacy_set(): void {
        Trongate_session::flash('api', 'kept');
        set_flashdata('first');
        echo 'set';
    }
    public function legacy_again(): void {
        \$api = Trongate_session::get_flash('api', '-');
        echo 'flashdata()=' . strip_tags((string) flashdata()) . " api={\$api}";
        set_flashdata('first');
    }
    public function legacy_show(): void {
        \$api = Trongate_session::get_flash('api', '-');
        echo 'flashdata()=' . strip_tags((string) flashdata()) . " api={\$api}";
    }
    public function remember(): void { Trongate_session::set('user', 'ann'); echo 'remembered'; }
    public function regen(): void {
        \$user = Trongate_session::get('user', '-');
        echo 'regenerated=' . var_export(Trongate_session::regenerate(), true) . " user={\$user}";
    }
    public function regen_cold(): void { echo 'regenerated=' . var_export(Trongate_session::regenerate(), true); }
    public function whoami(): void { echo 'user=' . Trongate_session::get('user', '-'); }
    public function logout(): void {
        Trongate_session::destroy();
        echo 'logged out, session=' . {$status} . ' data=' . count(\$_SESSION);
    }
}
PHP,
    'modules/lazy/css/site.css' => "/* lazy css */\n",
    // Stateful: the framework starts the session
    'modules/plain/Plain.php' => <<<PHP
<?php
class Plain extends Trongate {
    public function remember(): void { Trongate_session::set('user', 'bob'); echo 'remembered'; }
    public function whoami(): void { echo 'user=' . Trongate_session::get('user', '-') . ' raw=' . (\$_SESSION['user'] ?? '-'); }
    public function logout(): void {
        Trongate_session::destroy();
        echo 'logged out, session=' . {$status} . ' data=' . count(\$_SESSION);
    }
}
PHP,
    // Interceptor that uses the API on module asset requests only
    'modules/api_guard/Api_guard.php' => <<<PHP
<?php
class Api_guard extends Trongate {
    public function check(): void {
        if (strpos(ASSUMED_URL, MODULE_ASSETS_TRIGGER) === false) {
            return;
        }
        \$before = {$status};
        Trongate_session::set('seen', true);
        header("X-Guard: before={\$before} after=" . {$status});
    }
}
PHP,
];

$config_append = <<<'PHP'

define('STATELESS_ROUTES', ['lazy']);
define('INTERCEPTORS', ['api_guard' => 'check']);
PHP;

$routes = "<?php\ndefine('CUSTOM_ROUTES', []);\n";

// Each chain is a list of paths sent with one cookie jar
$chains = [
    'lazy start' => ['/lazy/idle', '/lazy/read', '/lazy/regen_cold'],
    'data methods' => ['/lazy/data'],
    'interceptor on an asset request sees the session (INTERCEPTORS configured)' => ['/lazy_module/css/site.css'],
    'flash survives exactly one more request' => ['/lazy/flash_set', '/lazy/flash_read', '/lazy/flash_read'],
    'legacy flashdata is independent' => ['/lazy/legacy_set', '/lazy/legacy_again', '/lazy/legacy_show', '/lazy/legacy_show'],
    'regenerate() keeps data, changes the ID' => ['/lazy/remember', '/lazy/regen', '/lazy/whoami'],
    'API and $_SESSION share data on a stateful route' => ['/plain/remember', '/plain/whoami'],
    'destroy() on a stateful route' => ['/plain/remember', '/plain/logout', '/plain/whoami'],
    'destroy() on a stateless route' => ['/lazy/remember', '/lazy/logout', '/lazy/whoami'],
];

$expected = <<<'TXT'
-- lazy start
/lazy/idle => 200 cookie=none guard=- idle session=NONE
/lazy/read => 200 cookie=new guard=- before=NONE after=ACTIVE value=dflt
/lazy/regen_cold => 200 cookie=same guard=- regenerated=false
-- data methods
/lazy/data => 200 cookie=new guard=- get(a)=1 get(nope)='dflt' get(n)=NULL has(n)=true has(nope)=false raw(a)=1 forgot(a)=true pull(p)='once' has(p)=false all=["n","direct"]
-- interceptor on an asset request sees the session (INTERCEPTORS configured)
/lazy_module/css/site.css => 200 cookie=new guard=before=ACTIVE after=ACTIVE /* lazy css */
-- flash survives exactly one more request
/lazy/flash_set => 200 cookie=new guard=- get_flash=saved get=plain
/lazy/flash_read => 200 cookie=same guard=- get_flash=saved get=plain
/lazy/flash_read => 200 cookie=same guard=- get_flash=- get=plain
-- legacy flashdata is independent
/lazy/legacy_set => 200 cookie=new guard=- set
/lazy/legacy_again => 200 cookie=same guard=- flashdata()=first api=kept
/lazy/legacy_show => 200 cookie=same guard=- flashdata()=first api=-
/lazy/legacy_show => 200 cookie=same guard=- flashdata()= api=-
-- regenerate() keeps data, changes the ID
/lazy/remember => 200 cookie=new guard=- remembered
/lazy/regen => 200 cookie=changed guard=- regenerated=true user=ann
/lazy/whoami => 200 cookie=same guard=- user=ann
-- API and $_SESSION share data on a stateful route
/plain/remember => 200 cookie=new guard=- remembered
/plain/whoami => 200 cookie=same guard=- user=bob raw=bob
-- destroy() on a stateful route
/plain/remember => 200 cookie=new guard=- remembered
/plain/logout => 200 cookie=expired guard=- logged out, session=NONE data=0
/plain/whoami => 200 cookie=new guard=- user=- raw=-
-- destroy() on a stateless route
/lazy/remember => 200 cookie=new guard=- remembered
/lazy/logout => 200 cookie=expired guard=- logged out, session=NONE data=0
/lazy/whoami => 200 cookie=new guard=- user=-
TXT;

$tmp = sys_get_temp_dir() . '/trongate_smoke_' . bin2hex(random_bytes(6));
$server = null;
$actual = [];

try {
    foreach (['config', 'engine', 'modules', 'public'] as $d) {
        smoke_copy($root . '/' . $d, $tmp . '/' . $d);
    }
    $server = smoke_start($tmp, $fixtures, $config_append, $routes);
    $port = $server[1];

    foreach ($chains as $title => $paths) {
        $actual[] = "-- {$title}";
        $jar = [];
        foreach ($paths as $path) {
            $cookie_header = $jar ? implode('; ', array_map(fn($k, $v) => "{$k}={$v}", array_keys($jar), $jar)) : null;
            $res = smoke_get($port, $path, $cookie_header);

            $name = session_name();
            if (!array_key_exists($name, $res['cookies'])) {
                $cookie = $jar ? 'same' : 'none';
            } elseif ($res['cookies'][$name] === '') {
                $cookie = 'expired';
                unset($jar[$name]);
            } else {
                $cookie = !isset($jar[$name]) ? 'new' : ($jar[$name] === $res['cookies'][$name] ? 'same' : 'changed');
                $jar[$name] = $res['cookies'][$name];
            }

            $body = preg_replace('/\s+/', ' ', trim($res['body']));
            if (preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)\b/', $body)) {
                $body = 'PHP-ERROR: ' . $body;
            }
            $actual[] = sprintf('%s => %d cookie=%s guard=%s %s', $path, $res['status'], $cookie, $res['guard'], $body);
        }
    }
} finally {
    if ($server) {
        smoke_stop($server);
    }
    smoke_remove($tmp);
}

$expected_lines = explode("\n", $expected);
$failures = 0;
foreach ($actual as $i => $line) {
    $want = $expected_lines[$i] ?? '(nothing)';
    if ($line === $want) {
        echo "  {$line}\n";
    } else {
        $failures++;
        echo "✗ {$line}\n    expected: {$want}\n";
    }
}
if (count($expected_lines) !== count($actual)) {
    $failures++;
    echo "✗ expected " . count($expected_lines) . " lines, got " . count($actual) . "\n";
}

echo $failures ? "\n{$failures} mismatch(es).\n" : "\nAll lines match.\n";
exit($failures ? 1 : 0);
