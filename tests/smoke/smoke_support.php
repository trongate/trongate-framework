<?php
/**
 * Shared helpers for the smoke tests in this directory.
 *
 * A smoke test builds a throwaway copy of the app, adds probe modules and
 * config to it, serves it with PHP's built-in server and sends real HTTP
 * requests, so it sees exactly what a browser would: status codes, headers,
 * cookies and output, including anything emitted outside output buffering.
 */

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
 * GET a path.
 *
 * Returns status, set_cookie (the first Set-Cookie as "name=value", or null),
 * cookies (every Set-Cookie as name => value, '' when the cookie is expired),
 * guard (the X-Guard header) and body.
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
    $cookies = [];
    $guard = '-';
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $pair = trim(explode(';', substr($h, 11))[0]);
            $set_cookie ??= $pair;
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $expired = (bool) preg_match('/expires=Thu, 01[- ]Jan[- ]1970|Max-Age=0/i', $h);
            $cookies[$name] = ($expired || $value === 'deleted') ? '' : $value;
        } elseif (stripos($h, 'X-Guard:') === 0) {
            $guard = trim(substr($h, 8));
        }
    }
    return ['status' => $status, 'set_cookie' => $set_cookie, 'cookies' => $cookies, 'guard' => $guard, 'body' => (string) $body];
}

/**
 * Stop a server started by smoke_start().
 */
function smoke_stop(array $server): void {
    proc_terminate($server[2]);
    proc_close($server[2]);
}
