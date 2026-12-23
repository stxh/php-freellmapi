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
 * OpenAI-compatible content moderation — the PHP port of
 * server/src/routes/bun/moderation.ts.
 *
 *   POST /v1/moderations   {model?, input: string | string[]}
 *
 * Moderation models live in `media_models` with modality 'moderation' and are
 * called as `POST {base_url}/moderations`. The Bun build ships its own
 * moderation catalog; an install with no such row gets an explicit 503 rather
 * than a fabricated verdict — safety output is never guessed at.
 */
final class ModerationsRoutes
{
    private const TIMEOUT_SECONDS = 60;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }
        if (!$req->isMethod('POST')) {
            return Response::error('Not Found', 404, 'not_found');
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $input = $body['input'] ?? null;
        $inputs = [];
        if (is_string($input) && $input !== '') {
            $inputs = [$input];
        } elseif (is_array($input)) {
            foreach ($input as $value) {
                if (is_string($value) && $value !== '') {
                    $inputs[] = $value;
                }
            }
        }
        if (count($inputs) === 0) {
            return Response::error('input must not be empty', 400);
        }

        $requested = is_string($body['model'] ?? null) ? trim((string) $body['model']) : '';

        $rows = $requested !== '' && strtolower($requested) !== 'auto'
            ? $this->db->prepare(
                "SELECT * FROM media_models
                  WHERE modality = 'moderation' AND model_id = ? AND enabled = 1
                  ORDER BY priority ASC, id ASC"
            )->all($requested)
            : $this->db->prepare(
                "SELECT * FROM media_models WHERE modality = 'moderation' AND enabled = 1
                  ORDER BY priority ASC, id ASC"
            )->all();

        if (count($rows) === 0) {
            return Response::error(
                'No moderation model is configured on this server. Register one with modality "moderation" '
                . 'on the Media page (POST /api/media/custom).',
                503,
                'server_error'
            );
        }

        $lastError = null;
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $modelId = (string) $row['model_id'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $scope = (string) ($row['endpoint_scope'] ?? '');

            foreach (ProviderKeys::forRow($this->db, $platform, $keyId, $scope !== '' ? $scope : null) as $key) {
                $payload = ['model' => $modelId, 'input' => count($inputs) === 1 ? $inputs[0] : $inputs];
                $headers = ['Content-Type: application/json', 'Accept: application/json'];
                if ($key['apiKey'] !== '' && $key['apiKey'] !== 'no-key') {
                    $headers[] = 'Authorization: Bearer ' . $key['apiKey'];
                }

                $ch = curl_init($key['baseUrl'] . '/moderations');
                curl_setopt_array($ch, Net::curlOptions() + [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                    CURLOPT_CONNECTTIMEOUT => 15,
                ]);
                $raw = curl_exec($ch);
                $error = curl_error($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);

                if ($raw === false) {
                    $lastError = 'upstream unreachable: ' . $error;
                    continue;
                }
                $decoded = json_decode((string) $raw, true);
                if ($status < 200 || $status >= 300 || !is_array($decoded)) {
                    $lastError = 'HTTP ' . $status;
                    continue;
                }

                return Response::json([
                    'id' => is_string($decoded['id'] ?? null) ? $decoded['id'] : ('modr-' . bin2hex(random_bytes(8))),
                    'model' => $modelId,
                    'results' => is_array($decoded['results'] ?? null) ? $decoded['results'] : [],
                    '_provider' => $platform,
                ]);
            }
        }

        return Response::error('moderation request failed' . ($lastError !== null ? ': ' . $lastError : ''), 502, 'server_error');
    }
}
