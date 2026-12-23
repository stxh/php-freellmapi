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
 * POST /v1/search — web search for API callers. The dashboard half lives in
 * SearchRoutes (/api/search/*, GET /v1/search/engines).
 */
final class SearchInferenceRoutes
{
    private const TIMEOUT_SECONDS = 25;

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

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $query = is_string($body['query'] ?? null) ? trim((string) $body['query']) : '';
        if ($query === '') {
            return Response::error('Invalid request: `query` is required', 400);
        }
        $maxResults = max(1, min((int) ($body['max_results'] ?? 5), 20));
        $engine = is_string($body['engine'] ?? null) ? trim((string) $body['engine']) : '';

        $rows = $this->db->prepare(
            "SELECT * FROM media_models WHERE modality = 'search' AND enabled = 1 ORDER BY priority ASC, id ASC"
        )->all();
        if ($engine !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) $r['model_id'] === $engine));
        }
        if ($rows === []) {
            return Response::error('No search engine is enabled' . ($engine !== '' ? " for '{$engine}'" : '') . '.', 503, 'server_error');
        }

        $lastError = null;
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $modelId = (string) $row['model_id'];
            $scope = (string) ($row['endpoint_scope'] ?? '');
            $keys = ProviderKeys::forRow(
                $this->db,
                $platform,
                $row['key_id'] === null ? null : (int) $row['key_id'],
                $scope !== '' ? $scope : null
            );

            foreach ($keys as $key) {
                $headers = ['Content-Type: application/json', 'Accept: application/json'];
                if ($key['apiKey'] !== '' && $key['apiKey'] !== 'no-key') {
                    $headers[] = 'Authorization: Bearer ' . $key['apiKey'];
                    if ($platform === 'tavily') {
                        $headers[] = 'X-Api-Key: ' . $key['apiKey'];
                    }
                }
                $payload = ['query' => $query, 'max_results' => $maxResults];
                if (($body['include_answer'] ?? false) === true) {
                    $payload['include_answer'] = true;
                }

                $ch = curl_init($key['baseUrl'] . '/search');
                curl_setopt_array($ch, Net::curlOptions() + [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                    CURLOPT_CONNECTTIMEOUT => 10,
                ]);
                $raw = curl_exec($ch);
                $error = curl_error($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);

                if ($raw === false) {
                    $lastError = 'unreachable: ' . $error;
                    continue;
                }
                if ($status < 200 || $status >= 300) {
                    $lastError = 'HTTP ' . $status;
                    continue;
                }
                $decoded = json_decode((string) $raw, true);
                if (!is_array($decoded)) {
                    $lastError = 'invalid response';
                    continue;
                }

                $hits = [];
                foreach (($decoded['results'] ?? []) as $hit) {
                    if (!is_array($hit)) {
                        continue;
                    }
                    $url = (string) ($hit['url'] ?? $hit['link'] ?? '');
                    if ($url === '') {
                        continue;
                    }
                    $hits[] = [
                        'title' => (string) ($hit['title'] ?? ''),
                        'url' => $url,
                        'content' => (string) ($hit['content'] ?? $hit['snippet'] ?? $hit['description'] ?? ''),
                        'score' => is_numeric($hit['score'] ?? null) ? (float) $hit['score'] : null,
                    ];
                }

                $out = ['query' => $query];
                if (is_string($decoded['answer'] ?? null) && $decoded['answer'] !== '') {
                    $out['answer'] = $decoded['answer'];
                }
                $out['results'] = $hits;
                $out['provider'] = $platform;
                $out['engine'] = $modelId;
                return Response::json($out);
            }
        }

        return Response::error('search error: every engine failed' . ($lastError !== null ? ' (' . $lastError . ')' : ''), 502, 'server_error');
    }
}
