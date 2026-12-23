<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;

/** Thin accessors over the key/value `settings` table. */
final class Settings
{
    public function __construct(private readonly Db $db)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        if (!$row) {
            return $default;
        }
        return (string) $row['value'];
    }

    public function set(string $key, string $value): void
    {
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run($key, $value);
    }

    public function delete(string $key): void
    {
        $this->db->prepare('DELETE FROM settings WHERE key = ?')->run($key);
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $v = $this->get($key);
        if ($v === null) {
            return $default;
        }
        return $v === '1' || strtolower($v) === 'true';
    }

    public function setBool(string $key, bool $value): void
    {
        $this->set($key, $value ? '1' : '0');
    }

    /** All settings whose key starts with a prefix, as name => value. */
    public function prefix(string $prefix): array
    {
        $rows = $this->db->prepare('SELECT key, value FROM settings WHERE key LIKE ?')->all($prefix . '%');
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['key']] = (string) $row['value'];
        }
        return $out;
    }

    public function getJson(string $key): mixed
    {
        $raw = $this->get($key);
        if ($raw === null || $raw === '') {
            return null;
        }
        return json_decode($raw, true);
    }

    public function setJson(string $key, mixed $value): void
    {
        $this->set($key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null');
    }
}
