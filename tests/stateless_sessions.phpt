--TEST--
#[Stateless] skips session startup on class and method while unmarked routes stay stateful
--FILE--
<?php
$root = dirname(__DIR__);
$public_dir = $root . '/public';

$dispatch = function (string $uri) use ($public_dir): array {
    $save_path = sys_get_temp_dir() . '/trongate_phpt_' . bin2hex(random_bytes(8));
    mkdir($save_path, 0700, true);

    $bootstrap = <<<'PHP'
chdir($argv[1]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = $argv[2];
$_SERVER['SCRIPT_NAME'] = '/index.php';
ob_start();
require 'index.php';
$body = ob_get_clean();
$result = [
    'session_status' => session_status(),
    'has_session_id' => session_id() !== '',
    'body' => $body,
];
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
echo json_encode($result);
PHP;

    $cmd = [
        PHP_BINARY,
        '-d', 'display_errors=1',
        '-d', 'error_reporting=' . E_ALL,
        '-d', 'session.auto_start=0',
        '-d', 'session.save_handler=files',
        '-d', 'session.save_path=' . $save_path,
        '-r', $bootstrap,
        '--',
        $public_dir,
        $uri,
    ];

    try {
        $proc = proc_open($cmd, [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to start PHP subprocess for {$uri}");
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($proc);

        if ($exit_code !== 0 || $stderr !== '') {
            throw new RuntimeException("Subprocess failed for {$uri} (exit {$exit_code}): {$stderr}{$stdout}");
        }

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $session_files = glob($save_path . '/sess_*') ?: [];
        $decoded['session_files'] = count($session_files);

        return $decoded;
    } finally {
        foreach (glob($save_path . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($save_path);
    }
};

$status_name = static fn(int $status): string => match ($status) {
    PHP_SESSION_ACTIVE => 'ACTIVE',
    PHP_SESSION_NONE => 'NONE',
    PHP_SESSION_DISABLED => 'DISABLED',
    default => "UNKNOWN({$status})",
};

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
    $res = $dispatch($uri);
    printf(
        "%s => session=%s id=%s files=%d body=%s\n",
        $uri,
        $status_name($res['session_status']),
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
