<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\CartonMode;
use App\Enums\Permission;
use App\Support\Format;

final class ReadContainer extends Tool
{
    use ContainerParam;

    public function name(): string
    {
        return 'lire_conteneur';
    }

    public function description(): string
    {
        return 'Fiche d\'un conteneur : fournisseur, devise et taux, statut, articles (quantités, prix d\'achat, cartons, poids, volume), dépenses et versions de calcul.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return $this->containerProperty();
    }

    public function run(array $input, ToolContext $context): array
    {
        $c = $context->container($this->string($input, 'conteneur'));
        $c->load(['supplier', 'items.product.category', 'items.cartons', 'expenses.category', 'calculations.validator']);

        return [
            'reference' => $c->internal_reference,
            'numero' => $c->number,
            'fournisseur' => $c->supplier?->name,
            'pays_origine' => $c->origin_country,
            'statut' => $c->status->label(),
            'modifiable' => $c->isEditable(),
            'devise' => $c->currency,
            'taux_change' => $c->currency === 'XOF' ? '1' : Format::rate($c->exchange_rate),
            'dates' => array_filter([
                'commande' => $c->ordered_at?->format('d/m/Y'),
                'arrivee' => $c->arrived_at?->format('d/m/Y'),
                'reception' => $c->received_at?->format('d/m/Y'),
            ]),
            'articles' => $c->items->map(fn ($i) => array_filter([
                'reference' => $i->product->reference,
                'designation' => $i->product->name,
                'categorie' => $i->product->category?->name,
                'prix_unitaire' => Format::number($i->unit_price, 2).' '.$c->currency,
                'achat_xof' => Format::xof($i->purchaseXof()),
                'quantite_commandee' => $i->quantity_ordered,
                'quantite_recue' => $i->quantity_received,
                'endommagees' => $i->quantity_damaged,
                'pieces_vendables' => $i->sellableQuantity(),
                'cartons' => $i->carton_mode === CartonMode::Uniform
                    ? ($i->uniform_carton_count ? "{$i->uniform_carton_count} cartons de {$i->uniform_pieces_per_carton}" : null)
                    : ($i->cartons->isNotEmpty() ? $i->cartons->count().' cartons variables ('.$i->cartons->pluck('pieces')->implode(', ').')' : null),
                'poids_total_kg' => $i->totalWeight() ? Format::number($i->totalWeight(), 2) : null,
                'volume_total_m3' => $i->totalVolume() ? Format::number($i->totalVolume(), 3) : null,
            ], fn ($v) => $v !== null))->all(),
            'depenses' => $c->expenses->map(fn ($e) => [
                'categorie' => $e->category->name,
                'libelle' => $e->label,
                'montant_xof' => Format::xof($e->amount_xof),
                'incorporable' => $e->is_incorporable,
                'methode' => $e->allocation_method->label(),
            ])->all(),
            'calculs' => $c->calculations->map(fn ($calc) => [
                'version' => $calc->version,
                'statut' => $calc->status->label(),
                'cout_total' => Format::xof($calc->total_cost_xof),
                'valide_par' => $calc->validator?->name,
            ])->all(),
            'ecrans' => [
                'fiche' => $context->url('containers.show', $c),
                'marchandises' => $context->url('containers.items', $c),
                'depenses' => $context->url('containers.expenses', $c),
            ],
        ];
    }
}
