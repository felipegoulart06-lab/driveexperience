<?php

declare(strict_types=1);

namespace App\Http;

use App\Database\Connection;

final class Session
{
    private static bool $started = false;
    private static bool $offline = false;
    private static array $data = [];
    private static ?string $id = null;

    public static function start(): void
    {
        if (self::$started) {
            return;
        }
        if (!Connection::reachable() || Connection::fallback()) {
            self::$offline = true;
            self::openOffline();
            self::$started = true;
            return;
        }
        $cookie = (string) ($_COOKIE['dx_session'] ?? '');
        if ($cookie !== '' && preg_match('/^[a-f0-9]{64}$/', $cookie)) {
            $row = Connection::one('SELECT id, payload, expires_at FROM sessions WHERE id = ?', [$cookie]);
            if ($row && (string) $row['expires_at'] >= now()) {
                self::$id = $cookie;
                $payload = json_decode((string) $row['payload'], true);
                self::$data = is_array($payload) ? $payload : [];
                self::touch();
                self::$started = true;
                return;
            }
        }
        self::regenerate();
        self::$started = true;
    }

    public static function regenerate(): void
    {
        if (self::$offline || !Connection::reachable() || Connection::fallback()) {
            self::$offline = true;
            self::$id = bin2hex(random_bytes(16));
            self::writeOffline();
            self::$started = true;
            return;
        }
        $previous = self::$id;
        self::$id = bin2hex(random_bytes(32));
        self::$data = self::$data;
        self::persist();
        self::cookie(self::$id);
        if ($previous !== null && $previous !== self::$id) {
            Connection::run('DELETE FROM sessions WHERE id = ?', [$previous]);
        }
        self::$started = true;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::start();
        return self::$data[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        self::start();
        self::$data[$key] = $value;
        self::persist();
    }

    public static function forget(string $key): void
    {
        self::start();
        unset(self::$data[$key]);
        self::persist();
    }

    public static function pull(string $key): mixed
    {
        if (!self::$started && !self::tableReady()) {
            return null;
        }
        self::start();
        $value = self::$data[$key] ?? null;
        if (array_key_exists($key, self::$data)) {
            unset(self::$data[$key]);
            self::persist();
        }
        return $value;
    }

    public static function flash(string $type, string $message): void
    {
        self::put('_flash', ['type' => $type, 'message' => $message]);
    }

    public static function putErrors(array $errors, array $old): void
    {
        self::put('_errors', $errors);
        self::put('_old', $old);
    }

    public static function destroy(): void
    {
        if (self::$offline) {
            self::$data = [];
            self::$id = null;
            self::$started = false;
            self::cookie('', -3600);
            return;
        }
        if (self::$id !== null) {
            Connection::run('DELETE FROM sessions WHERE id = ?', [self::$id]);
        }
        self::$data = [];
        self::$id = null;
        self::$started = false;
        self::cookie('', -3600);
    }

    public static function id(): ?string
    {
        return self::$id;
    }

    private static function persist(): void
    {
        if (self::$offline) {
            self::writeOffline();
            return;
        }
        if (self::$id === null) {
            return;
        }
        $hours = 8;
        try {
            $hours = max(1, (int) \App\Services\Settings::get('session_hours', '8'));
        } catch (\Throwable) {
        }
        $expires = date('Y-m-d H:i:s', time() + ($hours * 3600));
        $payload = json_encode(self::$data, JSON_UNESCAPED_UNICODE);
        $existing = Connection::one('SELECT id FROM sessions WHERE id = ?', [self::$id]);
        if ($existing) {
            Connection::run('UPDATE sessions SET payload = ?, expires_at = ?, user_id = ? WHERE id = ?', [
                $payload,
                $expires,
                self::$data['user_id'] ?? null,
                self::$id,
            ]);
            return;
        }
        Connection::run('INSERT INTO sessions (id, user_id, payload, expires_at, created_at) VALUES (?, ?, ?, ?, ?)', [
            self::$id,
            self::$data['user_id'] ?? null,
            $payload,
            $expires,
            now(),
        ]);
    }

    private static function touch(): void
    {
        self::persist();
    }

    private static function cookie(string $value, int $ttl = 0): void
    {
        if (PHP_SAPI === 'cli') {
            if ($value === '') {
                unset($_COOKIE['dx_session']);
            } else {
                $_COOKIE['dx_session'] = $value;
            }
            return;
        }
        $hours = 8;
        try {
            $hours = max(1, (int) \App\Services\Settings::get('session_hours', '8'));
        } catch (\Throwable) {
        }
        setcookie('dx_session', $value, [
            'expires' => $ttl < 0 ? time() - 3600 : time() + ($hours * 3600),
            'path' => '/',
            'secure' => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function openOffline(): void
    {
        $data = self::unseal((string) ($_COOKIE['dx_session'] ?? ''));
        if ($data === null) {
            self::$id = bin2hex(random_bytes(16));
            self::$data = [];
            self::writeOffline();
            return;
        }
        self::$id = (string) ($data['_id'] ?? bin2hex(random_bytes(16)));
        unset($data['_id'], $data['_exp']);
        self::$data = $data;
    }

    private static function writeOffline(): void
    {
        $payload = self::$data;
        $payload['_id'] = self::$id;
        $payload['_exp'] = time() + (8 * 3600);
        self::cookie(self::seal($payload));
    }

    private static function seal(array $payload): string
    {
        $body = rtrim(strtr(base64_encode((string) json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        return 's1.' . $body . '.' . hash_hmac('sha256', $body, self::secret());
    }

    private static function unseal(string $value): ?array
    {
        $parts = explode('.', $value, 3);
        if (count($parts) !== 3 || $parts[0] !== 's1' || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $parts[1], self::secret()), $parts[2])) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || (int) ($data['_exp'] ?? 0) < time()) {
            return null;
        }
        return $data;
    }

    private static function secret(): string
    {
        $key = (string) env('APP_KEY', '');
        if (strlen($key) < 32) {
            $key = 'dx-offline-session-v1';
        }
        return hash('sha256', 'dx-session|' . $key, true);
    }

    private static function tableReady(): bool
    {
        try {
            Connection::value('SELECT 1 FROM sessions LIMIT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
