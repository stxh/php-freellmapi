<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Net;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Services\ProviderKeys;

/**
 * OpenAI-compatible audio — the PHP port of the speech/transcription halves of
 * server/src/routes/bun/media-proxy.ts.
 *
 *   POST /v1/audio/speech          media_models modality 'audio'   → audio bytes
 *   POST /v1/audio/transcriptions  media_models modality 'transcription' → JSON
 */
final class AudioRoutes
{
    private const TIMEOUT_SECONDS = 120;
    private const MAX_TRANSCRIPTION_BYTES = 25 * 1024 * 1024;

    private const MIME = [
        'mp3' => 'audio/mpeg',
        'opus' => 'audio/opus',
        'aac' => 'audio/aac',
        'flac' => 'audio/flac',
        'wav' => 'audio/wav',
        'pcm' => 'audio/pcm',
    ];

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }
        if (!$req->isMethod('POST')) {
            return Response::error('Method not allowed', 405, 'invalid_request_error');
        }

        return $req->path === '/v1/audio/speech'
            ? $this->speech($req)
            : $this->transcription($req);
    }

    /** @return list<array<string,mixed>> enabled rows for a modality */
    private function rows(string $modality, string $requested): array
    {
        if ($requested !== '' && strtolower($requested) !== 'auto') {
            return $this->db->prepare(
                'SELECT * FROM media_models WHERE modality = ? AND model_id = ? AND enabled = 1
                  ORDER BY priority ASC, id ASC'
            )->all($modality, $requested);
        }
        return $this->db->prepare(
            'SELECT * FROM media_models WHERE modality = ? AND enabled = 1 ORDER BY priority ASC, id ASC'
        )->all($modality);
    }

    // ── speech ────────────────────────────────────────────────────────────

    private function speech(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $input = is_string($body['input'] ?? null) ? trim((string) $body['input']) : '';
        if ($input === '') {
            return Response::error('Invalid request: `input` is required', 400);
        }
        $format = is_string($body['response_format'] ?? null) ? strtolower((string) $body['response_format']) : 'mp3';
        if (!isset(self::MIME[$format])) {
            $format = 'mp3';
        }
        $voice = is_string($body['voice'] ?? null) ? $body['voice'] : null;

        $rows = $this->rows('audio', is_string($body['model'] ?? null) ? (string) $body['model'] : '');
        if (count($rows) === 0) {
            return Response::error('No speech model is enabled. Add one on the Media page.', 503, 'server_error');
        }

        $lastError = null;
        foreach ($rows as $row) {
            $payload = ['model' => (string) $row['model_id'], 'input' => $input, 'response_format' => $format];
            if ($voice !== null && $voice !== '') {
                $payload['voice'] = $voice;
            }
            foreach ($this->keysFor($row) as $key) {
                [$status, $raw, $type, $err] = $this->curl(
                    $key['baseUrl'] . '/audio/speech',
                    $key['apiKey'],
                    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'application/json'
                );
                if ($raw === null) {
                    $lastError = $err;
                    continue;
                }
                if ($status < 200 || $status >= 300) {
                    $lastError = 'HTTP ' . $status;
                    continue;
                }
                $this->log($row, $key['keyId'], 'success', null);
                $mime = str_starts_with($type, 'audio/') ? $type : self::MIME[$format];
                return new Response(200, [
                    'Content-Type' => $mime,
                    'Content-Length' => (string) strlen($raw),
                ], $raw);
            }
        }

        $this->log($rows[0], 0, 'error', $lastError);
        return Response::error('speech request failed' . ($lastError !== null ? ': ' . $lastError : ''), 502, 'server_error');
    }

    // ── transcription ─────────────────────────────────────────────────────

    private function transcription(Request $req): Response
    {
        // multipart/form-data: the file never crosses a JSON boundary.
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_file((string) $file['tmp_name'])) {
            return Response::error('Invalid request: a multipart `file` is required', 400);
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size > self::MAX_TRANSCRIPTION_BYTES) {
            return Response::error('Audio file is too large (max 25 MB)', 413, 'invalid_request_error');
        }
        $filename = is_string($file['name'] ?? null) ? (string) $file['name'] : 'audio.mp3';
        $mime = is_string($file['type'] ?? null) && $file['type'] !== '' ? (string) $file['type'] : 'audio/mpeg';
        $contents = (string) file_get_contents((string) $file['tmp_name']);

        $model = is_string($_POST['model'] ?? null) ? trim((string) $_POST['model']) : '';
        $rows = $this->rows('transcription', $model);
        if (count($rows) === 0) {
            return Response::error('No transcription model is enabled. Add one on the Media page.', 503, 'server_error');
        }

        $lastError = null;
        foreach ($rows as $row) {
            $fields = ['model' => (string) $row['model_id']];
            if (is_string($_POST['language'] ?? null) && $_POST['language'] !== '') {
                $fields['language'] = (string) $_POST['language'];
            }
            $fields['file'] = new \CURLStringFile($contents, $filename, $mime);

            foreach ($this->keysFor($row) as $key) {
                [$status, $raw, $type, $err] = $this->curl(
                    $key['baseUrl'] . '/audio/transcriptions',
                    $key['apiKey'],
                    $fields,
                    null
                );
                if ($raw === null) {
                    $lastError = $err;
                    continue;
                }
                if ($status < 200 || $status >= 300) {
                    $lastError = 'HTTP ' . $status;
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    // Some endpoints answer plain text; the contract is JSON.
                    $decoded = ['text' => trim($raw)];
                }
                $this->log($row, $key['keyId'], 'success', null);
                return Response::json([
                    'text' => (string) ($decoded['text'] ?? ''),
                    'model' => (string) $row['model_id'],
                    'provider' => (string) $row['platform'],
                ]);
            }
        }

        $this->log($rows[0], 0, 'error', $lastError);
        return Response::error('transcription request failed' . ($lastError !== null ? ': ' . $lastError : ''), 502, 'server_error');
    }

    // ── shared ────────────────────────────────────────────────────────────

    /** @return list<array{keyId:int,apiKey:string,baseUrl:string}> */
    private function keysFor(array $row): array
    {
        $scope = (string) ($row['endpoint_scope'] ?? '');
        return ProviderKeys::forRow(
            $this->db,
            (string) $row['platform'],
            $row['key_id'] === null ? null : (int) $row['key_id'],
            $scope !== '' ? $scope : null
        );
    }

    /**
     * @param string|array<string,mixed> $payload  JSON string, or a multipart field map
     * @return array{0:int,1:?string,2:string,3:string} [status, body, content-type, curl error]
     */
    private function curl(string $url, string $apiKey, string|array $payload, ?string $contentType): array
    {
        $headers = ['Accept: */*'];
        if ($contentType !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        return [$status, $raw === false ? null : (string) $raw, $ctype, $error];
    }

    private function log(array $row, int $keyId, string $status, ?string $error): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                       latency_ms, request_type, error)
                 VALUES (?, ?, ?, ?, 0, 0, 0, ?, ?)'
            )->run(
                (string) $row['platform'],
                (string) $row['model_id'],
                $keyId > 0 ? $keyId : null,
                $status,
                (string) $row['modality'],
                $error === null ? null : substr($error, 0, 500)
            );
        } catch (\Throwable) {
        }
    }
}
