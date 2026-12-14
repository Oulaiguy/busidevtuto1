<?php

use App\Enums\CalculationStatus;
use App\Models\Container;
use App\Models\CostCalculation;
use App\Services\Users\UserManager;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Tableau de bord (module 1). Les indicateurs ne comptent que les calculs validés ;
 * les conteneurs sans calcul validé sont affichés à part.
 */
new #[Layout('layouts.app')] class extends Component
{
    public function with(UserManager $users): array
    {
        $validated = CostCalculation::query()->where('status', CalculationStatus::Validated);

        return [
            'role' => $users->roleOf(auth()->user()),
            'indicators' => [
                ['label' => 'Conteneurs', 'value' => Format::number(Container::count())],
                ['label' => 'Total des achats', 'value' => Format::xof((clone $validated)->sum('total_purchase_xof'))],
                ['label' => "Total des frais d'importation", 'value' => Format::xof((clone $validated)->sum('total_charges_xof'))],
                ['label' => 'Coût total des importations', 'value' => Format::xof((clone $validated)->sum('total_cost_xof'))],
            ],
            'pending' => Container::query()
                ->where('status', '!=', \App\Enums\ContainerStatus::Archived)
                ->whereDoesntHave('calculations', fn ($q) => $q->where('status', CalculationStatus::Validated))
                ->latest()
                ->limit(10)
                ->get(),
        ];
    }
}; ?>

<x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Tableau de bord</h2>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <p class="text-gray-700">
            Bonjour {{ auth()->user()->name }}
            @if ($role)
                — <span class="font-medium">{{ $role->label() }}</span>
            @endif
        </p>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($indicators as $indicator)
                <div class="bg-white shadow-sm sm:rounded-lg p-5">
                    <div class="text-sm text-gray-500">{{ $indicator['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">{{ $indicator['value'] }}</div>
                </div>
            @endforeach
        </div>
        <p class="text-xs text-gray-500">Les montants ne comprennent que les calculs validés.</p>

        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-5 py-4 border-b border-gray-100">
                <h3 class="font-medium text-gray-900">Conteneurs sans calcul validé</h3>
            </div>
            @forelse ($pending as $container)
                <div class="px-5 py-3 flex justify-between text-sm border-b border-gray-50 last:border-0">
                    <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-indigo-600 hover:text-indigo-800">
                        {{ $container->internal_reference }} · {{ $container->number }}
                    </a>
                    <x-status-badge :status="$container->status" />
                </div>
            @empty
                <p class="px-5 py-4 text-sm text-gray-500">Aucun.</p>
            @endforelse
        </div>
    </div>
</div>
