<?php

declare(strict_types=1);

namespace Micx\SecVcs;

final class Dispatcher
{
    public function __construct(private \Closure $execute, private bool $mockMode = false)
    {
    }

    public function handle(array $request): array
    {
        $id = $request['id'] ?? null;
        $version = $request['version'] ?? null;
        $responseVersion = $version === 2 ? 2 : 1;

        try {
            if (
                !in_array($version, [1, 2], true)
                || !is_string($id)
                || !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $id)
                || !is_string($request['method'] ?? null)
                || !is_array($request['params'] ?? null)
            ) {
                throw new Fault('INVALID_REQUEST', 'Invalid RPC request');
            }

            // Alte Worker akzeptieren nur Version 1 und würden einen Pfad ignorieren.
            // Version 2 kennzeichnet ausschließlich die gezielten Dateioperationen.
            $scoped = in_array($request['method'], ['purgeChanged', 'push'], true)
                && isset($request['params']['path']);
            if (($version === 2) !== $scoped) {
                throw new Fault('INVALID_REQUEST', 'Single-file purge and push require RPC version 2 with a path');
            }

            // Jeder Request läuft unabhängig; normale Fehler sind endgültige Antworten.
            try {
                $result = ($this->execute)($request['method'], $request['params']);
                $response = ['version' => $responseVersion, 'id' => $id, 'ok' => true, 'result' => $result];
            } catch (Fault $e) {
                $response = $this->error($id, $e, $responseVersion);
            } catch (\TypeError|\ValueError $e) {
                $response = $this->error($id, new Fault('INVALID_REQUEST', 'Invalid parameter type'), $responseVersion);
            } catch (\Throwable $e) {
                $response = $this->error($id, new Fault('OUTCOME_UNKNOWN', 'Operation interrupted; inspect workspace'), $responseVersion);
            }

            if (strlen(json_encode($response, JSON_THROW_ON_ERROR)) > 4194304) {
                return $this->annotate($this->error($id, new Fault('TOO_LARGE', 'Response exceeds 4 MiB'), $responseVersion));
            }

            return $this->annotate($response);
        } catch (Fault $e) {
            return $this->annotate($this->error(is_string($id) ? $id : null, $e, $responseVersion));
        } catch (\Throwable $e) {
            return $this->annotate($this->error(is_string($id) ? $id : null, new Fault('IO_ERROR', 'Cannot process request'), $responseVersion));
        }
    }

    /** Include the server-controlled mock marker even on errors. */
    private function annotate(array $response): array
    {
        if ($this->mockMode) {
            $response['mockMode'] = true;
            if ($response['ok'] && is_array($response['result'])) {
                $response['result']['mockMode'] = true;
            }
        }
        return $response;
    }

    private function error(?string $id, Fault $error, int $version): array
    {
        return [
            'version' => $version,
            'id' => $id,
            'ok' => false,
            'error' => [
                'code' => $error->kind,
                'message' => $error->getMessage(),
                'details' => $error->details,
            ],
        ];
    }
}
