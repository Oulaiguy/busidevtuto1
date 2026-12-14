<?php

namespace App\Assistant;

/**
 * Modèle de langage appelé par l'assistant. Les messages et la réponse sont au format
 * de l'API Messages (tableaux « type » / « text » / « tool_use »…), ce qui permet de les
 * conserver en base et de les rejouer à l'identique.
 */
interface LanguageModel
{
    public function isConfigured(): bool;

    /**
     * @param  list<array<string, mixed>>  $tools
     * @param  list<array<string, mixed>>  $messages
     * @return array{stop_reason: ?string, content: list<array<string, mixed>>}
     */
    public function complete(string $system, array $tools, array $messages): array;
}
