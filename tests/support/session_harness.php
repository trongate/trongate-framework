<?php
/**
 * Shared helpers for the session .phpt tests.
 *
 * Each request is dispatched in a fresh PHP process with its own temporary
 * session.save_path, so session state can't leak between cases.
 */

/**
 * Copy the app into a temporary directory and add fixture files to it.
 *
 * Lets a test add modules without touching the real modules/ directory.
 *
 * @param string $root Repository root.
 * @param array $fixtures Map of relative path => file contents.
 * @return string The temporary app root.
 */
function tg_make_app(string $root, array $fixtures): string {
    $app = sys_get_temp_dir() . '/trongate_phpt_app_' . bin2hex(random_bytes(8));

    foreach (['config', 'engine', 'modules', 'public'] as $dir) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        mkdir($app . '/' . $dir, 0700, true);
        foreach ($items as $item) {
            $target = $app . '/' . $dir . '/' . $items->getSubPathname();
            if ($item->isDir()) {
                mkdir($target, 0700, true);
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    foreach ($fixtures as $path => $contents) {
        $target = $app . '/' . $path;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0700, true);
        }
        file_put_contents($target, $contents);
    }

    return $app;
}

/**
 * Recursively delete a directory.
 *
 * @param string $dir Directory to delete.
 * @return void
 */
function tg_remove_dir(string $dir): void {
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
 * Dispatch one GET request through public/index.php in a subprocess.
 *
 * Fixture code can append to $GLOBALS['tg_hook_log'] to record which hooks
 * and interceptors ran; the log is returned as 'log'.
 *
 * Pass $options['save_path'] (from tg_make_session_dir()) and
 * $options['cookies'] to send several requests that share one session.
 *
 * @param string $public_dir Path to the app's public/ directory.
 * @param string $uri Request URI, e.g. '/welcome'.
 * @param array $interceptors Value for the INTERCEPTORS constant (module => method), or [] for none.
 * @param array $options Optional 'save_path' (a session directory the caller creates and removes)
 *                       and 'cookies' (map of name => value put into $_COOKIE).
 * @return array session_status, has_session_id, session_id, session_name, http_code (false if never set), log, body, session_files.
 */
function tg_dispatch(string $public_dir, string $uri, array $interceptors = [], array $options = []): array {
    $own_save_path = !isset($options['save_path']);
    $save_path = $own_save_path ? tg_make_session_dir() : $options['save_path'];

    // Results are reported from a shutdown function so they are still
    // captured when the dispatched code calls die().
    $bootstrap = <<<'PHP'
chdir($argv[1]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = $argv[2];
$_SERVER['SCRIPT_NAME'] = '/index.php';
$interceptors = json_decode($argv[3], true);
if (!empty($interceptors)) {
    define('INTERCEPTORS', $interceptors);
}
$_COOKIE = json_decode($argv[4], true);
$GLOBALS['tg_hook_log'] = [];
register_shutdown_function(function () {
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;
    }
    $result = [
        'session_status' => session_status(),
        'has_session_id' => session_id() !== '',
        'session_id' => session_id(),
        'session_name' => session_name(),
        'http_code' => http_response_code(),
        'log' => $GLOBALS['tg_hook_log'],
        'body' => $body,
    ];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    echo json_encode($result);
});
ob_start();
require 'index.php';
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
        json_encode($interceptors),
        json_encode((object) ($options['cookies'] ?? [])),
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
        $decoded['session_files'] = count(glob($save_path . '/sess_*') ?: []);

        return $decoded;
    } finally {
        if ($own_save_path) {
            tg_remove_dir($save_path);
        }
    }
}

/**
 * Create an empty temporary session.save_path directory.
 *
 * Share it between tg_dispatch() calls to keep one session across requests;
 * the caller removes it with tg_remove_dir().
 *
 * @return string The directory path.
 */
function tg_make_session_dir(): string {
    $save_path = sys_get_temp_dir() . '/trongate_phpt_sess_' . bin2hex(random_bytes(8));
    mkdir($save_path, 0700, true);
    return $save_path;
}

/**
 * Name a session_status() value.
 *
 * @param int $status A PHP_SESSION_* constant.
 * @return string
 */
function tg_status_name(int $status): string {
    return match ($status) {
        PHP_SESSION_ACTIVE => 'ACTIVE',
        PHP_SESSION_NONE => 'NONE',
        PHP_SESSION_DISABLED => 'DISABLED',
        default => "UNKNOWN({$status})",
    };
}
