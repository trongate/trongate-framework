--TEST--
Trongate_session data API: lazy start through the target controller's _start_session(), get/set/has/forget/all/pull, flash data that survives exactly one request, regenerate() and destroy()
--FILE--
<?php
require __DIR__ . '/support/session_harness.php';

$log = '$GLOBALS[\'tg_hook_log\'][] = ';
$status = '(session_status() === PHP_SESSION_ACTIVE ? \'ACTIVE\' : \'NONE\')';

$fixtures = [
    // Stateless controller with a hook, so every session here starts lazily
    // and the log shows whether the hook ran.
    'modules/lazy/Lazy.php' => <<<PHP
<?php
#[Trongate_stateless]
class Lazy extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Lazy::_start_session(\$method)";
        session_name('LAZY');
        session_start();
    }
    public function idle(): void { echo 'lazy/idle'; }
    public function read(): void {
        {$log}'before=' . {$status};
        \$value = Trongate_session::get('missing', 'dflt');
        {$log}'after=' . {$status};
        echo \$value;
    }
    public function probe(): void {
        {$log}'before=' . {$status};
        \$has = Trongate_session::has('missing');
        {$log}'after=' . {$status};
        echo \$has ? 'has' : 'has-not';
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
        \$out[] = 'pull(p,gone)=' . var_export(Trongate_session::pull('p', 'gone'), true);
        \$_SESSION['direct'] = 'yes';
        Trongate_session::flash('f', 'x');
        \$out[] = 'all=' . json_encode(array_keys(Trongate_session::all()));
        \$out[] = 'raw_bookkeeping=' . var_export(isset(\$_SESSION['trongate_flash']), true);
        echo implode(' ', \$out);
    }
    public function flash_set(): void {
        Trongate_session::flash('notice', 'saved');
        echo 'get_flash=' . Trongate_session::get_flash('notice', '-')
            . ' get=' . Trongate_session::get('notice', '-');
        Trongate_session::set('notice', 'plain');
        echo ' after_set: get_flash=' . Trongate_session::get_flash('notice', '-')
            . ' get=' . Trongate_session::get('notice', '-');
    }
    public function flash_read(): void {
        echo 'get_flash=' . Trongate_session::get_flash('notice', '-')
            . ' get=' . Trongate_session::get('notice', '-');
    }
    public function flash_forget(): void {
        Trongate_session::forget('notice');
        echo 'forgot: get_flash=' . Trongate_session::get_flash('notice', '-')
            . ' get=' . Trongate_session::get('notice', '-');
    }
    public function legacy_set(): void {
        Trongate_session::flash('api', 'kept');
        set_flashdata('first');
        echo 'set';
    }
    public function legacy_again(): void {
        Trongate_session::start();
        echo 'flashdata()=' . var_export(flashdata(), true) . ' api=' . Trongate_session::get_flash('api', '-');
        set_flashdata('first');
    }
    public function legacy_show(): void {
        Trongate_session::start();
        echo 'flashdata()=' . var_export(flashdata(), true) . ' api=' . Trongate_session::get_flash('api', '-');
    }
    public function remember(): void {
        Trongate_session::set('user', 'ann');
        echo 'remembered';
    }
    public function regen(): void {
        \$user = Trongate_session::get('user', '-');
        echo 'regenerated=' . var_export(Trongate_session::regenerate(), true) . ' user=' . \$user;
    }
    public function regen_cold(): void {
        echo 'regenerated=' . var_export(Trongate_session::regenerate(), true);
    }
    public function logout(): void {
        Trongate_session::destroy();
        {$log}'after_destroy=' . {$status} . ' data=' . count(\$_SESSION);
        echo 'logged out';
    }
}
PHP,
    'modules/lazy/css/site.css' => "body { color: black; }\n",
    // Stateful controller without a hook: the session starts automatically.
    'modules/plain/Plain.php' => <<<PHP
