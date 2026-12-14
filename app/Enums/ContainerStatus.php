<?php

namespace App\Enums;

/**
 * Statuts d'un conteneur (module 2).
 */
enum ContainerStatus: string
{
    case Preparing = 'preparing';
    case Shipping = 'shipping';
    case Arrived = 'arrived';
    case Clearing = 'clearing';
    case Received = 'received';
    case Validated = 'validated';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'En préparation',
            self::Shipping => "En cours d'expédition",
            self::Arrived => 'Arrivé',
            self::Clearing => 'En cours de dédouanement',
            self::Received => 'Réceptionné',
            self::Validated => 'Calcul validé',
            self::Archived => 'Archivé',
        };
    }

    /** Les données du conteneur sont-elles modifiables dans ce statut ? */
    public function isEditable(): bool
    {
        return ! in_array($this, [self::Validated, self::Archived], true);
    }
}
