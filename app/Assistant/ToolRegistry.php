<?php

namespace App\Assistant;

use App\Models\User;

/**
 * Outils de l'assistant, regroupés par spécialité (section 4.1 du cahier des charges).
 * L'ordre est fixe pour que le début des requêtes reste identique (mise en cache).
 */
final class ToolRegistry
{
    public const SPECIALTIES = [
        'Comptable d\'importation' => [Tools\ListContainers::class, Tools\ReadContainer::class, Tools\CreateContainer::class, Tools\ListExpenses::class, Tools\CreateExpense::class],
        'Gestionnaire des marchandises' => [Tools\CreateItem::class, Tools\SetCartons::class, Tools\ImportExcel::class],
        'Expert en répartition' => [Tools\ProposeAllocation::class],
        'Expert en coût de revient' => [Tools\RunCalculation::class, Tools\ReadResults::class, Tools\ValidateCalculation::class, Tools\CompareContainers::class],
        'Commercial' => [Tools\SimulatePrices::class, Tools\SimulateProfit::class, Tools\SetMargin::class],
        'Contrôleur' => [Tools\CheckContainer::class],
    ];

    /** @return list<Tool> */
    public function all(): array
    {
        return array_map(fn ($class) => app($class), array_merge(...array_values(self::SPECIALTIES)));
    }

    /** @return list<Tool> outils que cet utilisateur a le droit d'utiliser */
    public function for(User $user): array
    {
        return array_values(array_filter($this->all(), fn (Tool $t) => $t->availableTo($user)));
    }

    public function find(string $name, User $user): ?Tool
    {
        foreach ($this->for($user) as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }
}
