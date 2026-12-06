<?php
/**
 * Demo stateless API module.
 *
 * Applying #[Stateless] at the class level skips automatic session startup
 * for every method on this controller.
 */
#[Stateless]
class Api extends Trongate {

    /**
     * Default stateless API endpoint.
     *
     * @return void
     */
    public function index(): void {
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ok',
            'module' => 'api',
            'method' => 'index',
            'session_active' => session_status() === PHP_SESSION_ACTIVE
        ]);
    }

    /**
     * Secondary stateless endpoint demonstrating class-level #[Stateless] inheritance.
     *
     * @return void
     */
    public function ping(): void {
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'pong',
            'module' => 'api',
            'method' => 'ping',
            'session_active' => session_status() === PHP_SESSION_ACTIVE
        ]);
    }

}
