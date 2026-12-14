<?php

namespace App\Enums;

/**
 * Rôles de la section 3. Le nom technique est stocké dans spatie/laravel-permission.
 */
enum Role: string
{
    case Admin = 'admin';
    case Accountant = 'accountant';
    case Sales = 'sales';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrateur',
            self::Accountant => 'Comptable',
            self::Sales => 'Commercial',
            self::Viewer => 'Lecteur',
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => Permission::cases(),
            self::Accountant => [
                Permission::ManageContainers,
                Permission::ManageExpenses,
                Permission::ChooseAllocationMethods,
                Permission::RunCalculations,
                Permission::ValidateCalculations,
                Permission::ManagePricing,
                Permission::ViewReports,
                Permission::Export,
                Permission::UseAssistant,
            ],
            self::Sales => [
                Permission::ManagePricing,
                Permission::ViewReports,
                Permission::Export,
                Permission::UseAssistant,
            ],
            self::Viewer => [
                Permission::ViewReports,
                Permission::Export,
                Permission::UseAssistantReadOnly,
            ],
        };
    }
}
