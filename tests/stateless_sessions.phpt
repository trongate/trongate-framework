--TEST--
#[Trongate_stateless] skips automatic session startup on classes, subclasses and methods; other routes and assets behave as documented
--FILE--
<?php
require __DIR__ . '/support/session_harness.php';

// Each fixture method reports whether a session was active while it ran.
$report = 'echo static::class . \'::\' . __FUNCTION__ . \' session_active=\' . (session_status() === PHP_SESSION_ACTIVE ? \'true\' : \'false\');';

$fixtures = [
    // Class-level attribute: every method is stateless.
    'modules/stateless_api/Stateless_api.php' => <<<PHP
<?php
#[Trongate_stateless]
class Stateless_api extends Trongate {
    public function index(): void { {$report} }
    public function ping(): void { {$report} }
}
PHP,
    // Inherited class-level attribute: a child of a stateless base is stateless.
    'modules/child_api/Child_api.php' => <<<PHP
<?php
#[Trongate_stateless]
abstract class Child_api_base extends Trongate {
}
class Child_api extends Child_api_base {
    public function index(): void { {$report} }
}
PHP,
    // Method-level attribute on an otherwise stateful controller.
    'modules/hybrid/Hybrid.php' => <<<PHP
<?php
class Hybrid extends Trongate {
    public function index(): void { {$report} }
    #[Trongate_stateless]
    public function feed(): void { {$report} }
}
PHP,
    'modules/hybrid/css/site.css' => "body { color: black; }\n",
];

$app = tg_make_app(dirname(__DIR__), $fixtures);

$cases = [
    '/welcome',                     // unmarked framework route
    '/hybrid',
    '/hybrid/feed',
    '/stateless_api',
    '/stateless_api/ping',
    '/child_api',
    '/stateless_api/missing',       // 404: the ERROR_404 handler decides
    '/hybrid_module/css/site.css',   // module asset
];

try {
    foreach ($cases as $uri) {
        $res = tg_dispatch($app . '/public', $uri);
        if ($res['http_code'] === 404) {
            $body = 'error_404 page';
        } elseif (str_contains($res['body'], 'Enjoy Trongate!')) {
            $body = 'welcome-html';
        } elseif (str_contains($res['body'], 'session_active=')) {
            $body = $res['body'];
        } elseif ($res['body'] === "body { color: black; }\n") {
            $body = 'site.css';
        } else {
            $body = 'other(' . strlen($res['body']) . ' bytes)';
        }

        printf(
            "%s => session=%s id=%s files=%d body=%s\n",
            $uri,
            tg_status_name($res['session_status']),
            $res['has_session_id'] ? 'yes' : 'no',
            $res['session_files'],
            $body
        );
    }
} finally {
    tg_remove_dir($app);
}
?>
--EXPECT--
/welcome => session=ACTIVE id=yes files=1 body=welcome-html
/hybrid => session=ACTIVE id=yes files=1 body=Hybrid::index session_active=true
/hybrid/feed => session=NONE id=no files=0 body=Hybrid::feed session_active=false
/stateless_api => session=NONE id=no files=0 body=Stateless_api::index session_active=false
/stateless_api/ping => session=NONE id=no files=0 body=Stateless_api::ping session_active=false
/child_api => session=NONE id=no files=0 body=Child_api::index session_active=false
/stateless_api/missing => session=ACTIVE id=yes files=1 body=error_404 page
/hybrid_module/css/site.css => session=NONE id=no files=0 body=site.css
