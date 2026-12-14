<?php

namespace App\Assistant\Tools;

/** Paramètre « conteneur » commun à la plupart des outils. */
trait ContainerParam
{
    protected function containerProperty(): array
    {
        return ['conteneur' => [
            'type' => 'string',
            'description' => 'Référence interne (ex. CONT-2026-001) ou numéro du conteneur. Facultatif quand la conversation est déjà rattachée à un conteneur.',
        ]];
    }
}
