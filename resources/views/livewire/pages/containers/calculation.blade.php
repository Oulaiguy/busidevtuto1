<?php

use App\Domain\Costing\CalculationBlocked;
use App\Enums\AllocationMethod;
use App\Enums\CalculationStatus;
use App\Enums\CartonMode;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\CostCalculation;
use App\Services\Costing\ContainerControl;
use App\Services\Costing\CostCalculationService;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Coût de revient d'un conteneur (modules 5 et 7 du workflow) : contrôle, calcul,
 * répartition détaillée, validation, réouverture et versions.
 *
 * L'affichage d'une version s'appuie sur les entrées enregistrées avec elle
 * (inputs_snapshot) : une version ancienne reste lisible même si les données ont changé.
 */
new #[Layout('layouts.app')] class extends Component
{
    public Container $container;

    #[Url]
    public ?int $version = null;

    public bool $reopening = false;
    public string $reason = '';

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        $this->container = $container;
    }

    public function calculate(CostCalculationService $service): void
    {
        $this->authorize('runCalculation', $this->container);

        try {
            $calculation = $service->calculate($this->container->fresh(), auth()->user());
        } catch (CalculationBlocked) {
            $this->addError('calculation', 'Calcul bloqué : corrigez les anomalies listées dans le contrôle.');

            return;
        }

        $this->version = $calculation->version;
        session()->flash('status', "Calcul effectué (version {$calculation->version}, brouillon). Vérifiez les résultats puis validez.");
    }

    public function validateCalculation(CostCalculationService $service): void
    {
        $this->authorize('validateCalculation', $this->container);
        $draft = $this->container->calculations()->where('status', CalculationStatus::Draft)->firstOrFail();

        $service->validate($draft, auth()->user());

        session()->flash('status', "Version {$draft->version} validée : le conteneur est verrouillé.");
        $this->redirectRoute('containers.calculation', ['container' => $this->container, 'version' => $draft->version], navigate: true);
    }

    public function reopen(CostCalculationService $service): void
    {
        $this->authorize('reopenCalculation', $this->container);
        $this->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], [], ['reason' => 'motif']);

        $service->reopen($this->container, auth()->user(), $this->reason);

        session()->flash('status', 'Calcul rouvert : la version validée est conservée comme « remplacée ». Corrigez les données puis relancez le calcul : une nouvelle version sera créée.');
        $this->redirectRoute('containers.calculation', $this->container, navigate: true);
    }

    public function with(ContainerControl $control, CostCalculationService $service): array
    {
        $this->container->refresh();
        $calculations = $this->container->calculations()->with(['validator'])->get();

        $selected = $this->version
            ? $calculations->firstWhere('version', $this->version)
            : ($calculations->firstWhere('status', CalculationStatus::Draft)
                ?? $calculations->firstWhere('status', CalculationStatus::Validated)
                ?? $calculations->last());

        return [
            'control' => $this->container->isEditable() ? $control->check($this->container) : null,
            'calculations' => $calculations,
            'selected' => $selected,
            'view' => $selected ? $this->present($selected, $calculations) : null,
            'upToDate' => $selected?->status === CalculationStatus::Draft ? $service->isUpToDate($selected) : true,
            'can' => [
                'run' => auth()->user()->can('runCalculation', $this->container),
                'validate' => auth()->user()->can('validateCalculation', $this->container),
                'reopen' => auth()->user()->can('reopenCalculation', $this->container),
            ],
        ];
    }

    /**
     * Prépare l'affichage d'une version à partir de ses entrées enregistrées.
     */
    private function present(CostCalculation $calculation, $calculations): array
    {
        $snapshot = $calculation->inputs_snapshot;
        $itemLabels = collect($snapshot['items'])->mapWithKeys(fn ($i) => [$i['id'] => $i['label']]);
        $expenses = collect($snapshot['expenses']);

        $allocations = $calculation->allocations()->get()->groupBy('expense_id');
        $landed = $calculation->landedCosts()->get()->keyBy('container_item_id');

        // Version précédente comparable (validée ou remplacée) pour la colonne d'écart.
        $previous = $calculations->filter(fn ($c) => $c->version < $calculation->version && $c->status !== CalculationStatus::Draft)->last();
        $previousCosts = $previous ? $previous->landedCosts()->pluck('unit_cost', 'container_item_id') : collect();

        // Cartons actuels (seulement pour la version en cours : une version remplacée a pu changer depuis).
        $cartons = $calculation->status === CalculationStatus::Superseded ? collect() :
            ContainerItem::with('cartons')->whereIn('id', $landed->keys())->get()->keyBy('id');

        $rows = [];
        foreach ($landed as $itemId => $l) {
            $unit = $l->sellable_quantity > 0 ? BigDecimal::of($l->unit_cost) : null;
            $carton = null;
            if ($unit && ($item = $cartons[$itemId] ?? null)) {
                $pieces = $item->carton_mode === CartonMode::Uniform
                    ? array_filter([(int) $item->uniform_pieces_per_carton])
                    : $item->cartons->pluck('pieces')->unique()->sort()->values()->all();
                if ($pieces) {
                    $costs = array_map(fn ($p) => $unit->multipliedBy($p)->toScale(0, RoundingMode::HalfUp), $pieces);
                    $carton = count($costs) === 1 ? Format::xof($costs[0]) : 'de '.Format::xof(min($costs)).' à '.Format::xof(max($costs));
                }
            }

            $delta = null;
            if ($unit && isset($previousCosts[$itemId]) && BigDecimal::of($previousCosts[$itemId])->isPositive()) {
                $delta = $unit->minus($previousCosts[$itemId])->dividedBy($previousCosts[$itemId], 4, RoundingMode::HalfUp);
            }

            $rows[] = [
                'id' => $itemId,
                'label' => $itemLabels[$itemId] ?? "#$itemId",
                'purchase' => $l->purchase_xof,
                'charges' => $l->charges_xof,
                'total' => $l->total_cost_xof,
                'sellable' => $l->sellable_quantity,
                'unit' => $unit,
                'carton' => $carton,
                'delta' => $delta,
            ];
        }

        $columns = $expenses->where('incorporable', true)->map(fn ($e) => [
            'id' => $e['id'],
            'label' => $e['label'],
            'amount' => $e['amount_xof'],
            'method' => AllocationMethod::from($e['method'])->label(),
            'cells' => ($allocations[$e['id']] ?? collect())->keyBy('container_item_id'),
            'allocated' => ($allocations[$e['id']] ?? collect())->reduce(fn ($c, $a) => $c->plus($a->amount_xof), BigDecimal::zero()),
        ])->values();

        return [
            'rows' => $rows,
            'columns' => $columns,
            'excluded' => $expenses->where('incorporable', false)->values(),
            'previous' => $previous,
        ];
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-gray-500 hover:text-gray-700">← {{ $container->internal_reference }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Coût de revient</h2>
        <x-status-badge :status="$container->status" />
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @error('calculation')
            <div class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
        @enderror

        {{-- Contrôle --}}
        @if ($control)
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-medium text-gray-900">Contrôle du conteneur</h3>
                    @if ($can['run'])
                        <x-primary-button type="button" wire:click="calculate" :disabled="count($control['blocking']) > 0">
                            {{ $calculations->contains('status', CalculationStatus::Draft) ? 'Relancer le calcul' : 'Lancer le calcul' }}
                        </x-primary-button>
                    @endif
                </div>

                @if ($control['blocking'])
                    <div class="rounded-md bg-red-50 p-4">
                        <p class="text-sm font-medium text-red-800">Le calcul est bloqué :</p>
                        <ul class="mt-2 list-disc ps-5 text-sm text-red-700 space-y-1">
                            @foreach ($control['blocking'] as $issue)<li>{{ $issue }}</li>@endforeach
                        </ul>
                        <p class="mt-2 text-sm text-red-700">
                            Corrigez dans <a href="{{ route('containers.items', $container) }}" wire:navigate class="underline">Marchandises</a>
                            ou <a href="{{ route('containers.expenses', $container) }}" wire:navigate class="underline">Dépenses</a>.
                        </p>
                    </div>
                @endif
                @if ($control['warnings'])
                    <div class="rounded-md bg-amber-50 p-4">
                        <p class="text-sm font-medium text-amber-800">Points à vérifier :</p>
                        <ul class="mt-2 list-disc ps-5 text-sm text-amber-800 space-y-1">
                            @foreach ($control['warnings'] as $w)<li>{{ $w }}</li>@endforeach
                        </ul>
                    </div>
                @endif
                @if (! $control['blocking'] && ! $control['warnings'])
                    <p class="text-sm text-green-700">Aucune anomalie : le conteneur est prêt pour le calcul.</p>
                @endif
            </div>
        @endif

        {{-- Versions --}}
        @if ($calculations->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <span class="text-gray-600">Versions :</span>
                @foreach ($calculations as $c)
                    <a href="{{ route('containers.calculation', ['container' => $container, 'version' => $c->version]) }}" wire:navigate
                       class="rounded-md px-3 py-1 ring-1 ring-inset {{ $selected?->id === $c->id ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-50' }}">
                        v{{ $c->version }} · {{ $c->status->label() }}
                    </a>
                @endforeach
            </div>
        @endif

        @if (! $selected)
            <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm text-gray-600">Aucun calcul pour l'instant.</div>
        @else
            {{-- Bandeau de la version --}}
            <div @class([
                'rounded-lg p-5 space-y-3',
                'bg-white shadow-sm' => $selected->status === CalculationStatus::Draft,
                'bg-green-50 ring-1 ring-green-200' => $selected->status === CalculationStatus::Validated,
                'bg-slate-100' => $selected->status === CalculationStatus::Superseded,
            ])>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="text-sm space-y-1">
                        <p class="text-base font-medium text-gray-900">Version {{ $selected->version }} · {{ $selected->status->label() }}</p>
                        <p class="text-gray-600">
                            Calculée le {{ $selected->created_at->format('d/m/Y à H:i') }}
                            @if ($selected->validated_at)
                                · validée le {{ $selected->validated_at->format('d/m/Y à H:i') }} par {{ $selected->validator?->name }}
                            @endif
                        </p>
                        <p class="text-gray-600">
                            Achats {{ Format::xof($selected->total_purchase_xof) }} + frais {{ Format::xof($selected->total_charges_xof) }}
                            = <span class="font-semibold text-gray-900">{{ Format::xof($selected->total_cost_xof) }}</span>
                        </p>
                        <p class="text-xs text-gray-400 font-mono" title="Empreinte des entrées : un même jeu de données donne toujours la même empreinte et le même résultat.">
                            Empreinte {{ substr($selected->inputs_hash, 0, 12) }}
                        </p>
                    </div>

                    <div class="flex flex-col items-end gap-2">
                        @if ($selected->status === CalculationStatus::Draft && $can['validate'])
                            <x-primary-button type="button" wire:click="validateCalculation" :disabled="! $upToDate"
                                wire:confirm="Valider la version {{ $selected->version }} ? Le conteneur sera verrouillé : seul un administrateur pourra le rouvrir.">
                                Valider le calcul
                            </x-primary-button>
                        @endif
                        @if ($selected->status !== CalculationStatus::Superseded)
                            <a href="{{ route('containers.prices', $container) }}" wire:navigate class="text-sm text-indigo-600 hover:text-indigo-800">Prix de vente et rentabilité →</a>
                        @endif
                        @if ($selected->status === CalculationStatus::Validated && $can['reopen'])
                            <x-secondary-button wire:click="$toggle('reopening')">Rouvrir le calcul</x-secondary-button>
                        @endif
                    </div>
                </div>

                @if ($selected->status === CalculationStatus::Draft && ! $upToDate)
                    <p class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">
                        Les articles ou les dépenses ont changé depuis ce calcul : relancez-le avant de le valider.
                    </p>
                @endif
                @if ($selected->status === CalculationStatus::Superseded)
                    <p class="text-sm text-slate-700">
                        Version remplacée, conservée pour consultation.
                        @if ($selected->reopen_reason) Motif de la réouverture : {{ $selected->reopen_reason }} @endif
                    </p>
                @endif

                @if ($reopening)
                    <form wire:submit="reopen" class="rounded-md bg-white p-4 ring-1 ring-gray-200 space-y-3">
                        <p class="text-sm text-gray-700">
                            La version {{ $selected->version }} restera consultable. Le conteneur repassera « Réceptionné » pour corriger les données,
                            puis un nouveau calcul créera la version {{ $calculations->max('version') + 1 }}.
                        </p>
                        <x-input-label for="reason" value="Motif de la réouverture *" />
                        <textarea wire:model="reason" id="reason" rows="2" class="block w-full border-gray-300 rounded-md shadow-sm" placeholder="Ex. : facture de manutention reçue après validation"></textarea>
                        <x-input-error :messages="$errors->get('reason')" />
                        <div class="flex justify-end gap-2">
                            <x-secondary-button wire:click="$set('reopening', false)">Annuler</x-secondary-button>
                            <x-danger-button>Rouvrir</x-danger-button>
                        </div>
                    </form>
                @endif
            </div>

            {{-- Coûts de revient --}}
            <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <div class="px-6 py-4 border-b border-gray-100">
                    <h3 class="font-medium text-gray-900">Coût de revient par article</h3>
                    <p class="text-xs text-gray-500">Coût unitaire = coût total ÷ pièces vendables (reçues − endommagées), conservé avec 4 décimales.</p>
                </div>
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="px-3 py-3 font-medium">Article</th>
                            <th class="px-3 py-3 font-medium text-right">Achat</th>
                            <th class="px-3 py-3 font-medium text-right">Frais attribués</th>
                            <th class="px-3 py-3 font-medium text-right">Coût total</th>
                            <th class="px-3 py-3 font-medium text-right">Pièces vendables</th>
                            <th class="px-3 py-3 font-medium text-right">Coût unitaire</th>
                            <th class="px-3 py-3 font-medium text-right">Coût par carton</th>
                            @if ($view['previous'])<th class="px-3 py-3 font-medium text-right">vs v{{ $view['previous']->version }}</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($view['rows'] as $row)
                            <tr>
                                <td class="px-3 py-2">{{ $row['label'] }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ Format::xof($row['purchase']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ Format::xof($row['charges']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums font-medium">{{ Format::xof($row['total']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ Format::number($row['sellable']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                                    @if ($row['unit'])
                                        <span class="font-semibold">{{ Format::xof($row['unit']) }}</span>
                                        <div class="text-xs text-gray-500">{{ Format::number($row['unit'], 4) }}</div>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $row['carton'] ?? '—' }}</td>
                                @if ($view['previous'])
                                    <td class="px-3 py-2 text-right tabular-nums">
                                        @if ($row['delta'] !== null)
                                            <span @class(['text-red-700' => $row['delta']->isPositive(), 'text-green-700' => $row['delta']->isNegative()])>
                                                {{ $row['delta']->isPositive() ? '+' : '' }}{{ Format::percent($row['delta'], 2) }}
                                            </span>
                                        @else — @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-gray-50 font-medium">
                        <tr>
                            <td class="px-3 py-3">Total</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::xof($selected->total_purchase_xof) }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::xof($selected->total_charges_xof) }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::xof($selected->total_cost_xof) }}</td>
                            <td colspan="{{ $view['previous'] ? 4 : 3 }}"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            {{-- Répartition des charges --}}
            <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <div class="px-6 py-4 border-b border-gray-100">
                    <h3 class="font-medium text-gray-900">Répartition des charges</h3>
                    <p class="text-xs text-gray-500">Chaque dépense est répartie au franc près (méthode du plus fort reste). Survolez un montant pour voir sa part exacte.</p>
                </div>
                @if ($view['columns']->isEmpty())
                    <p class="px-6 py-4 text-sm text-gray-500">Aucune dépense incorporable.</p>
                @else
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-gray-600">
                            <tr>
                                <th class="px-3 py-3 text-left font-medium">Article</th>
                                @foreach ($view['columns'] as $col)
                                    <th class="px-3 py-3 text-right font-medium">
                                        {{ $col['label'] }}
                                        <div class="text-xs font-normal text-gray-500">{{ $col['method'] }}</div>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($view['rows'] as $row)
                                <tr>
                                    <td class="px-3 py-2">{{ $row['label'] }}</td>
                                    @foreach ($view['columns'] as $col)
                                        @php $cell = $col['cells'][$row['id']] ?? null; @endphp
                                        <td class="px-3 py-2 text-right tabular-nums" @if ($cell) title="Part exacte : {{ Format::number($cell->exact_share, 3) }} F" @endif>
                                            {{ $cell ? Format::xof($cell->amount_xof) : '—' }}
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-gray-50 font-medium">
                            <tr>
                                <td class="px-3 py-3">Réparti / montant</td>
                                @foreach ($view['columns'] as $col)
                                    @php $ok = $col['allocated']->isEqualTo($col['amount']); @endphp
                                    <td class="px-3 py-3 text-right tabular-nums {{ $ok ? 'text-green-700' : 'text-red-700' }}">
                                        {{ Format::xof($col['allocated']) }}
                                        <div class="text-xs font-normal">{{ $ok ? '= montant ✓' : 'montant : '.Format::xof($col['amount']) }}</div>
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    </table>
                @endif
                @if ($view['excluded']->isNotEmpty())
                    <p class="px-6 py-3 text-sm text-gray-600 border-t border-gray-100">
                        Non incorporées au coût :
                        {{ $view['excluded']->map(fn ($e) => $e['label'].' ('.Format::xof($e['amount_xof']).')')->implode(', ') }}.
                    </p>
                @endif
            </div>
        @endif
    </div>
</div>
