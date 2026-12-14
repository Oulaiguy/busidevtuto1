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

    /**
     * Statuts que l'utilisateur choisit lui-même. « Calcul validé » vient de la validation
     * d'un calcul, « Archivé » de l'archivage.
     *
     * @return list<self>
     */
    public static function manual(): array
    {
        return [self::Preparing, self::Shipping, self::Arrived, self::Clearing, self::Received];
    }

    /** Ce qui est possible dans ce statut (tableau du module 2). */
    public function description(): string
    {
        return match ($this) {
            self::Received => 'Saisie des quantités reçues et endommagées',
            self::Validated => 'Données verrouillées ; réouverture par un administrateur (nouvelle version)',
            self::Archived => 'Lecture seule',
            default => 'Toute saisie',
        };
    }

    /** Couleur du badge d'affichage. */
    public function color(): string
    {
        return match ($this) {
            self::Preparing => 'gray',
            self::Shipping, self::Arrived, self::Clearing => 'blue',
            self::Received => 'amber',
            self::Validated => 'green',
            self::Archived => 'slate',
        };
    }

    /** Les données du conteneur sont-elles modifiables dans ce statut ? */
    public function isEditable(): bool
    {
        return ! in_array($this, [self::Validated, self::Archived], true);
    }
}
