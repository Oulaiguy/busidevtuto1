<?php

namespace App\Policies;

use App\Enums\ContainerStatus;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\User;

/**
 * Droits sur les conteneurs (section 3), vérifiés côté serveur pour chaque action.
 */
class ContainerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewReports->value);
    }

    public function view(User $user, Container $container): bool
    {
        return $user->can(Permission::ViewReports->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::ManageContainers->value);
    }

    /** Modification de la fiche et changement de statut : seulement tant que le conteneur n'est pas verrouillé. */
    public function update(User $user, Container $container): bool
    {
        return $user->can(Permission::ManageContainers->value) && $container->isEditable();
    }

    /** Saisie des dépenses et choix des méthodes de répartition, tant que le conteneur n'est pas verrouillé. */
    public function manageExpenses(User $user, Container $container): bool
    {
        return $user->can(Permission::ManageExpenses->value)
            && $user->can(Permission::ChooseAllocationMethods->value)
            && $container->isEditable();
    }

    /** Lancer un calcul (brouillon) : possible tant que le conteneur n'est pas verrouillé. */
    public function runCalculation(User $user, Container $container): bool
    {
        return $user->can(Permission::RunCalculations->value) && $container->isEditable();
    }

    public function validateCalculation(User $user, Container $container): bool
    {
        return $user->can(Permission::ValidateCalculations->value) && $container->isEditable();
    }

    /** Rouvrir un calcul validé : administrateur uniquement (section 3). */
    public function reopenCalculation(User $user, Container $container): bool
    {
        return $user->can(Permission::ReopenCalculations->value) && $container->status === ContainerStatus::Validated;
    }

    public function archive(User $user, Container $container): bool
    {
        return $user->can(Permission::ArchiveContainers->value) && $container->status !== ContainerStatus::Archived;
    }

    public function unarchive(User $user, Container $container): bool
    {
        return $user->can(Permission::ArchiveContainers->value) && $container->status === ContainerStatus::Archived;
    }
}
