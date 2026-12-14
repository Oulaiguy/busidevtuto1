<?php

namespace App\Assistant;

use App\Enums\Permission;
use App\Models\User;

/**
 * Outil de l'application mis à la disposition de l'assistant.
 *
 * - Un outil de lecture s'exécute aussitôt (run).
 * - Un outil d'écriture ne fait qu'une proposition (prepare) : l'enregistrement a lieu
 *   quand l'utilisateur clique « Confirmer » (execute), avec ses droits à ce moment-là.
 */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /** @return array<string, mixed> propriétés du schéma JSON des paramètres */
    abstract protected function properties(): array;

    /** @return list<string> */
    protected function required(): array
    {
        return [];
    }

    /** Droits nécessaires pour voir et utiliser l'outil. */
    public function permission(): ?Permission
    {
        return null;
    }

    public function writes(): bool
    {
        return false;
    }

    public function availableTo(User $user): bool
    {
        if ($this->writes() && ! $user->can(Permission::UseAssistant->value)) {
            return false;
        }

        return $this->permission() === null || $user->can($this->permission()->value);
    }

    /** @return array<string, mixed> définition envoyée au modèle */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'inputSchema' => [
                'type' => 'object',
                'properties' => $this->properties() ?: new \stdClass,
                'required' => $this->required(),
            ],
        ];
    }

    /**
     * Outil de lecture : résultat renvoyé au modèle.
     *
     * @return array<string, mixed>
     */
    public function run(array $input, ToolContext $context): array
    {
        throw new \LogicException(static::class.' est un outil d\'écriture.');
    }

    /**
     * Outil d'écriture : contrôle la demande sans rien enregistrer.
     *
     * @return array{summary: string, lines: list<array{0: string, 1: string}>, table?: array{head: list<string>, rows: list<list<string>>}, params: array<string, mixed>}
     */
    public function prepare(array $input, ToolContext $context): array
    {
        throw new \LogicException(static::class.' est un outil de lecture.');
    }

    /**
     * Outil d'écriture : enregistre après confirmation.
     *
     * @return array<string, mixed>
     */
    public function execute(array $params, ToolContext $context): array
    {
        throw new \LogicException(static::class.' est un outil de lecture.');
    }

    protected function string(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;

        return $value === null || $value === '' ? null : trim((string) $value);
    }
}
