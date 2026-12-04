<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Changeguard\Integrations;

/**
 * Read-only Dynatrace Problems API v2 client (fail-open).
 *
 * Strictly GET-only: queries recent or active problems affecting target
 * Dynatrace entity IDs/selectors to feed ChangeGuard's risk scorer.
 * Never mutates Dynatrace state and never blocks GLPI if unreachable.
 */
final class DynatraceClient
{
    /** @var callable(string, array<string, string>, int): array{status: int, body: string}|null */
    private $transport;

    /**
     * @param callable(string, array<string, string>, int): array{status: int, body: string}|null $transport
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly string $baseUrl,
        private readonly string $apiToken,
        private readonly int $timeoutSeconds = 3,
        private readonly int $lookbackHours = 24,
        ?callable $transport = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * Fetch recent problems for a list of Dynatrace entity IDs (e.g. HOST-..., SERVICE-...).
     *
     * @param list<string> $entityIds
     * @return array{
     *   available: bool,
     *   open_count: int,
     *   recent_resolved_count: int,
     *   problems: list<array{id: string, title: string, status: string, severity: string, impact: string}>,
     *   error: ?string
     * }
     */
    public function fetchProblemsForEntities(array $entityIds): array
    {
        $empty = [
            'available'             => false,
            'open_count'            => 0,
            'recent_resolved_count' => 0,
            'problems'              => [],
            'error'                 => null,
        ];

        if (!$this->enabled || $this->baseUrl === '' || $this->apiToken === '') {
            return $empty;
        }

        // Sanitize entity IDs strictly (alphanumeric, hyphen, underscore).
        $cleanIds = [];
        foreach ($entityIds as $id) {
            $id = trim($id);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{3,128}$/', $id)) {
                $cleanIds[] = $id;
            }
        }
        $cleanIds = array_values(array_unique($cleanIds));

        if ($cleanIds === []) {
            $empty['available'] = true;
            return $empty;
        }

        $selector = 'affectedEntities(' . implode(',', array_map(static fn (string $id): string => '"' . $id . '"', $cleanIds)) . ')';
        $query = http_build_query([
            'from'            => 'now-' . max(1, min(168, $this->lookbackHours)) . 'h',
            'problemSelector' => $selector,
            'pageSize'        => 25,
        ]);
        $url = rtrim($this->baseUrl, '/') . '/api/v2/problems?' . $query;
        $headers = [
            'Authorization' => 'Api-Token ' . $this->apiToken,
            'Accept'        => 'application/json',
        ];

        try {
            $response = $this->transport !== null
                ? ($this->transport)($url, $headers, $this->timeoutSeconds)
                : $this->defaultGet($url, $headers, $this->timeoutSeconds);

            if (($response['status'] ?? 0) < 200 || ($response['status'] ?? 0) >= 300) {
                $empty['error'] = 'Dynatrace HTTP ' . (int) ($response['status'] ?? 0);
                return $empty;
            }

            $decoded = json_decode((string) ($response['body'] ?? ''), true);
            if (!is_array($decoded) || !isset($decoded['problems']) || !is_array($decoded['problems'])) {
                $empty['error'] = 'Malformed Dynatrace response';
                return $empty;
            }

            $problems = [];
            $openCount = 0;
            $resolvedCount = 0;

            foreach ($decoded['problems'] as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $status = strtoupper((string) ($p['status'] ?? 'OPEN'));
                if ($status === 'OPEN') {
                    $openCount++;
                } else {
                    $resolvedCount++;
                }
                $problems[] = [
                    'id'       => (string) ($p['displayId'] ?? $p['problemId'] ?? ''),
                    'title'    => (string) ($p['title'] ?? 'Dynatrace Problem'),
                    'status'   => $status,
                    'severity' => strtoupper((string) ($p['severityLevel'] ?? 'CUSTOM_ALERT')),
                    'impact'   => strtoupper((string) ($p['impactLevel'] ?? 'INFRASTRUCTURE')),
                ];
            }

            return [
                'available'             => true,
                'open_count'            => $openCount,
                'recent_resolved_count' => $resolvedCount,
                'problems'              => $problems,
                'error'                 => null,
            ];
        } catch (\Throwable $e) {
            // Fail-open: never leak token or block change flow.
            $empty['error'] = 'Dynatrace unreachable';
            return $empty;
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function defaultGet(string $url, array $headers, int $timeoutSeconds): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('Dynatrace endpoint must use HTTPS.');
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'header'          => implode("\r\n", $headerLines),
                'timeout'         => $timeoutSeconds,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }

        return [
            'status' => $status,
            'body'   => is_string($body) ? $body : '',
        ];
    }
}
