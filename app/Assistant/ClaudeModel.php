<?php

namespace App\Assistant;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use GuzzleHttp\Client as HttpClient;
use RuntimeException;

/**
 * Appel de Claude par le SDK officiel (API Messages, outils de l'application).
 *
 * - Réflexion adaptative (toujours active sur ce modèle) ; profondeur réglée par l'« effort ».
 * - Repli automatique côté serveur si le modèle décline une demande.
 * - Cache du préfixe stable (consignes et outils) pour réduire le coût des tours suivants.
 */
final class ClaudeModel implements LanguageModel
{
    private ?Client $client = null;

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $model,
        private readonly string $effort,
        private readonly float $timeout,
        private readonly ?HttpClient $http = null,
    ) {}

    public function isConfigured(): bool
    {
        return (string) $this->apiKey !== '';
    }

    public function complete(string $system, array $tools, array $messages): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException("L'assistant n'est pas configuré : la clé d'API (ANTHROPIC_API_KEY) est absente.");
        }

        try {
            $response = $this->client()->beta->messages->create(
                maxTokens: 16000,
                model: $this->model,
                system: $system,
                tools: $tools === [] ? null : $tools,
                messages: $messages,
                outputConfig: ['effort' => $this->effort],
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIConnectionException $e) {
            throw new RuntimeException("Le service d'IA ne répond pas. Réessayez dans un instant.", previous: $e);
        } catch (APIStatusException $e) {
            report($e);
            throw new RuntimeException("Le service d'IA a renvoyé une erreur ({$e->getType()}). Réessayez dans un instant.", previous: $e);
        }

        return [
            'stop_reason' => $response->stopReason,
            // Format de l'API : rejouable tel quel (blocs de réflexion compris).
            'content' => json_decode(json_encode($response->content), true),
        ];
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: $this->apiKey,
            requestOptions: ['transporter' => $this->http ?? new HttpClient(['timeout' => $this->timeout])],
        );
    }
}