<?php
class Plain extends Trongate {
    public function remember(): void {
        Trongate_session::set('user', 'bob');
        echo 'remembered';
    }
    public function logout(): void {
        Trongate_session::destroy();
        {$log}'after_destroy=' . {$status} . ' data=' . count(\$_SESSION);
        echo 'logged out';
    }
}
PHP,
    // Stateful controller whose hook opens poll actions read_and_close, so
    // the session is already closed when poll_logout() runs.
    'modules/polled/Polled.php' => <<<PHP
<?php
class Polled extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Polled::_start_session(\$method)";
        session_name('POLLED');
        if (str_starts_with(\$method, 'poll')) {
            session_start(['read_and_close' => true]);
            return;
        }
        session_start();
    }
    public function remember(): void {
        Trongate_session::set('user', 'cy');
        echo 'remembered';
    }
    public function poll_logout(): void {
        {$log}'before_destroy=' . {$status} . ' user=' . Trongate_session::get('user', '-');
        Trongate_session::destroy();
        {$log}'after_destroy=' . {$status} . ' data=' . count(\$_SESSION);
        echo 'logged out';
    }
}
PHP,
    // Interceptor that uses the data API, which starts a session on demand.
    'modules/api_guard/Api_guard.php' => <<<PHP
<?php
class Api_guard extends Trongate {
    public function check(): void {
        {$log}'before=' . {$status};
        Trongate_session::set('seen', true);
        {$log}'after=' . {$status};
    }
}
PHP,
];

$app = tg_make_app(dirname(__DIR__), $fixtures);
$public = $app . '/public';

/**
 * Print one result line.
 */
function report(string $label, array $res, string $extra = ''): void {
    printf(
        "%s => session=%s name=%s files=%d%s log=[%s] body=%s\n",
        $label,
        tg_status_name($res['session_status']),
        $res['session_name'],
        $res['session_files'],
        $extra,
        implode(', ', $res['log']),
        str_contains($res['body'], 'color: black') ? 'site.css' : $res['body']
    );
}

/**
 * Run a sequence of requests that share one session, sending each
 * response's session cookie with the next request.
 */
function run_chain(string $public, string $title, array $uris): void {
    $save_path = tg_make_session_dir();
    $cookies = [];
    $prev_id = null;
    try {
        echo "-- {$title}\n";
        foreach ($uris as $uri) {
            $res = tg_dispatch($public, $uri, [], ['save_path' => $save_path, 'cookies' => $cookies]);
            $extra = $prev_id === null || $res['session_id'] === ''
                ? ''
                : ' id_changed=' . ($res['session_id'] !== $prev_id ? 'yes' : 'no');
            report($uri, $res, $extra);
            if ($res['session_id'] !== '') {
                $cookies = [$res['session_name'] => $res['session_id']];
                $prev_id = $res['session_id'];
            }
        }
    } finally {
        tg_remove_dir($save_path);
    }
}

