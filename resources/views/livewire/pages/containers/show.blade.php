<?php

use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Services\Containers\ContainerService;
use App\Support\Countries;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Fiche d'un conteneur (module 2) : informations, statut, archivage.
 * Les articles (phase 4), les dépenses (phase 5) et les calculs (phase 7) s'y ajouteront.
 */
new #[Layout('layouts.app')] class extends Component
{
    public Container $container;

    public string $newStatus = '';

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        $this->container = $container;
        $this->newStatus = $container->status->value;
    }

    public function changeStatus(ContainerService $service): void
    {
        $this->authorize('update', $this->container);

        $status = ContainerStatus::tryFrom($this->newStatus);
        if ($status === null) {
            $this->addError('newStatus', 'Statut inconnu.');

            return;
        }

        $service->changeStatus($this->container, $status);
        session()->flash('status', "Statut : {$status->label()}.");
        $this->redirectRoute('containers.show', $this->container, navigate: true);
    }

    public function archive(ContainerService $service): void
    {
        $this->authorize('archive', $this->container);
        $service->archive($this->container, auth()->user());
        session()->flash('status', 'Conteneur archivé : il est désormais en lecture seule.');
        $this->redirectRoute('containers.show', $this->container, navigate: true);
    }

    public function unarchive(ContainerService $service): void
    {
        $this->authorize('unarchive', $this->container);
        $service->unarchive($this->container, auth()->user());
        session()->flash('status', 'Conteneur désarchivé.');
        $this->redirectRoute('containers.show', $this->container, navigate: true);
    }

    public function with(): array
    {
        $this->container->load(['supplier', 'creator', 'calculations.validator'])->loadCount(['items', 'expenses']);

        return [
            'manualStatuses' => ContainerStatus::manual(),
        ];
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Conteneur {{ $container->internal_reference }}
            </h2>
            <x-status-badge :status="$container->status" />
        </div>
        <div class="flex gap-2">
            @can('update', $container)
                <a href="{{ route('containers.edit', $container) }}" wire:navigate
                   class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                    Modifier
                </a>
            @endcan
        </div>
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @error('status')
            <div class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
        @enderror

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2 bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-medium text-gray-900 mb-4">Informations</h3>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2 text-sm">
                    <div><dt class="text-gray-500">Numéro</dt><dd class="font-mono">{{ $container->number }}</dd></div>
                    <div><dt class="text-gray-500">Référence interne</dt><dd>{{ $container->internal_reference }}</dd></div>
                    <div><dt class="text-gray-500">Fournisseur</dt><dd>{{ $container->supplier?->name ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">Pays d'origine</dt><dd>{{ Countries::name($container->origin_country) ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">Commande</dt><dd>{{ $container->ordered_at?->format('d/m/Y') ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">Arrivée</dt><dd>{{ $container->arrived_at?->format('d/m/Y') ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">Réception</dt><dd>{{ $container->received_at?->format('d/m/Y') ?? '—' }}</dd></div>
                    <div>
                        <dt class="text-gray-500">Devise et taux</dt>
                        <dd>
                            @if ($container->currency === 'XOF')
                                Franc CFA (XOF)
                            @else
                                1 {{ $container->currency }} = {{ Format::rate($container->exchange_rate) }} F
                                @if ($container->exchange_rate_date)
                                    <span class="text-gray-500">au {{ $container->exchange_rate_date->format('d/m/Y') }}</span>
                                @endif
                            @endif
                        </dd>
                    </div>
                    @if ($container->notes)
                        <div class="sm:col-span-2"><dt class="text-gray-500">Observations</dt><dd class="whitespace-pre-line">{{ $container->notes }}</dd></div>
                    @endif
                    <div class="sm:col-span-2 text-xs text-gray-400">
                        Créé le {{ $container->created_at->format('d/m/Y à H:i') }}{{ $container->creator ? ' par '.$container->creator->name : '' }}
                    </div>
                </dl>
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-4">
                <h3 class="font-medium text-gray-900">Statut</h3>
                <p class="text-sm text-gray-600">{{ $container->status->description() }}.</p>

                @can('update', $container)
                    <form wire:submit="changeStatus" class="space-y-3">
                        <select wire:model="newStatus" class="block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach ($manualStatuses as $s)
                                <option value="{{ $s->value }}">{{ $s->label() }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('newStatus')" />
                        <x-primary-button>Changer le statut</x-primary-button>
                    </form>
                @endcan

                @can('archive', $container)
                    <div class="border-t border-gray-100 pt-4">
                        <x-danger-button wire:click="archive" wire:confirm="Archiver ce conteneur ? Il passera en lecture seule.">Archiver</x-danger-button>
                    </div>
                @endcan
                @can('unarchive', $container)
                    <div class="border-t border-gray-100 pt-4">
                        <x-secondary-button wire:click="unarchive" wire:confirm="Désarchiver ce conteneur ?">Désarchiver</x-secondary-button>
                    </div>
                @endcan
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-medium text-gray-900">Marchandises</h3>
                <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $container->items_count }} <span class="text-sm font-normal text-gray-500">article(s)</span></p>
                <a href="{{ route('containers.items', $container) }}" wire:navigate class="mt-2 inline-block text-sm text-indigo-600 hover:text-indigo-800">
                    {{ auth()->user()->can('update', $container) ? 'Saisir les articles et les cartons →' : 'Voir les articles →' }}
                </a>
            </div>
            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-medium text-gray-900">Dépenses</h3>
                <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $container->expenses_count }} <span class="text-sm font-normal text-gray-500">dépense(s)</span></p>
                <a href="{{ route('containers.expenses', $container) }}" wire:navigate class="mt-2 inline-block text-sm text-indigo-600 hover:text-indigo-800">
                    {{ auth()->user()->can('manageExpenses', $container) ? 'Saisir les dépenses →' : 'Voir les dépenses →' }}
                </a>
            </div>
        </div>

        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-6 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                <h3 class="font-medium text-gray-900">Versions de calcul</h3>
                <a href="{{ route('containers.calculation', $container) }}" wire:navigate class="text-sm text-indigo-600 hover:text-indigo-800">
                    {{ auth()->user()->can('runCalculation', $container) ? 'Contrôler et calculer le coût de revient →' : 'Voir le coût de revient →' }}
                </a>
                @if ($container->calculations->isNotEmpty())
                    <a href="{{ route('containers.prices', $container) }}" wire:navigate class="text-sm text-indigo-600 hover:text-indigo-800">Prix de vente et rentabilité →</a>
                @endif
                @can('reports.view')
                    <a href="{{ route('containers.reports', $container) }}" wire:navigate class="text-sm text-indigo-600 hover:text-indigo-800">Documents et rapports →</a>
                @endcan
            </div>
            @forelse ($container->calculations as $calculation)
                <div class="px-6 py-3 flex flex-wrap justify-between gap-2 text-sm border-b border-gray-50 last:border-0">
                    <a href="{{ route('containers.calculation', ['container' => $container, 'version' => $calculation->version]) }}" wire:navigate class="text-indigo-600 hover:text-indigo-800">Version {{ $calculation->version }} · {{ $calculation->status->label() }}</a>
                    <span class="tabular-nums">{{ Format::xof($calculation->total_cost_xof) }}</span>
                    <span class="text-gray-500">
                        @if ($calculation->validated_at)
                            validée le {{ $calculation->validated_at->format('d/m/Y') }} par {{ $calculation->validator?->name }}
                        @else
                            calculée le {{ $calculation->created_at->format('d/m/Y') }}
                        @endif
                    </span>
                </div>
            @empty
                <p class="px-6 py-4 text-sm text-gray-500">Aucun calcul pour l'instant.</p>
            @endforelse
        </div>
    </div>
</div>
