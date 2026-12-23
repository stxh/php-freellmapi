<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Providers\Registry;

/**
 * Models → Decision (dashboard) and the /v1 decision surface — the PHP port of
 * server/src/routes/bun/decisions.ts.
 *
 * Decision models live in `media_models` with modality 'decision'. A custom
 * relay speaks POST {base_url}/decide with { model, prompt, choices, context }
 * and answers { decision, confidence, reasoning }; catalog decision platforms
 * need their own Bun-side adapter and are reported as unavailable here rather
 * than guessed at.
 *
 *   GET    /api/decisions/models            every decision row
 *   PATCH  /api/decisions/models/:id        enable/disable
 *   POST   /api/decisions/models/:id/test   one fixed choice question, pinned
 *   POST   /api/decisions/try               free-form {state, question, options}
 *   GET    /v1/decisions/models             models a caller can pin
 *   POST   /v1/decisions | /v1/systemone    run a decision
 */
final class DecisionsRoutes
{
    private const MODALITY = 'decision';
    private const QUESTION_TYPES = ['choice', 'noul', 'score'];
    private const FETCH_TIMEOUT_SECONDS = 60;
    private const TEST_STATE = 'Ordered Tuesday, arrived Thursday. Packaging was clean and nothing was missing.';
    private const TEST_QUESTION = 'Is this review positive or negative?';
    private const TEST_OPTIONS = ['positive', 'negative'];

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        $path = $req->path;
        $method = $req->method;

        if (str_starts_with($path, '/v1/')) {
            return $this->inference($req, $path, $method);
        }

        Auth::requireSession($this->db, $req);

        if ($path === '/api/decisions/models' && $method === 'GET') {
            return Response::json($this->listModels());
        }

        if (preg_match('#^/api/decisions/models/(\d+)$#', $path, $m) === 1 && $method === 'PATCH') {
            return $this->patch($req, (int) $m[1]);
        }

        if (preg_match('#^/api/decisions/models/(\d+)/test$#', $path, $m) === 1 && $method === 'POST') {
            return $this->test((int) $m[1]);
        }

        if ($path === '/api/decisions/try' && $method === 'POST') {
            return $this->try($req);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    // ── Rows ──────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function listModels(): array
    {
        $healthy = $this->healthyKeyCounts();
        $rows = $this->db->prepare(
            'SELECT id, platform, model_id, display_name, priority, enabled, quota_label, key_id, endpoint_scope, meta_json
               FROM media_models
              WHERE modality = ?
              ORDER BY priority ASC, id ASC'
        )->all(self::MODALITY);

        $out = [];
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $meta = json_decode((string) ($row['meta_json'] ?? ''), true);
            $meta = is_array($meta) ? $meta : [];

            $keyCount = $platform === 'custom'
                ? ($this->keyIsUsable($keyId) ? 1 : 0)
                : ($healthy[$platform] ?? 0);

            $out[] = [
                'id' => (int) $row['id'],
                'platform' => $platform,
                'modelId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'priority' => (int) $row['priority'],
                'enabled' => (int) $row['enabled'] === 1,
                'quotaLabel' => (string) ($row['quota_label'] ?? ''),
                'contextWindow' => is_numeric($meta['contextWindow'] ?? null) ? (int) $meta['contextWindow'] : null,
                'healthyKeyCount' => $keyCount,
                'isCustom' => $platform === 'custom',
                'decisionsThisMonth' => $this->monthlyCount($platform, (string) $row['model_id']),
            ];
        }
        return $out;
    }

    /** @return array<string,int> platform → healthy/unknown enabled key count */
    private function healthyKeyCounts(): array
    {
        $out = [];
        foreach ($this->db->prepare(
            "SELECT platform, COUNT(*) AS n FROM api_keys
              WHERE enabled = 1 AND status IN ('healthy', 'unknown') GROUP BY platform"
        )->all() as $row) {
            $out[(string) $row['platform']] = (int) $row['n'];
        }
        return $out;
    }

    private function keyIsUsable(?int $keyId): bool
    {
        if ($keyId === null) {
            return false;
        }
        $row = $this->db->prepare('SELECT enabled, status FROM api_keys WHERE id = ?')->get($keyId);
        return $row !== null
            && (int) $row['enabled'] === 1
            && in_array((string) $row['status'], ['healthy', 'unknown'], true);
    }

