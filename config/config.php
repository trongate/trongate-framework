<?php
//The main config file
define('BASE_URL', '****');
define('ENV', 'dev');
define('DEFAULT_MODULE', 'setup');
define('DEFAULT_METHOD', 'index');
define('MODULE_ASSETS_TRIGGER', '_module');
define('ERROR_404', 'templates/error_404');

// Modules or module/method pairs that should run without a session, e.g.
// ['chirps', 'reports/feed']. Empty means static assets still skip the session.
define('STATELESS_ROUTES', []);
