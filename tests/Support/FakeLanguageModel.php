<?php

namespace Tests\Support;

use App\Assistant\LanguageModel;

/** Modèle simulé : renvoie des réponses écrites à l'avance et garde les requêtes reçues. */
final class FakeLanguageModel implements LanguageModel
{
    /** @var list<array{system: string, tools: array, messages: array}> */
    public array $requests = [];

    /** @param  list<array{stop_reason: string, content: list<array<string, mixed>>}>  $responses */
    public function __construct(private array $responses = [], private bool $configured = true) {}

    public function queue(array ...$responses): self
    {
        array_push($this->responses, ...$responses);

        return $this;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function complete(string $system, array $tools, array $messages): array
    {
        $this->requests[] = compact('system', 'tools', 'messages');

        return array_shift($this->responses) ?? self::text('(fin du scénario)');
    }

    public static function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    public static function tool(string $name, array $input = [], string $id = 'tu_1', string $before = ''): array
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-'.$id]];
        if ($before !== '') {
            $content[] = ['type' => 'text', 'text' => $before];
        }
        $content[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];

        return ['stop_reason' => 'tool_use', 'content' => $content];
    }

    /** Noms des outils proposés lors de la dernière requête. */
    public function toolNames(): array
    {
        return array_column(end($this->requests)['tools'], 'name');
    }
}
