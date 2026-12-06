--TEST--
#[Stateless] skips session startup on class and method while unmarked routes stay stateful
--FILE--
<?php
require __DIR__ . '/support/session_harness.php';

$public_dir = dirname(__DIR__) . '/public';

$cases = [
    '/welcome' => static function (array $res): string {
        return str_contains($res['body'], 'Enjoy Trongate!') ? 'html(ok)' : 'html(unexpected)';
    },
    '/welcome/index' => static function (array $res): string {
        return str_contains($res['body'], 'Enjoy Trongate!') ? 'html(ok)' : 'html(unexpected)';
    },
    '/welcome/api' => static function (array $res): string {
        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        return sprintf(
            'json(%s/%s status=%s session_active=%s)',
            $json['module'],
            $json['method'],
            $json['status'],
            $json['session_active'] ? 'true' : 'false'
        );
    },
    '/api' => static function (array $res): string {
        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        return sprintf(
            'json(%s/%s status=%s session_active=%s)',
            $json['module'],
            $json['method'],
            $json['status'],
            $json['session_active'] ? 'true' : 'false'
        );
    },
    '/api/ping' => static function (array $res): string {
        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        return sprintf(
            'json(%s/%s status=%s session_active=%s)',
            $json['module'],
            $json['method'],
            $json['status'],
            $json['session_active'] ? 'true' : 'false'
        );
    },
];

foreach ($cases as $uri => $describe_body) {
    $res = tg_dispatch($public_dir, $uri);
    printf(
        "%s => session=%s id=%s files=%d body=%s\n",
        $uri,
        tg_status_name($res['session_status']),
        $res['has_session_id'] ? 'yes' : 'no',
        $res['session_files'],
        $describe_body($res)
    );
}
?>
--EXPECT--
/welcome => session=ACTIVE id=yes files=1 body=html(ok)
/welcome/index => session=ACTIVE id=yes files=1 body=html(ok)
/welcome/api => session=NONE id=no files=0 body=json(welcome/api status=ok session_active=false)
/api => session=NONE id=no files=0 body=json(api/index status=ok session_active=false)
/api/ping => session=NONE id=no files=0 body=json(api/ping status=pong session_active=false)
