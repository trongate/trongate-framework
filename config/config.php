<?php
//The main config file
define('BASE_URL', '****');
define('ENV', 'dev');
define('DEFAULT_MODULE', 'setup');
define('DEFAULT_METHOD', 'index');
define('MODULE_ASSETS_TRIGGER', '_module');
define('ERROR_404', 'templates/error_404');

/*
 * Routes that run without a session (no session_start(), no session cookie).
 * A module name covers every method on it ('chirps'), 'module/method' covers
 * one route ('reports/feed'), and '*' matches anything ('api/*').
 * Entries match the requested path and the routed module/method path.
 * An entry that matches the requested path applies to whatever that URL
 * routes to, so a later custom route under 'api/*' loses its session too:
 * module entries are the safer default.
 * Asset requests (vendor and module assets) start no session either, unless
 * INTERCEPTORS are configured.
 */
define('STATELESS_ROUTES', []);
