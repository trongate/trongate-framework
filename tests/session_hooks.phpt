--TEST--
_start_session() overrides and INTERCEPTORS: which hook starts the session, and when #[Stateless] is honoured
--FILE--
<?php
require __DIR__ . '/support/session_harness.php';

$log = '$GLOBALS[\'tg_hook_log\'][] = ';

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
    #[Stateless]
    public function feed(): void { echo 'hooked/feed'; }
}
PHP,
    // Stateful interceptor with its own override.
    'modules/guard/Guard.php' => <<<PHP
<?php
class Guard extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Guard::_start_session(\$method)";
        session_name('GUARD');
        session_start();
    }
    public function check(): void { {$log}'Guard::check'; }
}
PHP,
    // Class-level stateless interceptor: its hook must never run.
    'modules/quiet_guard/Quiet_guard.php' => <<<PHP
<?php
#[Stateless]
class Quiet_guard extends Trongate {
    public static function _start_session(string \$method): void {
        {$log}"Quiet_guard::_start_session(\$method)";
        session_start();
    }
    public function check(): void { {$log}'Quiet_guard::check'; }
}
PHP,
    // Method-level stateless interceptor: check() is stateless, audit() is not.
    'modules/mixed_guard/Mixed_guard.php' => <<<PHP
<?php
class Mixed_guard extends Trongate {
    #[Stateless]
    public function check(): void { {$log}'Mixed_guard::check'; }
    public function audit(): void { {$log}'Mixed_guard::audit'; }
}
PHP,
];

$app = tg_make_app(dirname(__DIR__), $fixtures);

$cases = [
    // _start_session() overrides
    ['/hooked', []],
    ['/hooked/poll', []],
    ['/hooked/feed', []],
    // INTERCEPTORS
    ['/api', ['guard' => 'check']],
    ['/hooked', ['guard' => 'check']],
    ['/api', ['quiet_guard' => 'check']],
    ['/hooked', ['quiet_guard' => 'check']],
    ['/api', ['mixed_guard' => 'check']],
    ['/api', ['mixed_guard' => 'audit']],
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
            str_starts_with($res['body'], '{') ? 'json' : $res['body']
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
/api +guard/check => session=ACTIVE id=yes name=GUARD files=1 log=[Guard::_start_session(check), Guard::check] body=json
/hooked +guard/check => session=ACTIVE id=yes name=GUARD files=1 log=[Guard::_start_session(check), Guard::check] body=hooked/index
/api +quiet_guard/check => session=NONE id=no name=PHPSESSID files=0 log=[Quiet_guard::check] body=json
/hooked +quiet_guard/check => session=ACTIVE id=yes name=HOOKED files=1 log=[Quiet_guard::check, Hooked::_start_session(index)] body=hooked/index
/api +mixed_guard/check => session=NONE id=no name=PHPSESSID files=0 log=[Mixed_guard::check] body=json
/api +mixed_guard/audit => session=ACTIVE id=yes name=PHPSESSID files=1 log=[Mixed_guard::audit] body=json
