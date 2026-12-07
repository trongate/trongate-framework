--TEST--
One session decision per request: the target controller's _start_session() always applies, and INTERCEPTORS can't defeat #[Trongate_stateless] unless they ask for a session explicitly
--FILE--
<?php
require __DIR__ . '/support/session_harness.php';

$log = '$GLOBALS[\'tg_hook_log\'][] = ';
$status = '(session_status() === PHP_SESSION_ACTIVE ? \'ACTIVE\' : \'NONE\')';

$fixtures = [
    // Stateful controller with an override: renames the session, and uses
    // read_and_close for poll() to show per-action behaviour via $method.
    'modules/hooked/Hooked.php' => <<<PHP
<?php
class Hooked extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Hooked::_start_session(\$method)";
        session_name('HOOKED');
        if (\$method === 'poll') {
            session_start(['read_and_close' => true]);
            return;
        }
        session_start();
    }
    public function index(): void { echo 'hooked/index'; }
    public function poll(): void { echo 'hooked/poll'; }
    #[Trongate_stateless]
    public function feed(): void { echo 'hooked/feed'; }
}
PHP,
    'modules/hooked/css/site.css' => "body { color: black; }\n",
    // Stateless controller without an override.
    'modules/stateless_api/Stateless_api.php' => <<<PHP
<?php
#[Trongate_stateless]
class Stateless_api extends Trongate {
    public function index(): void { echo 'stateless_api/index'; }
}
PHP,
    // Interceptor that only reads the session if there is one. Its own
    // override must never run: the target controller decides.
    'modules/guard/Guard.php' => <<<PHP
<?php
class Guard extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Guard::_start_session(\$method)";
        session_name('GUARD');
        session_start();
    }
    public function check(): void { {$log}'Guard::check session=' . {$status}; }
}
PHP,
    // Interceptor that needs a session, so it asks for one explicitly.
    'modules/auth_guard/Auth_guard.php' => <<<PHP
<?php
class Auth_guard extends Trongate {
    public function check(): void {
        {$log}'Auth_guard::check session=' . {$status};
        Trongate_session::start();
    }
}
PHP,
];

$app = tg_make_app(dirname(__DIR__), $fixtures);

$cases = [
    // _start_session() overrides, no interceptors
    ['/hooked', []],
    ['/hooked/poll', []],
    ['/hooked/feed', []],
    // An interceptor that doesn't ask for a session
    ['/stateless_api', ['guard' => 'check']],
    ['/hooked', ['guard' => 'check']],
    ['/hooked/feed', ['guard' => 'check']],
    // An interceptor that asks for a session explicitly
    ['/stateless_api', ['auth_guard' => 'check']],
    ['/hooked/feed', ['auth_guard' => 'check']],
    ['/hooked', ['auth_guard' => 'check']],
    // Asset requests still run interceptors, with no automatic session
    ['/hooked_module/css/site.css', ['guard' => 'check']],
    ['/hooked_module/css/site.css', ['auth_guard' => 'check']],
];

try {
    foreach ($cases as [$uri, $interceptors]) {
        $res = tg_dispatch($app . '/public', $uri, $interceptors);
        $label = $interceptors === []
            ? $uri
            : $uri . ' +' . array_key_first($interceptors) . '/' . $interceptors[array_key_first($interceptors)];

        printf(
            "%s => session=%s id=%s name=%s files=%d log=[%s] body=%s\n",
            $label,
            tg_status_name($res['session_status']),
            $res['has_session_id'] ? 'yes' : 'no',
            $res['session_name'],
            $res['session_files'],
            implode(', ', $res['log']),
            str_contains($res['body'], 'color: black') ? 'site.css' : $res['body']
        );
    }
} finally {
    tg_remove_dir($app);
}
?>
--EXPECT--
/hooked => session=ACTIVE id=yes name=HOOKED files=1 log=[Hooked::_start_session(index)] body=hooked/index
/hooked/poll => session=NONE id=yes name=HOOKED files=1 log=[Hooked::_start_session(poll)] body=hooked/poll
/hooked/feed => session=NONE id=no name=PHPSESSID files=0 log=[] body=hooked/feed
/stateless_api +guard/check => session=NONE id=no name=PHPSESSID files=0 log=[Guard::check session=NONE] body=stateless_api/index
/hooked +guard/check => session=ACTIVE id=yes name=HOOKED files=1 log=[Hooked::_start_session(index), Guard::check session=ACTIVE] body=hooked/index
/hooked/feed +guard/check => session=NONE id=no name=PHPSESSID files=0 log=[Guard::check session=NONE] body=hooked/feed
/stateless_api +auth_guard/check => session=ACTIVE id=yes name=PHPSESSID files=1 log=[Auth_guard::check session=NONE] body=stateless_api/index
/hooked/feed +auth_guard/check => session=ACTIVE id=yes name=HOOKED files=1 log=[Auth_guard::check session=NONE, Hooked::_start_session(feed)] body=hooked/feed
/hooked +auth_guard/check => session=ACTIVE id=yes name=HOOKED files=1 log=[Hooked::_start_session(index), Auth_guard::check session=ACTIVE] body=hooked/index
/hooked_module/css/site.css +guard/check => session=NONE id=no name=PHPSESSID files=0 log=[Guard::check session=NONE] body=site.css
/hooked_module/css/site.css +auth_guard/check => session=ACTIVE id=yes name=PHPSESSID files=1 log=[Auth_guard::check session=NONE] body=site.css
