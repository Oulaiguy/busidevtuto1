<?php

use App\Models\PricingTier;
use App\Models\Product;
use App\Services\History\History;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Historique et comparaison (module 8) : deux conteneurs validés comparés article par
 * article (rapprochement par référence), et l'historique d'un article.
 */
new #[Layout('layouts.app')] class extends Component
{
    #[Url]
    public string $a = '';

    #[Url]
    public string $b = '';

    #[Url]
    public string $product = '';

    public function mount(History $history): void
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        $containers = $history->validatedContainers();
        if ($this->a === '' && $this->b === '' && $containers->count() >= 2) {
            $this->a = (string) $containers[$containers->count() - 2]->id;
            $this->b = (string) $containers->last()->id;
        }
    }

    public function with(History $history): array
    {
        $containers = $history->validatedContainers()->keyBy('id');
        $older = $containers->get((int) $this->a);
        $newer = $containers->get((int) $this->b);

        $comparison = $older && $newer && $older->id !== $newer->id
            ? $history->compare($older->validatedCalculation, $newer->validatedCalculation)
            : null;

        $product = $this->product !== '' ? Product::where('reference', $this->product)->first() : null;

        return [
            'containers' => $containers,
            'older' => $older,
            'newer' => $newer,
            'comparison' => $comparison,
            'products' => $history->products(),
            'productHistory' => $product ? $history->productHistory($product) : null,
            'retail' => PricingTier::orderByDesc('position')->first(),
        ];
    }
}; ?>

<x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Historique et comparaison</h2>
</x-slot>