try {
    echo "-- lazy start\n";
    foreach (['/lazy/idle', '/lazy/read', '/lazy/probe', '/lazy/regen_cold'] as $uri) {
        report($uri, tg_dispatch($public, $uri));
    }

    echo "-- data methods\n";
    report('/lazy/data', tg_dispatch($public, '/lazy/data'));

    echo "-- interceptor on an asset request\n";
    report('/lazy_module/css/site.css +api_guard/check', tg_dispatch($public, '/lazy_module/css/site.css', ['api_guard' => 'check']));

    run_chain($public, 'flash survives exactly one request; flash() and set() on one key are independent', [
        '/lazy/flash_set', '/lazy/flash_read', '/lazy/flash_read',
    ]);
    run_chain($public, 'forget() leaves flash data alone', [
        '/lazy/flash_set', '/lazy/flash_forget',
    ]);
    run_chain($public, 'legacy flashdata is independent of the API', [
        '/lazy/legacy_set', '/lazy/legacy_again', '/lazy/legacy_show', '/lazy/legacy_show',
    ]);
    run_chain($public, 'regenerate()', ['/lazy/remember', '/lazy/regen', '/lazy/regen']);
    run_chain($public, 'destroy() on a stateful route', ['/plain/remember', '/plain/logout']);
    run_chain($public, 'destroy() on a stateless route', ['/lazy/remember', '/lazy/logout']);
    run_chain($public, 'destroy() after read_and_close', ['/polled/remember', '/polled/poll_logout']);
} finally {
    tg_remove_dir($app);
}
?>
--EXPECT--
-- lazy start
/lazy/idle => session=NONE name=PHPSESSID files=0 log=[] body=lazy/idle
/lazy/read => session=ACTIVE name=LAZY files=1 log=[before=NONE, Lazy::_start_session(read), after=ACTIVE] body=dflt
/lazy/probe => session=ACTIVE name=LAZY files=1 log=[before=NONE, Lazy::_start_session(probe), after=ACTIVE] body=has-not
/lazy/regen_cold => session=NONE name=PHPSESSID files=0 log=[] body=regenerated=false
-- data methods
/lazy/data => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(data)] body=get(a)=1 get(nope)='dflt' get(n)=NULL has(n)=true has(nope)=false raw(a)=1 forgot(a)=true pull(p)='once' has(p)=false pull(p,gone)='gone' all=["n","direct"] raw_bookkeeping=true
-- interceptor on an asset request
/lazy_module/css/site.css +api_guard/check => session=ACTIVE name=PHPSESSID files=1 log=[before=NONE, after=ACTIVE] body=site.css
-- flash survives exactly one request; flash() and set() on one key are independent
/lazy/flash_set => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(flash_set)] body=get_flash=saved get=- after_set: get_flash=saved get=plain
/lazy/flash_read => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(flash_read)] body=get_flash=saved get=plain
/lazy/flash_read => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(flash_read)] body=get_flash=- get=plain
-- forget() leaves flash data alone
/lazy/flash_set => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(flash_set)] body=get_flash=saved get=- after_set: get_flash=saved get=plain
/lazy/flash_forget => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(flash_forget)] body=forgot: get_flash=saved get=-
-- legacy flashdata is independent of the API
/lazy/legacy_set => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(legacy_set)] body=set
/lazy/legacy_again => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(legacy_again)] body=flashdata()='<p style="color: green;">first</p>' api=kept
/lazy/legacy_show => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(legacy_show)] body=flashdata()='<p style="color: green;">first</p>' api=-
/lazy/legacy_show => session=ACTIVE name=LAZY files=1 id_changed=no log=[Lazy::_start_session(legacy_show)] body=flashdata()=NULL api=-
-- regenerate()
/lazy/remember => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(remember)] body=remembered
/lazy/regen => session=ACTIVE name=LAZY files=1 id_changed=yes log=[Lazy::_start_session(regen)] body=regenerated=true user=ann
/lazy/regen => session=ACTIVE name=LAZY files=1 id_changed=yes log=[Lazy::_start_session(regen)] body=regenerated=true user=ann
-- destroy() on a stateful route
/plain/remember => session=ACTIVE name=PHPSESSID files=1 log=[] body=remembered
/plain/logout => session=NONE name=PHPSESSID files=0 log=[after_destroy=NONE data=0] body=logged out
-- destroy() on a stateless route
/lazy/remember => session=ACTIVE name=LAZY files=1 log=[Lazy::_start_session(remember)] body=remembered
/lazy/logout => session=NONE name=LAZY files=0 log=[Lazy::_start_session(logout), after_destroy=NONE data=0] body=logged out
-- destroy() after read_and_close
/polled/remember => session=ACTIVE name=POLLED files=1 log=[Polled::_start_session(remember)] body=remembered
/polled/poll_logout => session=NONE name=POLLED files=0 log=[Polled::_start_session(poll_logout), before_destroy=NONE user=cy, after_destroy=NONE data=0] body=logged out
