<?php

namespace App\Assistant\Tools;

use App\Assistant\ToolError;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Validation et droits pour les outils d'écriture, avec des erreurs lisibles par l'assistant. */
trait ValidatesInput
{
    protected function check(array $data, array $rules, array $attributes = []): array
    {
        $validator = validator($data, $rules, [], $attributes);
        if ($validator->fails()) {
            throw new ToolError('Données refusées : '.implode(' ', $validator->errors()->all()));
        }

        return $validator->validated();
    }

    protected function allow($user, string $ability, mixed $arguments, string $message): void
    {
        if (! Gate::forUser($user)->allows($ability, $arguments)) {
            throw new ToolError($message);
        }
    }

    /** Exécute un service et transforme ses refus de validation en erreur d'outil. */
    protected function attempt(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $e) {
            throw new ToolError('Refusé : '.implode(' ', array_merge(...array_values($e->errors()))));
        }
    }
}
