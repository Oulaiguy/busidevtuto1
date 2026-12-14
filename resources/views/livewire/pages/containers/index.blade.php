<?php

use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * Liste des conteneurs (module 2). Les conteneurs archivés sont masqués sauf si on les demande.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $status = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $containers = Container::query()
            ->with(['supplier', 'validatedCalculation'])
            ->withCount('items')
            ->when($this->search !== '', function ($q) {
                $term = '%'.$this->search.'%';
                $q->where(fn ($q) => $q->where('number', 'like', $term)
                    ->orWhere('internal_reference', 'like', $term)
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $term)));
            })
            ->when($this->status === '', fn ($q) => $q->where('status', '!=', ContainerStatus::Archived))
            ->when($this->status !== '' && $this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->latest('id')
            ->paginate(20);

        return [
            'containers' => $containers,
            'statuses' => ContainerStatus::cases(),
        ];
    }
}; ?>

<x-slot name="header">
    <div class="flex items-center justify-between">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Conteneurs</h2>
        @can('create', App\Models\Container::class)
            <a href="{{ route('containers.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700">
                Nouveau conteneur
            </a>
        @endcan
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <div class="flex flex-col gap-3 sm:flex-row">
            <x-text-input wire:model.live.debounce.300ms="search" type="search" placeholder="Rechercher : numéro, référence, fournisseur" class="w-full sm:w-96" />
            <select wire:model.live="status" class="border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                <option value="">Tous sauf archivés</option>
                @foreach ($statuses as $s)
                    <option value="{{ $s->value }}">{{ $s->label() }}</option>
                @endforeach
                <option value="all">Tous, archivés compris</option>
            </select>
        </div>

        <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th class="px-4 py-3 font-medium">Référence</th>
                        <th class="px-4 py-3 font-medium">Numéro</th>
                        <th class="px-4 py-3 font-medium">Fournisseur</th>
                        <th class="px-4 py-3 font-medium">Arrivée</th>
                        <th class="px-4 py-3 font-medium text-right">Articles</th>
                        <th class="px-4 py-3 font-medium text-right">Coût total validé</th>
                        <th class="px-4 py-3 font-medium">Statut</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($containers as $container)
                        <tr wire:key="c-{{ $container->id }}" class="hover:bg-gray-50">
                            <td class="px-4 py-3">
                                <a href="{{ route('containers.show', $container) }}" wire:navigate class="font-medium text-indigo-600 hover:text-indigo-800">
                                    {{ $container->internal_reference }}
                                </a>
                            </td>
                            <td class="px-4 py-3 font-mono">{{ $container->number }}</td>
                            <td class="px-4 py-3">{{ $container->supplier?->name ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $container->arrived_at?->format('d/m/Y') ?? '—' }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ $container->items_count }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ $container->validatedCalculation ? Format::xof($container->validatedCalculation->total_cost_xof) : '—' }}</td>
                            <td class="px-4 py-3"><x-status-badge :status="$container->status" /></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-8 text-center text-gray-500">Aucun conteneur.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $containers->links() }}
    </div>
</div>