    private function monthlyCount(string $platform, string $modelId): int
    {
        try {
            return (int) ($this->db->prepare(
                "SELECT COUNT(*) AS n FROM decision_requests
                  WHERE platform = ? AND model_id = ? AND status = 'ok'
                    AND created_at >= datetime('now', 'start of month')"
            )->get($platform, $modelId)['n'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    // ── Dashboard actions ─────────────────────────────────────────────────

    private function patch(Request $req, int $id): Response
    {
        if ($id <= 0) {
            return Response::error('Invalid model id', 400);
        }
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Provide enabled', 400);
        }
        if (!array_key_exists('enabled', $body) || !is_bool($body['enabled'])) {
            return Response::error('Provide enabled', 400);
        }
        $changes = $this->db->prepare(
            'UPDATE media_models SET enabled = ? WHERE id = ? AND modality = ?'
        )->run($body['enabled'] ? 1 : 0, $id, self::MODALITY);
        if (($changes['changes'] ?? 0) === 0) {
            return Response::error('Decision model not found', 404);
        }
        foreach ($this->listModels() as $model) {
            if ($model['id'] === $id) {
                return Response::json($model);
            }
        }
        return Response::error('Decision model not found', 404);
    }

    private function test(int $id): Response
    {
        if ($id <= 0) {
            return Response::error('Invalid model id', 400);
        }
        $row = $this->rowForId($id);
        if ($row === null) {
            return Response::error('Decision model not found', 404);
        }
        $startedAt = (int) round(microtime(true) * 1000);
        try {
            $result = $this->runChoice(
                $row,
                self::TEST_STATE,
                self::TEST_QUESTION,
                self::TEST_OPTIONS,
                'dashboard'
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        return Response::json([
            'success' => true,
            'model' => $result['model'],
            'provider' => $result['provider'],
            'latencyMs' => (int) round(microtime(true) * 1000) - $startedAt,
            'answer' => $result['answer'],
        ]);
    }

    private function try(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Provide text, a question and at least two options', 400);
        }
        $state = is_string($body['state'] ?? null) ? trim((string) $body['state']) : '';
        $question = is_string($body['question'] ?? null) ? trim((string) $body['question']) : '';
        $options = [];
        foreach (($body['options'] ?? []) as $option) {
            if (is_string($option) && trim($option) !== '') {
                $options[] = trim($option);
            }
        }
        if ($state === '' || $question === '' || count($options) < 2 || count($options) > 20) {
            return Response::error('Provide text, a question and at least two options', 400);
        }

        $row = null;
        $requested = is_string($body['model'] ?? null) ? trim((string) $body['model']) : '';
        if ($requested !== '' && strtolower($requested) !== 'auto') {
            $row = $this->rowForModel($requested);
            if ($row === null) {
                return Response::error("Decision model '{$requested}' is not registered", 400);
            }
        } else {
            $row = $this->firstUsableRow();
            if ($row === null) {
                return Response::error('No decision model is enabled and configured', 503);
            }
        }

        try {
            $result = $this->runChoice($row, $state, $question, $options, 'dashboard');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return Response::json([
            'object' => 'decision',
            'model' => $result['model'],
            'provider' => $result['provider'],
            'answers' => [
                'answer' => [
                    'type' => 'choice',
                    'choice' => $result['answer'],
                    'confidence' => $result['confidence'],
                ] + ($result['reasoning'] !== null ? ['reasoning' => $result['reasoning']] : []),
            ],
            'usage' => $result['usage'],
        ]);
    }

    // ── /v1 surface ───────────────────────────────────────────────────────

    private function inference(Request $req, string $path, string $method): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }

        if ($path === '/v1/decisions/models' && $method === 'GET') {
            $data = [];
            foreach ($this->listModels() as $model) {
                if ($model['enabled'] !== true) {
                    continue;
                }
                $data[] = [
                    'id' => $model['modelId'],
                    'object' => 'decision_model',
                    'provider' => $model['platform'],
                    'name' => $model['displayName'],
                    'context_window' => $model['contextWindow'],
                    'available' => $model['healthyKeyCount'] > 0,
                ];
            }
            return Response::json(['object' => 'list', 'data' => $data]);
        }

        if (($path === '/v1/decisions' || $path === '/v1/systemone') && $method === 'POST') {
            $body = [];
            try {
                $body = $req->json();
            } catch (\Throwable) {
                return Response::error('Invalid JSON', 400);
            }
            $questions = is_array($body['questions'] ?? null) ? $body['questions'] : [];
            $fields = is_array($body['fields'] ?? null) ? $body['fields'] : [];
            $state = $body['state'] ?? null;
            if ($state === null || $state === '') {
                return Response::error('Invalid request: state is required', 400);
            }
            if (($questions === []) === ($fields === [])) {
                return Response::error('Invalid request: Send either questions or fields', 400);
            }
            if (count($questions) > 64 || count($fields) > 64) {
                return Response::error('Invalid request: questions and fields hold 1 to 64 entries', 400);
            }

            $requested = is_string($body['model'] ?? null) ? trim((string) $body['model']) : '';
            $row = $requested !== '' && strtolower($requested) !== 'auto'
                ? $this->rowForModel($requested)
                : $this->firstUsableRow();
            if ($row === null) {
                return Response::error(
                    $requested !== '' ? "Decision model '{$requested}' is not registered" : 'No decision model is configured',
                    $requested !== '' ? 400 : 503
                );
            }

            $stateText = is_string($state) ? $state : (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $answers = [];
            $inputTokens = 0;
            $outputTokens = 0;
            try {
                foreach ($questions as $id => $question) {
                    if (!is_array($question)) {
                        return Response::error('Invalid request: each question needs a type and instructions', 400);
                    }
                    $type = (string) ($question['type'] ?? '');
                    if (!in_array($type, self::QUESTION_TYPES, true)) {
                        return Response::error("Invalid request: question '{$id}' has an unknown type", 400);
                    }
                    $instructions = is_string($question['instructions'] ?? null)
                        ? $question['instructions']
                        : (string) json_encode($question['instructions'] ?? '', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    if ($type === 'choice') {
                        $criteria = is_array($question['criteria'] ?? null) ? $question['criteria'] : [];
                        $options = array_map('strval', array_keys($criteria));
                        if (count($options) === 0) {
                            return Response::error("Invalid request: question '{$id}' needs a criteria map of options", 400);
                        }
                        $result = $this->runChoice($row, $stateText, $instructions, $options, null);
                        $answers[$id] = ['type' => 'choice', 'choice' => $result['answer'], 'confidence' => $result['confidence']];
                        $inputTokens += $result['usage']['input_tokens'];
                        $outputTokens += $result['usage']['output_tokens'];
                        continue;
                    }

                    if ($type === 'noul') {
                        $result = $this->runChoice($row, $stateText, $instructions, ['yes', 'no'], null);
                        $answers[$id] = ['type' => 'noul', 'answer' => $result['answer'], 'confidence' => $result['confidence']];
                        $inputTokens += $result['usage']['input_tokens'];
                        $outputTokens += $result['usage']['output_tokens'];
                        continue;
                    }

                    // score: ordered criteria array; the endpoint answers with a
                    // level index, reported back as that level.
                    $levels = is_array($question['criteria'] ?? null) ? array_values($question['criteria']) : [];
                    if (count($levels) === 0) {
                        return Response::error("Invalid request: question '{$id}' needs an ordered criteria array", 400);
                    }
                    $options = array_map(static fn (int $i): string => (string) $i, array_keys($levels));
                    $result = $this->runChoice($row, $stateText, $instructions, $options, null);
                    $index = (int) $result['answer'];
                    $answers[$id] = [
                        'type' => 'score',
                        'score' => is_numeric($levels[0] ?? null) ? (float) $levels[$index] : $index,
                        'confidence' => $result['confidence'],
                    ];
                    $inputTokens += $result['usage']['input_tokens'];
                    $outputTokens += $result['usage']['output_tokens'];
                }
            } catch (\Throwable $e) {
                return $this->failure($e, true);
            }

            return Response::json([
                'object' => 'decision',
                'model' => (string) $row['model_id'],
                'provider' => (string) $row['platform'],
                'answers' => $answers,
                'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
            ]);
        }

        return Response::error('Not Found', 404);
    }

    // ── Row lookup ────────────────────────────────────────────────────────

    private function rowForId(int $id): ?array
    {
        return $this->db->prepare(
            'SELECT * FROM media_models WHERE id = ? AND modality = ?'
        )->get($id, self::MODALITY);
    }

    private function rowForModel(string $modelId): ?array
    {
        return $this->db->prepare(
            'SELECT * FROM media_models
              WHERE modality = ? AND model_id = ? AND enabled = 1
              ORDER BY priority ASC, id ASC LIMIT 1'
        )->get(self::MODALITY, $modelId);
    }

    private function firstUsableRow(): ?array
    {
        foreach ($this->db->prepare(
            'SELECT * FROM media_models WHERE modality = ? AND enabled = 1 ORDER BY priority ASC, id ASC'
        )->all(self::MODALITY) as $row) {
            if ((string) $row['platform'] === 'custom') {
                if ($this->keyIsUsable($row['key_id'] === null ? null : (int) $row['key_id'])) {
                    return $row;
                }
                continue;
            }
            return $row;
        }
        return null;
    }

    // ── Runner ────────────────────────────────────────────────────────────

    /**
     * One choice question against one decision row.
     *
     * @param list<string> $options
     * @return array{model:string,provider:string,answer:?string,confidence:float,reasoning:?string,usage:array{input_tokens:int,output_tokens:int}}
     */
    private function runChoice(array $row, string $state, string $instructions, array $options, ?string $clientAgent): array
    {
        $platform = (string) $row['platform'];
        if ($platform !== 'custom') {
            throw new \RuntimeException(
                'Platform ' . $platform . ' needs its own Bun-side decision adapter; add the endpoint as a '
                . 'custom decision model to run it here',
                502
            );
        }

        $baseUrl = (string) ($row['endpoint_scope'] ?? '');
        if ($baseUrl === '') {
            throw new \RuntimeException('Custom decision endpoint has no base URL', 502);
        }
        $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
        if (!$this->keyIsUsable($keyId)) {
            throw new \RuntimeException('No usable key for this decision endpoint', 503);
        }
        $keyRow = $this->db->prepare('SELECT encrypted_key, iv, auth_tag FROM api_keys WHERE id = ?')->get($keyId);
        $apiKey = $keyRow === null
            ? ''
            : Crypto::decrypt((string) $keyRow['encrypted_key'], (string) $keyRow['iv'], (string) $keyRow['auth_tag']);

        $prompt = $state !== '' ? $instructions . "\n\nState: " . $state : $instructions;
        $payload = [
            'model' => (string) $row['model_id'],
            'prompt' => $prompt,
            'choices' => $options,
            'context' => $state,
        ];

        $startedAt = (int) round(microtime(true) * 1000);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init(rtrim($baseUrl, '/') . '/decide');
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::FETCH_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $latency = (int) round(microtime(true) * 1000) - $startedAt;

        if ($raw === false) {
            $this->log($row, $status === 0 ? 'error' : 'error', $latency, 1, $clientAgent, $error);
            throw new \RuntimeException('decision endpoint unreachable: ' . $error, 502);
        }
        if ($status < 200 || $status >= 300) {
            $this->log($row, 'error', $latency, 1, $clientAgent, 'HTTP ' . $status);
            throw new \RuntimeException('decision endpoint answered HTTP ' . $status, $status >= 400 && $status < 600 ? $status : 502);
        }

        $json = json_decode((string) $raw, true);
        if (!is_array($json) || isset($json['error'])) {
            $this->log($row, 'error', $latency, 1, $clientAgent, 'invalid response');
            throw new \RuntimeException('decision endpoint returned an error or no answer', 502);
        }

        $decision = $json['decision'] ?? null;
        $answer = is_string($decision) ? $decision : (is_numeric($decision) ? (string) (int) $decision : null);
        if ($answer === null || !in_array($answer, $options, true)) {
            $this->log($row, 'error', $latency, 1, $clientAgent, 'decision outside options');
            throw new \RuntimeException(
                'decision endpoint returned ' . ($answer === null ? 'no decision' : "'" . $answer . "'")
                . ', which is not one of its options',
                502
            );
        }
        $confidence = 1.0;
        if (isset($json['confidence'])) {
            if (!is_numeric($json['confidence']) || (float) $json['confidence'] < 0 || (float) $json['confidence'] > 1) {
                throw new \RuntimeException('decision endpoint returned an invalid confidence', 502);
            }
            $confidence = (float) $json['confidence'];
        }

        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $this->log($row, 'ok', $latency, 1, $clientAgent, null);

        return [
            'model' => (string) $row['model_id'],
            'provider' => $platform,
            'answer' => $answer,
            'confidence' => $confidence,
            'reasoning' => is_string($json['reasoning'] ?? null) && $json['reasoning'] !== '' ? $json['reasoning'] : null,
            'usage' => [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ],
        ];
    }

    private function log(array $row, string $status, int $latencyMs, int $questionCount, ?string $clientAgent, ?string $error): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO decision_requests
                        (model_id, platform, key_id, status, latency_ms, question_count, client_agent, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->run(
                (string) $row['model_id'],
                (string) $row['platform'],
                $row['key_id'] === null ? null : (int) $row['key_id'],
                $status,
                $latencyMs,
                $questionCount,
                $clientAgent,
                $error === null ? null : substr($error, 0, 500)
            );
        } catch (\Throwable) {
            // Ledger is diagnostics only.
        }
    }

    private function failure(\Throwable $e, bool $prefix = false): Response
    {
        $status = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 502;
        $type = $status === 400 ? 'invalid_request_error' : ($status === 429 ? 'rate_limit_error' : 'server_error');
        $message = ($prefix ? 'decision error: ' : '') . $e->getMessage();
        return Response::error($message, $status, $type);
    }
}