<div class="py-8">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($containers->count() < 1)
            <div class="bg-white shadow-sm sm:rounded-lg p-6 text-gray-600">
                Aucun conteneur n'a encore de calcul validé : l'historique se remplit à chaque validation.
            </div>
        @endif

        {{-- Comparaison de deux conteneurs --}}
        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-6 py-4 border-b border-gray-100 space-y-3">
                <h3 class="font-medium text-gray-900">Comparer deux conteneurs</h3>
                <div class="flex flex-wrap items-end gap-4">
                    @foreach (['a' => 'Conteneur de référence (ancien)', 'b' => 'Conteneur comparé (récent)'] as $field => $label)
                        <div>
                            <x-input-label :for="$field" :value="$label" />
                            <select id="{{ $field }}" wire:model.live="{{ $field }}" class="mt-1 border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="">—</option>
                                @foreach ($containers as $c)
                                    <option value="{{ $c->id }}">{{ $c->internal_reference }}{{ $c->arrived_at ? ' · arrivé le '.$c->arrived_at->format('d/m/Y') : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
                <p class="text-xs text-gray-500">Seuls les conteneurs dont le calcul est validé sont comparés. Les articles sont rapprochés par leur référence.</p>
            </div>

            @if ($comparison)
                <div class="px-6 py-3 text-sm text-gray-700 flex flex-wrap gap-x-8 gap-y-1">
                    <span>{{ $older->internal_reference }} : v{{ $older->validatedCalculation->version }}, coût total {{ Format::xof($older->validatedCalculation->total_cost_xof) }}</span>
                    <span>{{ $newer->internal_reference }} : v{{ $newer->validatedCalculation->version }}, coût total {{ Format::xof($newer->validatedCalculation->total_cost_xof) }}</span>
                </div>
                @if ($comparison['rising'])
                    <div class="mx-6 mb-3 rounded-md bg-amber-50 px-4 py-2 text-sm text-amber-800">
                        Coût en hausse : {{ implode(', ', $comparison['rising']) }}.
                    </div>
                @endif
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-gray-600 text-xs uppercase">
                            <tr>
                                <th class="px-4 py-2 text-left">Article</th>
                                <th class="px-4 py-2 text-right">Prix d'achat</th>
                                <th class="px-4 py-2 text-right">Achat / pièce</th>
                                <th class="px-4 py-2 text-right">Douane / pièce</th>
                                <th class="px-4 py-2 text-right">Frais / pièce</th>
                                <th class="px-4 py-2 text-right">Coût unitaire</th>
                                <th class="px-4 py-2 text-right">Évolution</th>
                                @if ($retail)
                                    <th class="px-4 py-2 text-right">Marge {{ mb_strtolower($retail->name) }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($comparison['rows'] as $r)
                                @php
                                    $o = $r['old']; $n = $r['new'];
                                    $pair = fn ($x, $y) => [$x, $y];
                                @endphp
                                <tr data-ref="{{ $r['reference'] }}">
                                    <td class="px-4 py-2">
                                        <button type="button" wire:click="$set('product', '{{ $r['reference'] }}')" class="text-indigo-600 hover:text-indigo-800 text-left">{{ $r['reference'] }}</button>
                                        <div class="text-gray-500">{{ $r['name'] }}</div>
                                    </td>
                                    <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">
                                        <div class="text-gray-500">{{ Format::number($o['unit_price'], 2) }} {{ $o['currency'] }}</div>
                                        <div>{{ Format::number($n['unit_price'], 2) }} {{ $n['currency'] }}</div>
                                    </td>
                                    @foreach (['purchase' => 2, 'customs' => 2, 'charges' => 2, 'unit_cost' => 4] as $k => $d)
                                        <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">
                                            <div class="text-gray-500">{{ Format::xof($o[$k], $d) }}</div>
                                            <div @class(['text-red-700' => $n[$k]->isGreaterThan($o[$k]), 'text-green-700' => $n[$k]->isLessThan($o[$k])])>{{ Format::xof($n[$k], $d) }}</div>
                                        </td>
                                    @endforeach
                                    <td @class(['px-4 py-2 text-right tabular-nums font-medium', 'text-red-700' => $r['evolution']?->isPositive(), 'text-green-700' => $r['evolution']?->isNegative()])>
                                        {{ $r['evolution'] === null ? '—' : ($r['evolution']->isPositive() ? '+' : '').Format::percent($r['evolution'], 1) }}
                                    </td>
                                    @if ($retail)
                                        <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">
                                            <div class="text-gray-500">{{ isset($o['margins'][$retail->code]) ? Format::percent($o['margins'][$retail->code], 1) : '—' }}</div>
                                            <div>{{ isset($n['margins'][$retail->code]) ? Format::percent($n['margins'][$retail->code], 1) : '—' }}</div>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="8" class="px-4 py-4 text-gray-500">Aucun article commun à ces deux conteneurs.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @foreach ([0 => $older, 1 => $newer] as $i => $c)
                    @if ($comparison['only_in'][$i])
                        <p class="px-6 py-2 text-sm text-gray-600">Seulement dans {{ $c->internal_reference }} : {{ implode(', ', $comparison['only_in'][$i]) }}.</p>
                    @endif
                @endforeach
                <p class="px-6 py-3 text-xs text-gray-500">Ligne grise : conteneur de référence ; ligne noire : conteneur comparé. Marge = (prix − coût) ÷ coût, sur la grille enregistrée, sinon sur les marges actuelles.</p>
            @elseif ($older && $newer)
                <p class="px-6 py-4 text-sm text-gray-500">Choisissez deux conteneurs différents.</p>
            @endif
        </div>

        {{-- Historique d'un article --}}
        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-6 py-4 border-b border-gray-100 flex flex-wrap items-end gap-4">
                <div>
                    <h3 class="font-medium text-gray-900">Historique d'un article</h3>
                    <select id="product" wire:model.live="product" class="mt-2 border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="">Choisir un article…</option>
                        @foreach ($products as $p)
                            <option value="{{ $p->reference }}">{{ $p->reference }} — {{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            @if ($productHistory !== null)
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-gray-600 text-xs uppercase">
                            <tr>
                                <th class="px-4 py-2 text-left">Conteneur</th>
                                <th class="px-4 py-2 text-left">Arrivée</th>
                                <th class="px-4 py-2 text-right">Prix d'achat</th>
                                <th class="px-4 py-2 text-right">Douane / pièce</th>
                                <th class="px-4 py-2 text-right">Coût unitaire</th>
                                <th class="px-4 py-2 text-right">Évolution</th>
                                @if ($retail)
                                    <th class="px-4 py-2 text-right">Prix {{ mb_strtolower($retail->name) }}</th>
                                    <th class="px-4 py-2 text-right">Marge</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($productHistory as $h)
                                <tr>
                                    <td class="px-4 py-2"><a href="{{ route('containers.calculation', ['container' => $h['container'], 'version' => $h['calculation']->version]) }}" wire:navigate class="text-indigo-600 hover:text-indigo-800">{{ $h['container']->internal_reference }}</a> <span class="text-gray-400">v{{ $h['calculation']->version }}</span></td>
                                    <td class="px-4 py-2">{{ $h['container']->arrived_at?->format('d/m/Y') ?? '—' }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ Format::number($h['unit_price'], 2) }} {{ $h['currency'] }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ Format::xof($h['customs'], 2) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ Format::xof($h['unit_cost'], 4) }}</td>
                                    <td @class(['px-4 py-2 text-right tabular-nums', 'text-red-700' => $h['evolution']?->isPositive(), 'text-green-700' => $h['evolution']?->isNegative()])>
                                        {{ $h['evolution'] === null ? '—' : ($h['evolution']->isPositive() ? '+' : '').Format::percent($h['evolution'], 1) }}
                                    </td>
                                    @if ($retail)
                                        <td class="px-4 py-2 text-right tabular-nums">{{ isset($h['prices'][$retail->code]) ? Format::xof($h['prices'][$retail->code]) : '—' }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ isset($h['margins'][$retail->code]) ? Format::percent($h['margins'][$retail->code], 1) : '—' }}</td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="8" class="px-4 py-4 text-gray-500">Cet article ne figure dans aucun conteneur validé.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
