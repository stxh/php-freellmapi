<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\HttpError;
use Freellmapi\Lib\Password;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;

/** Dashboard account + session lifecycle. Mirrors routes/bun/auth.ts. */
final class AuthRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        $path = $req->path;

        if ($path === '/api/auth/status' && $req->isMethod('GET')) {
            $count = (int) $this->db->prepare('SELECT COUNT(*) AS cnt FROM users')->get()['cnt'];
            $user = Auth::sessionUser($this->db, $req);
            // Diagnostics: shows what PHP actually received. A token the browser
            // sent but Apache stripped looks identical to "never logged in"
            // otherwise. The prefix is the client's own credential echoed back.
            $token = $req->bearer();
            return Response::json([
                'needsSetup' => $count === 0,
                'authenticated' => $user !== null,
                'email' => $user['email'] ?? null,
                'auth' => [
                    'headerPresent' => $token !== null && $token !== '',
                    'scheme' => $req->header('authorization') !== null ? 'authorization' : ($req->header('x-api-key') !== null ? 'x-api-key' : null),
                    'tokenPrefix' => $token !== null && $token !== '' ? substr($token, 0, 8) : null,
                    'tokenLength' => $token === null ? 0 : strlen($token),
                    'sessionCount' => (int) ($this->db->prepare('SELECT COUNT(*) AS n FROM sessions')->get()['n'] ?? 0),
                ],
            ]);
        }

        if ($path === '/api/auth/login' && $req->isMethod('POST')) {
            return $this->login($req);
        }

        if ($path === '/api/auth/setup' && $req->isMethod('POST')) {
            return $this->setup($req);
        }

        if ($path === '/api/auth/me' && $req->isMethod('GET')) {
            $user = Auth::requireSession($this->db, $req);
            return Response::json(['user' => ['id' => $user['id'], 'username' => $user['email']], 'email' => $user['email']]);
        }

        if ($path === '/api/auth/logout' && $req->isMethod('POST')) {
            $token = $req->bearer();
            if ($token !== null && $token !== '') {
                $this->db->prepare('DELETE FROM sessions WHERE token_hash = ?')->run(hash('sha256', $token));
            }
            return Response::json(['success' => true]);
        }

        if ($path === '/api/auth/change-password' && $req->isMethod('POST')) {
            return $this->changePassword($req);
        }

        if ($path === '/api/auth/forgot-password' && $req->isMethod('POST')) {
            return Response::json(['success' => true]);
        }

        if ($path === '/api/auth/reset-password' && $req->isMethod('POST')) {
            return Response::error('Password reset is not supported. Set ADMIN_PASSWORD env var and restart.', 400);
        }

        if ($path === '/api/auth/change-email' && $req->isMethod('POST')) {
            return $this->changeEmail($req);
        }

        return Response::text('Not Found', 404);
    }

    private function login(Request $req): Response
    {
        $body = $req->json();
        $identifier = trim((string) ($body['email'] ?? ($body['username'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        if ($identifier === '' || $password === '') {
            return Response::json(['error' => ['message' => 'Email and password required']], 400);
        }

        $row = $this->db->prepare('SELECT id, email, password_hash FROM users WHERE email = ?')->get($identifier);
        if (!$row && !str_contains($identifier, '@')) {
            $row = $this->db->prepare('SELECT id, email, password_hash FROM users WHERE email = ?')
                ->get(strtolower($identifier) . '@example.com');
        }
        if (!$row || !Password::verify($password, (string) $row['password_hash'])) {
            return Response::json(
                ['error' => ['message' => 'Invalid email or password', 'type' => 'authentication_error']],
                401
            );
        }

        $token = $this->createSession((int) $row['id']);
        return Response::json([
            'token' => $token,
            'email' => $row['email'],
            'user' => ['id' => (int) $row['id'], 'username' => $row['email']],
        ]);
    }

    private function setup(Request $req): Response
    {
        $count = (int) $this->db->prepare('SELECT COUNT(*) AS cnt FROM users')->get()['cnt'];
        if ($count > 0) {
            return Response::json(
                ['error' => ['message' => 'Setup already completed. Use login instead.', 'type' => 'setup_complete']],
                409
            );
        }
        $body = $req->json();
        $email = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($email === '' || $password === '') {
            return Response::json(['error' => ['message' => 'Email and password required']], 400);
        }
        if (strlen($password) < 8) {
            return Response::json(['error' => ['message' => 'Password must be at least 8 characters']], 400);
        }
        $this->db->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)')
            ->run($email, Password::hash($password));
        $id = $this->db->lastInsertRowid();
        $token = $this->createSession($id);
        return Response::json(['token' => $token, 'email' => $email], 201);
    }

    private function changePassword(Request $req): Response
    {
        $user = Auth::requireSession($this->db, $req);
        $body = $req->json();
        $current = (string) ($body['currentPassword'] ?? '');
        $new = (string) ($body['newPassword'] ?? '');
        if ($current === '' || $new === '') {
            return Response::json(['error' => ['message' => 'Current password and new password required']], 400);
        }
        if (strlen($new) < 8) {
            return Response::json(['error' => ['message' => 'New password must be at least 8 characters']], 400);
        }
        $row = $this->db->prepare('SELECT id, password_hash FROM users WHERE id = ?')->get($user['id']);
        if (!$row) {
            throw new HttpError('Unauthorized', 401, 'authentication_error');
        }
        if (!Password::verify($current, (string) $row['password_hash'])) {
            return Response::json(
                ['error' => ['message' => 'Current password is incorrect', 'type' => 'invalid_password']],
                403
            );
        }
        $this->db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->run(Password::hash($new), $user['id']);

        $token = $req->bearer();
        if ($token !== null && $token !== '') {
            $currentHash = hash('sha256', $token);
            $this->db->prepare('DELETE FROM sessions WHERE user_id = ? AND token_hash != ?')
                ->run($user['id'], $currentHash);
        }
        return Response::json(['success' => true]);
    }

    private function changeEmail(Request $req): Response
    {
        $user = Auth::requireSession($this->db, $req);
        $body = $req->json();
        $newEmail = trim((string) ($body['newEmail'] ?? ''));
        if ($newEmail === '') {
            return Response::json(['error' => ['message' => 'New email required']], 400);
        }
        $existing = $this->db->prepare('SELECT id FROM users WHERE email = ? AND id != ?')
            ->get($newEmail, $user['id']);
        if ($existing) {
            return Response::json(['error' => ['message' => 'Email is already taken', 'type' => 'email_taken']], 409);
        }
        $this->db->prepare('UPDATE users SET email = ? WHERE id = ?')->run($newEmail, $user['id']);
        return Response::json(['success' => true, 'email' => $newEmail]);
    }

    private function createSession(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $expires = (int) round(microtime(true) * 1000) + 7 * 24 * 60 * 60 * 1000;
        $this->db->prepare(
            'INSERT INTO sessions (user_id, token_hash, expires_at_ms, created_at) VALUES (?, ?, ?, ?)'
        )->run($userId, hash('sha256', $token), $expires, gmdate('c'));
        return $token;
    }
}
