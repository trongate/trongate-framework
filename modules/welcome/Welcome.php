<?php
/**
 * Default homepage class serving as the entry point for public website access.
 * Renders the initial landing page as configured in the framework settings.
 */
class Welcome extends Trongate {

    /**
     * Renders the (default) homepage for public access.
     *
     * @return void
     */
    public function index(): void {
        $data = [
            'view_module' => 'welcome',
            'view_file' => 'default_homepage'
        ];

        $this->templates->public($data);
    }

    /**
     * Stateless API endpoint on an otherwise stateful controller.
     *
     * @return void
     */
    #[Stateless]
    public function api(): void {
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ok',
            'module' => 'welcome',
            'method' => 'api',
            'session_active' => session_status() === PHP_SESSION_ACTIVE
        ]);
    }

}