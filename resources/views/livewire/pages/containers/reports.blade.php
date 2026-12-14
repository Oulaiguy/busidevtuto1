<?php

use App\Enums\Permission;
use App\Models\Container;
use App\Reports\ReportBuilder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Documents et rapports d'un conteneur (module 9) : impression directe, PDF et Excel.
 */
new #[Layout('layouts.app')] class extends Component
{
    public Container $container;

    /** Version du calcul ; vide = version validée, sinon brouillon. */
    #[Url]
    public string $version = '';

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        abort_unless(auth()->user()->can(Permission::ViewReports->value), 403);
        $this->container = $container;
    }

    public function with(ReportBuilder $builder): array
    {
        $calculations = $this->container->calculations()->with('validator')->orderByDesc('version')->get();
        $current = $this->version !== ''
            ? $calculations->firstWhere('version', (int) $this->version)
            : $builder->calculation($this->container);

        return [
            'reports' => ReportBuilder::REPORTS,
            'needsCalculation' => ReportBuilder::NEEDS_CALCULATION,
            'calculations' => $calculations,
            'current' => $current,
            'params' => $this->version !== '' ? ['version' => $this->version] : [],
            'canExport' => auth()->user()->can(Permission::Export->value),
        ];
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700">← {{ $container->internal_reference }}</a>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Documents et rapports</h2>
        </div>
    </div>
</x-slot>

<div class="py-8">
    <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-3">
            <div class="flex flex-wrap items-end gap-4">
                <div>
                    <x-input-label for="version" value="Version du calcul" />
                    <select id="version" wire:model.live="version" class="mt-1 border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="">Version de référence (validée, sinon brouillon)</option>
                        @foreach ($calculations as $c)
                            <option value="{{ $c->version }}">Version {{ $c->version }} · {{ $c->status->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <p class="text-sm text-gray-600 pb-2">
                    @if ($current)
                        Les rapports portent sur la <strong>version {{ $current->version }}</strong> ({{ mb_strtolower($current->status->label()) }}){{ $current->validated_at ? ', validée le '.$current->validated_at->format('d/m/Y').' par '.($current->validator?->name ?? 'utilisateur supprimé').'.' : ', calculée le '.$current->created_at->format('d/m/Y').' :' }}
                        @unless ($current->validated_at)
                            <span class="text-amber-700 font-medium">documents provisoires</span>.
                        @endunless
                    @else
                        Aucun calcul pour ce conteneur : seuls les états de réception, de marchandises, de dépenses et le bilan sont disponibles.
                    @endif
                </p>
            </div>
        </div>

        <div class="bg-white shadow-sm sm:rounded-lg divide-y divide-gray-100">
            @foreach ($reports as $key => $title)
                @php $disabled = ! $current && in_array($key, $needsCalculation, true); @endphp
                <div class="px-6 py-4 flex flex-wrap items-center justify-between gap-3" data-report="{{ $key }}">
                    <div>
                        <span class="text-gray-400 tabular-nums mr-2">{{ $loop->iteration }}.</span>
                        <span @class(['font-medium', 'text-gray-900' => ! $disabled, 'text-gray-400' => $disabled])>{{ $title }}</span>
                        @if ($disabled)
                            <span class="text-xs text-gray-400 ml-2">après le calcul</span>
                        @endif
                    </div>
                    @unless ($disabled)
                        <div class="flex gap-2 text-sm">
                            <a href="{{ route('containers.report', ['container' => $container, 'report' => $key, 'format' => 'html', ...$params]) }}" target="_blank"
                               class="px-3 py-1.5 rounded-md border border-gray-300 text-gray-700 hover:bg-gray-50">Imprimer</a>
                            @if ($canExport)
                                <a href="{{ route('containers.report', ['container' => $container, 'report' => $key, 'format' => 'pdf', ...$params]) }}"
                                   class="px-3 py-1.5 rounded-md border border-gray-300 text-gray-700 hover:bg-gray-50">PDF</a>
                                <a href="{{ route('containers.report', ['container' => $container, 'report' => $key, 'format' => 'xlsx', ...$params]) }}"
                                   class="px-3 py-1.5 rounded-md border border-green-600 text-green-700 hover:bg-green-50">Excel</a>
                            @endif
                        </div>
                    @endunless
                </div>
            @endforeach
        </div>
    </div>
</div>
