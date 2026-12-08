<?php
// Checks who is logged in. Endpoints that need a user call requireLogin().
// The user id always comes from the session, never from the request body,
// so nobody can pretend to be another user.

function currentUserId(): ?int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

// Returns the logged-in user's id, or stops the request with 401 / 403.
function requireLogin(): int
{
    $userId = currentUserId();
    if ($userId === null) {
        sendError('Na túto akciu sa musíte prihlásiť.', 401);
    }
    $user = findUserById($userId);
    // The account may have been deleted (e.g. after re-importing seed.sql).
    if ($user === null) {
        endUserSession();
        sendError('Vaše prihlásenie vypršalo. Prihláste sa znova.', 401);
    }
    // An admin may block the account while the user is logged in:
    // the very next request logs them out.
    if ($user['blocked_at'] !== null) {
        endUserSession();
        sendError('Váš účet bol zablokovaný administrátorom.', 403);
    }
    return $userId;
}

// Like requireLogin(), but only for administrators (403 for everyone else).
// The role is read from the database on every request, never from the browser.
function requireAdmin(): int
{
    $userId = requireLogin();
    if (findUserById($userId)['role'] !== 'admin') {
        sendError('Táto časť je iba pre administrátorov.', 403);
    }
    return $userId;
}

// Called after a successful login or registration.
function startUserSession(int $userId): void
{
    // A new session ID after login prevents "session fixation":
    // an attacker can't plant a session ID before login and reuse it after.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();          // first login in this browser → create the session now
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
}

function endUserSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;                   // nobody was logged in
    }
    $_SESSION = [];
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $cookie['path'],
        'httponly' => $cookie['httponly'],
        'samesite' => $cookie['samesite'],
    ]);
    session_destroy();
}
