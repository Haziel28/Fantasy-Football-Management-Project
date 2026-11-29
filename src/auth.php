<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

// Handles user authentication and session management.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Returns logged-in user or null if not logged in.
function current_user(): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    return [
        'user_id' => (int) $_SESSION['user_id'],
        'username' => $_SESSION['username'] ?? ''
    ];
}

// Redirects unauthenticated users to the login page.
function require_login(): array
{
    $user = current_user();

    if ($user === null) {
        header('Location: /login.php');
        exit;
    }

    return $user;
}

// Generates a CSRF token.
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

// Validates a CSRF token.
function csrf_valid(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string) $_POST['csrf']);
}

// Helper for escaping output in HTML.
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// Automatically protect pages that include this file.
require_login();
