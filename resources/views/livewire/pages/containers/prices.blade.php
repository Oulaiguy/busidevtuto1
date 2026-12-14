<?php

use App\Enums\CalculationStatus;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\CostCalculation;
use App\Models\PricingTier;
use App\Services\Pricing\PriceGrid;
use App\Services\Pricing\PricingService;
use App\Support\Format;
use App\Support\Numbers;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Prix de vente (module 6) et rentabilité prévisionnelle (module 7) d'un conteneur.
 * La grille s'appuie sur le calcul validé ; à défaut, sur le brouillon, à titre d'estimation.
 */
new #[Layout('layouts.app')] class extends Component
{
    public Container $container;

    /** Marge en cours de modification : "itemId-tierId" ; null sinon. */
    public ?string $editing = null;
    public string $marginInput = '';

    /** Répartition personnalisée des ventes, en % par niveau. */
    public array $shares = [];

    public bool $confirmBelowCost = false;

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        $this->container = $container;

        $defaults = [60, 30, 10];
        foreach (PricingTier::orderBy('position')->pluck('id')->values() as $i => $id) {
            $this->shares[$id] = (string) ($defaults[$i] ?? 0);
        }
    }

    private function calculation(): ?CostCalculation
    {
        return $this->container->validatedCalculation
            ?? $this->container->calculations()->where('status', CalculationStatus::Draft)->first();
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()->can(Permission::ManagePricing->value), 403);
    }

    public function editMargin(int $itemId, int $tierId, PriceGrid $grid): void
    {
        $this->authorizeManage();
        $item = $this->container->items()->with('product')->findOrFail($itemId);
        [$margin] = $grid->marginFor(PricingTier::with('rules')->findOrFail($tierId), $item->product);

        $this->resetErrorBag();
        $this->editing = "$itemId-$tierId";
        $this->marginInput = Format::number(BigDecimal::of($margin)->multipliedBy(100), 2);
    }

    /** Fixe la marge propre de l'article pour ce niveau (vaut pour tous ses conteneurs). */
    public function saveMargin(PricingService $service, bool $reset = false): void
    {
        $this->authorizeManage();
        [$itemId, $tierId] = array_map('intval', explode('-', (string) $this->editing));
        $item = $this->container->items()->findOrFail($itemId);

        $margin = $reset ? null : Numbers::percentToFraction($this->marginInput);
        if (! $reset && ! is_string($margin)) {
            $this->addError('marginInput', 'Marge illisible.');

            return;
        }

        try {
            $service->setRule(PricingTier::findOrFail($tierId), $item->product_id, null, $margin);
        } catch (ValidationException $e) {
            $this->addError('marginInput', $e->errors()['margin'][0] ?? 'Marge refusée.');

            return;
        }

        $this->editing = null;
    }

    public function saveGrid(PricingService $service): void
    {
        $this->authorizeManage();
        $calculation = $this->calculation();
        abort_if($calculation === null, 404);

        try {
            $count = $service->saveGrid($calculation, auth()->user(), $this->confirmBelowCost);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($key, $messages[0]);
            }

            return;
        }

        $this->confirmBelowCost = false;
        session()->flash('status', "Grille tarifaire enregistrée pour {$count} article(s).");
    }

    public function with(PriceGrid $grid): array
    {
        $calculation = $this->calculation();
        if (! $calculation) {
            return ['calculation' => null];
        }

        $tiers = $grid->tiers();
        $rows = $grid->build($calculation, $tiers);

        // Scénarios : tout à un niveau, puis la répartition personnalisée.
        $scenarios = [];
        foreach ($tiers as $tier) {
            $scenarios[] = ['label' => 'Tout en '.mb_strtolower($tier->name), ...$grid->scenario($rows, [$tier->id => '1'], $calculation->total_cost_xof)];
        }

        $custom = [];
        $sharesTotal = BigDecimal::zero();
        foreach ($tiers as $tier) {
            $pct = Numbers::normalize($this->shares[$tier->id] ?? '0') ?? '0';
            $pct = is_numeric($pct) && $pct >= 0 ? $pct : '0';
            $sharesTotal = $sharesTotal->plus($pct);
            $custom[$tier->id] = BigDecimal::of($pct)->dividedBy(100, 6);
        }
        $customValid = $sharesTotal->isEqualTo(100);
        if ($customValid) {
            $scenarios[] = [
                'label' => 'Répartition personnalisée ('.$tiers->map(fn ($t) => Format::number($custom[$t->id]->multipliedBy(100)).' % '.mb_strtolower($t->name))->implode(', ').')',
                'custom' => true,
                ...$grid->scenario($rows, $custom, $calculation->total_cost_xof),
            ];

            // Bénéfice prévisionnel par article dans ce scénario.
            foreach ($rows as &$row) {
                $row['scenario_profit'] = collect($custom)->reduce(fn ($c, $share, $tierId) => $c->plus($row['cells'][$tierId]['profit']->multipliedBy($share)), BigDecimal::zero());
            }
            unset($row);
        }

        // Grille enregistrée : est-elle à jour ?
        $saved = $calculation->sellingPrices()->get();
        $savedState = null;
        if ($saved->isNotEmpty()) {
            $changed = false;
            foreach ($rows as $row) {
                foreach ($row['cells'] as $tierId => $cell) {
                    $s = $saved->first(fn ($p) => $p->container_item_id === $row['item_id'] && $p->pricing_tier_id === $tierId);
                    if (! $s || ! BigDecimal::of($s->rounded_price ?? $s->theoretical_price)->isEqualTo($cell['price'])) {
                        $changed = true;
                    }
                }
            }
            $savedState = ['at' => $saved->max('updated_at'), 'changed' => $changed];
        }

        return [
            'calculation' => $calculation,
            'tiers' => $tiers,
            'rows' => $rows,
            'rounding' => $grid->rounding(),
            'scenarios' => $scenarios,
            'sharesTotal' => $sharesTotal,
            'customValid' => $customValid,
            'below' => $grid->belowCost($rows),
            'savedState' => $savedState,
            'canManage' => auth()->user()->can(Permission::ManagePricing->value),
        ];
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-gray-500 hover:text-gray-700">← {{ $container->internal_reference }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Prix de vente et rentabilité</h2>
        <x-status-badge :status="$container->status" />
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif

        @if (! $calculation)
            <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm text-gray-600">
                Aucun coût de revient n'a encore été calculé pour ce conteneur.
                <a href="{{ route('containers.calculation', $container) }}" wire:navigate class="text-indigo-600 hover:text-indigo-800">Aller au calcul →</a>
            </div>
        @else
            <div class="rounded-md bg-slate-100 px-4 py-3 text-sm text-slate-700">
                Calcul de référence : <span class="font-medium">version {{ $calculation->version }} ({{ mb_strtolower($calculation->status->label()) }})</span>.
                @if ($calculation->status === CalculationStatus::Draft)
                    <span class="text-amber-800">Le calcul n'est pas validé : ces prix sont une estimation et la grille ne peut pas être enregistrée.</span>
                @endif
                Les bénéfices affichés sont <strong>prévisionnels</strong> : ce ne sont pas des bénéfices réels.
            </div>

            {{-- Grille tarifaire --}}
            <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <div class="px-6 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h3 class="font-medium text-gray-900">Grille tarifaire</h3>
                        <p class="text-xs text-gray-500">
                            Prix de vente = coût unitaire × (1 + marge).
                            {{ $rounding['step'] ? 'Arrondi à '.$rounding['step'].' F '.($rounding['upward'] ? 'supérieurs' : 'près').' ; le prix théorique est indiqué dessous.' : 'Sans arrondi.' }}
                            @if ($canManage) Cliquez une marge pour la modifier pour cet article. @endif
                        </p>
                    </div>
                    <a href="{{ route('pricing.index') }}" wire:navigate class="text-sm text-indigo-600 hover:text-indigo-800">Niveaux, marges et arrondi →</a>
                </div>
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-gray-600">
                        <tr>
                            <th class="px-3 py-3 text-left font-medium">Article</th>
                            <th class="px-3 py-3 text-right font-medium">Coût unitaire</th>
                            @foreach ($tiers as $tier)
                                <th class="px-3 py-3 text-right font-medium">
                                    {{ $tier->name }}
                                    <div class="text-xs font-normal text-gray-500">
                                        {{ $tier->threshold_unit === 'carton' ? ($tier->max_quantity ? "de {$tier->min_quantity} à {$tier->max_quantity} cartons" : "à partir de {$tier->min_quantity} cartons") : 'à la pièce' }}
                                    </div>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($rows as $row)
                            <tr wire:key="row-{{ $row['item_id'] }}">
                                <td class="px-3 py-3 align-top">
                                    <div class="font-medium text-gray-900">{{ $row['label'] }}</div>
                                    <div class="text-xs text-gray-500">{{ $row['reference'] }} · {{ Format::number($row['sellable']) }} pièces vendables</div>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums align-top whitespace-nowrap">
                                    <div class="font-medium">{{ Format::number($row['cost'], 4) }} F</div>
                                    <div class="text-xs text-gray-500">achat {{ Format::number($row['purchase_unit'], 2) }}</div>
                                    <div class="text-xs text-gray-500">frais {{ Format::number($row['charges_unit'], 2) }}</div>
                                </td>
                                @foreach ($tiers as $tier)
                                    @php $cell = $row['cells'][$tier->id]; $key = $row['item_id'].'-'.$tier->id; @endphp
                                    <td @class(['px-3 py-3 text-right tabular-nums align-top whitespace-nowrap', 'bg-red-50' => $cell['below_cost']])>
                                        <div @class(['text-base font-semibold', 'text-red-700' => $cell['below_cost'], 'text-gray-900' => ! $cell['below_cost']])>
                                            {{ Format::xof($cell['price'], $cell['rounded'] ? 0 : 2) }}
                                        </div>
                                        @if ($cell['rounded'])
                                            <div class="text-xs text-gray-500">théorique {{ Format::number($cell['theoretical'], 2) }}</div>
                                        @endif
                                        @if ($cell['carton_price'])
                                            <div class="text-xs text-gray-500">carton de {{ $row['pieces_per_carton'] }} : {{ Format::xof($cell['carton_price']) }}</div>
                                        @endif
                                        <div @class(['text-xs', 'text-red-700 font-medium' => $cell['below_cost'], 'text-green-700' => ! $cell['below_cost']])>
                                            {{ $cell['below_cost'] ? 'sous le coût : ' : 'marge ' }}{{ Format::number($cell['unit_margin'], 2) }} F
                                        </div>

                                        @if ($editing === $key)
                                            <form wire:submit="saveMargin" class="mt-2 flex items-center justify-end gap-1">
                                                <x-text-input wire:model="marginInput" class="w-20 text-right text-sm py-1" aria-label="Marge en %" autofocus />
                                                <span class="text-gray-500">%</span>
                                                <button class="rounded bg-indigo-600 px-2 py-1 text-xs text-white">OK</button>
                                                <button type="button" wire:click="$set('editing', null)" class="text-xs text-gray-500">✕</button>
                                            </form>
                                            @if ($cell['source'] === 'product')
                                                <button type="button" wire:click="saveMargin(true)" class="mt-1 text-xs text-gray-500 underline">revenir à la marge {{ $row['category'] ? 'de la catégorie / du niveau' : 'du niveau' }}</button>
                                            @endif
                                            <x-input-error :messages="$errors->get('marginInput')" />
                                        @else
                                            <button type="button" @if ($canManage) wire:click="editMargin({{ $row['item_id'] }}, {{ $tier->id }})" @else disabled @endif
                                                class="text-xs text-gray-600 {{ $canManage ? 'hover:text-indigo-700 underline decoration-dotted' : '' }}"
                                                title="Marge sur coût · taux de marque {{ $cell['markup'] ? Format::percent($cell['markup'], 1) : '—' }}">
                                                {{ Format::percent($cell['margin'], 2) }}
                                                <span class="text-gray-400">{{ ['product' => '(article)', 'category' => '(catégorie)', 'tier' => ''][$cell['source']] }}</span>
                                            </button>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @if ($canManage && $calculation->status === CalculationStatus::Validated)
                    <div class="px-6 py-4 border-t border-gray-100 space-y-3">
                        @if ($savedState)
                            <p @class(['text-sm', 'text-amber-800' => $savedState['changed'], 'text-gray-600' => ! $savedState['changed']])>
                                Grille enregistrée le {{ $savedState['at']->format('d/m/Y à H:i') }}.
                                {{ $savedState['changed'] ? 'Les marges ou l\'arrondi ont changé depuis : enregistrez à nouveau pour mettre à jour la grille.' : 'Elle correspond aux prix affichés.' }}
                            </p>
                        @endif
                        @if ($below && $savedState && ! $savedState['changed'])
                            <p class="text-sm text-red-700">{{ count($below) }} prix sous le coût de revient, enregistré(s) avec confirmation.</p>
                        @elseif ($below)
                            <div class="rounded-md bg-red-50 p-3 text-sm text-red-800">
                                <p class="font-medium">{{ count($below) }} prix inférieur(s) au coût de revient :</p>
                                <p>{{ collect($below)->map(fn ($b) => $b['label'].' ('.$tiers->firstWhere('id', $b['tier_id'])->name.')')->implode(', ') }}.</p>
                                <label class="mt-2 flex items-center gap-2">
                                    <input type="checkbox" wire:model="confirmBelowCost" class="rounded border-red-300">
                                    Je confirme vendre ces articles sous leur coût de revient.
                                </label>
                                <x-input-error :messages="$errors->get('confirm_below_cost')" />
                            </div>
                        @endif
                        <x-input-error :messages="$errors->get('grid')" />
                        <div class="flex justify-end">
                            <x-primary-button type="button" wire:click="saveGrid">Enregistrer la grille tarifaire</x-primary-button>
                        </div>
                    </div>
                @endif
            </div>

            {{-- Rentabilité --}}
            <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <div class="px-6 py-4 border-b border-gray-100">
                    <h3 class="font-medium text-gray-900">Rentabilité prévisionnelle</h3>
                    <p class="text-xs text-gray-500">Si toutes les pièces vendables sont vendues aux prix de la grille. Un bénéfice prévisionnel n'est pas un bénéfice réel.</p>
                </div>

                <form wire:submit="$refresh" class="px-6 py-4 flex flex-wrap items-end gap-4 border-b border-gray-100">
                    <span class="text-sm text-gray-700 pb-2">Répartition personnalisée des ventes :</span>
                    @foreach ($tiers as $tier)
                        <div>
                            <x-input-label :for="'share-'.$tier->id" :value="$tier->name" />
                            <div class="flex items-center gap-1">
                                <x-text-input wire:model="shares.{{ $tier->id }}" :id="'share-'.$tier->id" class="w-20 text-right" />
                                <span class="text-gray-500">%</span>
                            </div>
                        </div>
                    @endforeach
                    <x-secondary-button type="submit">Calculer</x-secondary-button>
                    @unless ($customValid)
                        <p class="text-sm text-red-700 pb-2">Le total fait {{ Format::number($sharesTotal, 2) }} % : il doit faire 100 %.</p>
                    @endunless
                </form>

                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-gray-600">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium">Scénario</th>
                            <th class="px-4 py-3 text-right font-medium">Chiffre d'affaires prévisionnel</th>
                            <th class="px-4 py-3 text-right font-medium">Coût total du conteneur</th>
                            <th class="px-4 py-3 text-right font-medium">Bénéfice brut prévisionnel</th>
                            <th class="px-4 py-3 text-right font-medium">Taux de marge</th>
                            <th class="px-4 py-3 text-right font-medium">Marge sur coût</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($scenarios as $s)
                            <tr @class(['bg-indigo-50/50 font-medium' => $s['custom'] ?? false])>
                                <td class="px-4 py-2">{{ $s['label'] }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ Format::xof($s['revenue']) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ Format::xof($s['cost']) }}</td>
                                <td @class(['px-4 py-2 text-right tabular-nums', 'text-red-700' => $s['profit']->isNegative(), 'text-green-700' => $s['profit']->isPositive()])>{{ Format::xof($s['profit']) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ $s['margin_rate'] ? Format::percent($s['margin_rate'], 1) : '—' }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ $s['margin_on_cost'] ? Format::percent($s['margin_on_cost'], 1) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @if ($customValid)
                    <div class="px-6 py-4 border-t border-gray-100">
                        <h4 class="text-sm font-medium text-gray-900 mb-2">Bénéfice prévisionnel par article (répartition personnalisée)</h4>
                        <table class="min-w-full text-sm">
                            <tbody class="divide-y divide-gray-100">
                                @foreach (collect($rows)->sortByDesc(fn ($r) => $r['scenario_profit']->toFloat()) as $row)
                                    <tr>
                                        <td class="py-1.5">{{ $row['label'] }}</td>
                                        <td @class(['py-1.5 text-right tabular-nums', 'text-red-700' => $row['scenario_profit']->isNegative()])>{{ Format::xof($row['scenario_profit']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    </div>
</div>
