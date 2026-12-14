<?php

namespace App\Assistant;

use App\Models\Container;
use App\Models\Conversation;
use App\Models\User;

/**
 * Ce que voit un outil : l'utilisateur connecté (ses droits s'appliquent) et la conversation.
 */
final class ToolContext
{
    public function __construct(
        public readonly User $user,
        public readonly Conversation $conversation,
    ) {}

    /**
     * Conteneur désigné par sa référence interne ou son numéro ; à défaut, celui de la conversation.
     * L'utilisateur doit pouvoir le consulter.
     */
    public function container(?string $reference): Container
    {
        $reference = trim((string) $reference);

        $container = $reference === ''
            ? $this->conversation->container
            : Container::where('internal_reference', $reference)
                ->orWhere('number', strtoupper(str_replace(' ', '', $reference)))
                ->first();

        if (! $container) {
            throw new ToolError($reference === ''
                ? 'Aucun conteneur indiqué : demandez à l\'utilisateur de quel conteneur il s\'agit (lister_conteneurs aide à le retrouver).'
                : "Conteneur « {$reference} » introuvable. Utilisez lister_conteneurs pour voir les références.");
        }
        if (! $this->user->can('view', $container)) {
            throw new ToolError("L'utilisateur n'a pas le droit de consulter ce conteneur.");
        }

        // La conversation se rattache au premier conteneur concerné.
        if ($this->conversation->container_id === null) {
            $this->conversation->update(['container_id' => $container->id]);
            $this->conversation->setRelation('container', $container);
        }

        return $container;
    }

    /** Lien vers un écran de l'application, à citer dans la réponse. */
    public function url(string $route, mixed $parameters = []): string
    {
        return route($route, $parameters);
    }
}
