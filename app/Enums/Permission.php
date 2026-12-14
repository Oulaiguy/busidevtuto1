<?php

namespace App\Enums;

/**
 * Permissions de la matrice de la section 3.
 */
enum Permission: string
{
    case ManageUsersAndSettings = 'users.manage';
    case ManageContainers = 'containers.manage';
    case ManageExpenses = 'expenses.manage';
    case ChooseAllocationMethods = 'allocations.choose';
    case RunCalculations = 'calculations.run';
    case ValidateCalculations = 'calculations.validate';
    case ReopenCalculations = 'calculations.reopen';
    case ManagePricing = 'pricing.manage';
    case ViewReports = 'reports.view';
    case Export = 'reports.export';
    case UseAssistant = 'assistant.use';
    case UseAssistantReadOnly = 'assistant.read';
    case ArchiveContainers = 'containers.archive';

    public function label(): string
    {
        return match ($this) {
            self::ManageUsersAndSettings => 'Gérer les utilisateurs et les paramètres',
            self::ManageContainers => 'Créer et modifier conteneurs, articles, cartons',
            self::ManageExpenses => 'Saisir les dépenses',
            self::ChooseAllocationMethods => 'Choisir les méthodes de répartition',
            self::RunCalculations => 'Lancer un calcul de coût de revient',
            self::ValidateCalculations => 'Valider un calcul',
            self::ReopenCalculations => 'Rouvrir un calcul validé (nouvelle version)',
            self::ManagePricing => 'Définir les marges et les prix de vente',
            self::ViewReports => 'Consulter tableaux de bord et rapports',
            self::Export => 'Exporter Excel et PDF',
            self::UseAssistant => "Utiliser l'assistant",
            self::UseAssistantReadOnly => "Utiliser l'assistant en lecture seule",
            self::ArchiveContainers => 'Archiver un conteneur',
        };
    }
}
