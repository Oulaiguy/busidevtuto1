<?php

namespace App\Services\Costing;

use App\Domain\Costing\ExpenseInput;
use App\Domain\Costing\ItemInput;
use App\Enums\AllocationMethod;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\Expense;

/**
 * Traduit un conteneur enregistré en entrées pour le moteur de calcul.
 */
final class ContainerCostingInputs
{
    /**
     * @return array{items: list<ItemInput>, expenses: list<ExpenseInput>}
     */
    public function build(Container $container): array
    {
        $container->loadMissing(['items.product', 'items.cartons', 'expenses.allocationInputs']);

        $items = $container->items->map(function (ContainerItem $item) use ($container) {
            $item->setRelation('container', $container);

            return new ItemInput(
                id: $item->id,
                label: $item->product->name,
                purchaseXof: $item->purchaseXof(),
                sellableQuantity: $item->sellableQuantity(),
                cartonCount: $item->cartonCount(),
                weight: $item->totalWeight(),
                volume: $item->totalVolume(),
            );
        })->values()->all();

        $expenses = $container->expenses->sortBy('id')->map(fn (Expense $expense) => ExpenseInput::make(
            id: $expense->id,
            label: $expense->label,
            amountXof: $expense->amount_xof,
            method: $expense->allocation_method,
            incorporable: $expense->is_incorporable,
            parameters: $this->parameters($expense),
        ))->values()->all();

        return ['items' => $items, 'expenses' => $expenses];
    }

    /**
     * @return array<int|string, string|null>
     */
    private function parameters(Expense $expense): array
    {
        $parameters = [];

        foreach ($expense->allocationInputs as $input) {
            if ($expense->allocation_method === AllocationMethod::Combined) {
                $parameters[$input->basis->value] = $input->value;
            } else {
                $parameters[$input->container_item_id] = $input->value;
            }
        }

        return $parameters;
    }
}
