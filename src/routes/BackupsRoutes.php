<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\HttpError;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Services\Backup;

/**
 * Backup management for the Keys → Backups panel — the PHP port of
 * server/src/routes/bun/backups.ts.
 *
 *   GET    /api/backups/tables            tables a dump may contain
 *   GET    /api/backups/schedule          nightly schedule
 *   PUT    /api/backups/schedule          update the schedule (path is confined)
 *   GET    /api/backups?page=&pageSize=   paginated index
 *   POST   /api/backups                   create a dump (full or a table subset)
 *   GET    /api/backups/:id/download      the .sql file
 *   POST   /api/backups/:id/restore       replay a dump
 *   DELETE /api/backups/:id               delete file + index row
 */
final class BackupsRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/backups/tables' && $method === 'GET') {
            return Response::json(['tables' => Backup::listTables($this->db)]);
        }

        if ($path === '/api/backups/schedule') {
            if ($method === 'GET') {
                return Response::json(['schedule' => Backup::readSchedule($this->db)]);
            }
            if ($method === 'PUT') {
                return $this->saveSchedule($req);
            }
        }

        if ($path === '/api/backups') {
            if ($method === 'GET') {
                $page = (int) ($req->query('page') ?? 1);
                $pageSize = (int) ($req->query('pageSize') ?? 20);
                return Response::json(Backup::listBackups($this->db, $page ?: 1, $pageSize ?: 20));
            }
            if ($method === 'POST') {
                return $this->create($req);
            }
        }

        if (preg_match('#^/api/backups/([^/]+)/download$#', $path, $m) === 1 && $method === 'GET') {
            return $this->download($m[1]);
        }

        if (preg_match('#^/api/backups/([^/]+)/restore$#', $path, $m) === 1 && $method === 'POST') {
            return $this->restore($m[1]);
        }

        if (preg_match('#^/api/backups/([^/]+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->delete($m[1]);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    /** Only a bare run of digits is a backup id — "12/../../etc" is not 12. */
    private function parseId(string $raw): ?int
    {
        return preg_match('/^\d+$/', $raw) === 1 ? (int) $raw : null;
    }

    private function saveSchedule(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $enabled = $body['enabled'] ?? null;
        $time = $body['time'] ?? null;
        $intervalDays = $body['intervalDays'] ?? null;
        $backupPath = $body['backupPath'] ?? null;

        if (!is_bool($enabled)) {
            return Response::error('enabled must be a boolean', 400);
        }
        if (!is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return Response::error('time must be HH:mm', 400);
        }
        if (!is_int($intervalDays) || $intervalDays < 1 || $intervalDays > 365) {
            return Response::error('intervalDays must be an integer between 1 and 365', 400);
        }
        if (!is_string($backupPath) || strlen($backupPath) > 2000) {
            return Response::error('backupPath must be a string of at most 2000 characters', 400);
        }

        $schedule = [
            'enabled' => $enabled,
            'time' => $time,
            'intervalDays' => $intervalDays,
            'backupPath' => trim($backupPath),
        ];

        try {
            // Reject a directory the writer would refuse later, while the
            // operator is still looking at the field they typed it into.
            Backup::assertBackupPathAllowed($this->db, $schedule['backupPath']);
        } catch (HttpError $e) {
            return Response::error($e->getMessage(), $e->status);
        }

        return Response::json(['schedule' => Backup::writeSchedule($this->db, $schedule)]);
    }

    private function create(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $tables = [];
        if (array_key_exists('tables', $body)) {
            if (!is_array($body['tables']) || count($body['tables']) > 500) {
                return Response::error('tables must be an array of at most 500 table names', 400);
            }
            foreach ($body['tables'] as $table) {
                if (!is_string($table) || trim($table) === '' || strlen($table) > 200) {
                    return Response::error('tables entries must be non-empty strings of at most 200 characters', 400);
                }
                $tables[] = trim($table);
            }
        }

        try {
            return Response::json(['backup' => Backup::create($this->db, $tables, 'manual')], 201);
        } catch (HttpError $e) {
            return Response::error($e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            return Response::error('Backup failed: ' . $e->getMessage(), 500);
        }
    }

    private function download(string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid backup ID', 400);
        }
        try {
            $file = Backup::file($this->db, $id);
        } catch (HttpError $e) {
            return Response::error($e->getMessage(), $e->status);
        }

        $contents = @file_get_contents($file['path']);
        if ($contents === false) {
            return Response::error('Download failed', 404);
        }
        $filename = str_replace(['"', '\\'], '_', $file['filename']);

        return new Response(200, [
            'Content-Type' => 'application/sql',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'Content-Length' => (string) strlen($contents),
        ], $contents);
    }

    private function restore(string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid backup ID', 400);
        }
        try {
            $result = Backup::restore($this->db, $id);
        } catch (HttpError $e) {
            return Response::error($e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            return Response::error('Restore failed: ' . $e->getMessage(), 400);
        }
        return Response::json(['success' => true, 'backup' => $result['backup'], 'snapshot' => $result['snapshot']]);
    }

    private function delete(string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid backup ID', 400);
        }
        try {
            Backup::delete($this->db, $id);
        } catch (HttpError $e) {
            return Response::error($e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            return Response::error('Delete failed: ' . $e->getMessage(), 400);
        }
        return Response::json(['success' => true]);
    }
}
