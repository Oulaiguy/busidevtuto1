<?php

namespace App\Reports;

use App\Enums\CalculationStatus;
use App\Enums\CartonMode;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\CostCalculation;
use App\Models\ExpenseCategory;
use App\Services\Pricing\PriceGrid;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Les huit documents du module 9. Chaque rapport porte la version du calcul,
 * sa date et l'utilisateur qui l'a validé.
 */
final class ReportBuilder
{
    public const REPORTS = [
        'reception' => 'Fiche de réception du conteneur',
        'marchandises' => 'État détaillé des marchandises',
        'depenses' => 'État des dépenses',
        'repartition' => 'Rapport de répartition des charges',
        'cout-de-revient' => 'Rapport de coût de revient',
        'grille-tarifaire' => 'Grille tarifaire commerciale',
        'rentabilite' => 'Rapport de rentabilité',
        'bilan' => 'Bilan récapitulatif du conteneur',
    ];

    /** Rapports qui exigent un calcul (brouillon ou validé). */
    public const NEEDS_CALCULATION = ['repartition', 'cout-de-revient', 'grille-tarifaire', 'rentabilite'];

    /** Répartition des ventes du scénario personnalisé, comme à l'écran des prix. */
    private const DEFAULT_SHARES = [60, 30, 10];

    public function __construct(private readonly PriceGrid $grid) {}

    /**
     * Calcul de référence : la version demandée, sinon la version validée, sinon le brouillon.
     */
    public function calculation(Container $container, ?int $version = null): ?CostCalculation
    {
        if ($version !== null) {
            return $container->calculations()->where('version', $version)->first()
                ?? throw new NotFoundHttpException("Version {$version} introuvable.");
        }

        return $container->validatedCalculation
            ?? $container->calculations()->where('status', CalculationStatus::Draft)->first();
    }

    public function build(string $key, Container $container, ?int $version = null): Report
    {
        if (! isset(self::REPORTS[$key])) {
            throw new NotFoundHttpException('Rapport inconnu.');
        }

        $container->loadMissing(['supplier', 'items.product.category', 'items.cartons', 'items.container']);
        $calculation = $this->calculation($container, $version);
        $calculation?->loadMissing('validator');

        $notices = [];
        if ($calculation === null) {
            if (in_array($key, self::NEEDS_CALCULATION, true)) {
                $notices[] = 'Aucun calcul n\'a encore été lancé pour ce conteneur : ce rapport sera disponible après le calcul.';
            }
        } elseif ($calculation->status === CalculationStatus::Draft) {
            $notices[] = 'PROVISOIRE : calcul non validé (brouillon). Les montants peuvent encore changer.';
        } elseif ($calculation->status === CalculationStatus::Superseded) {
            $notices[] = 'Version remplacée : ce calcul a été rouvert'.($calculation->reopen_reason ? ' (motif : '.$calculation->reopen_reason.')' : '').'. Une version plus récente existe.';
        }

        [$tables, $extraNotices, $landscape] = match ($key) {
            'reception' => [$this->reception($container), [], false],
            'marchandises' => [$this->goods($container), [], true],
            'depenses' => [$this->expenses($container), [], true],
            'repartition' => $calculation ? [$this->allocation($calculation), [], true] : [[], [], false],
            'cout-de-revient' => $calculation ? [$this->landedCosts($calculation), [], true] : [[], [], false],
            'grille-tarifaire' => $calculation ? $this->priceGrid($calculation) : [[], [], false],
            'rentabilite' => $calculation ? $this->profitability($calculation) : [[], [], false],
            'bilan' => $this->summary($container, $calculation),
        };

        return new Report(
            key: $key,
            title: self::REPORTS[$key],
            container: $container,
            calculation: $calculation,
            meta: $this->meta($container, $calculation),
            tables: $tables,
            notices: [...$notices, ...$extraNotices],
            landscape: $landscape,
        );
    }

    /** En-tête commun : conteneur et version du calcul. */
    private function meta(Container $container, ?CostCalculation $calculation): array
    {
        $meta = [
            'Conteneur' => $container->internal_reference.($container->number ? ' · '.$container->number : ''),
            'Fournisseur' => $container->supplier?->name ?? '—',
            'Statut' => $container->status->label(),
            'Devise' => $container->currency.($container->currency !== 'XOF' ? ' (1 '.$container->currency.' = '.Format::rate($container->exchange_rate).' F)' : ''),
            'Arrivée' => $container->arrived_at?->format('d/m/Y') ?? '—',
        ];

        if ($calculation) {
            $meta['Calcul'] = 'Version '.$calculation->version.' · '.$calculation->status->label()
                .' · calculé le '.$calculation->created_at->format('d/m/Y à H:i');
            $meta['Validé par'] = $calculation->validated_at
                ? ($calculation->validator?->name ?? 'utilisateur supprimé').' le '.$calculation->validated_at->format('d/m/Y à H:i')
                : 'non validé';
        } else {
            $meta['Calcul'] = 'aucun calcul';
        }
        $meta['Édité le'] = now()->format('d/m/Y à H:i');

        return $meta;
    }

    /** @return Collection<int, ContainerItem> */
    private function items(Container $container): Collection
    {
        return $container->items->sortBy('position')->values();
    }

    // 1. Fiche de réception -------------------------------------------------

    private function reception(Container $container): array
    {
        $rows = [];
        $totals = array_fill(0, 6, 0);
        foreach ($this->items($container) as $item) {
            $cartons = $item->cartonCount();
            $gap = $item->quantity_received === null ? null : $item->quantity_received - $item->quantity_ordered;
            $cartonGap = $item->cartonDiscrepancy();
            $line = [
                $item->product->reference,
                $item->product->name,
                $item->quantity_ordered,
                $item->quantity_received,
                $item->quantity_damaged,
                $item->sellableQuantity(),
                $cartons,
                $item->piecesInCartons(),
                $this->observations($gap, $cartonGap),
            ];
            foreach ([2, 3, 4, 5, 6, 7] as $i => $col) {
                $totals[$i] += (int) $line[$col];
            }
            $rows[] = $line;
        }

        return [new Table(
            'Quantités reçues',
            [
                new Column('Référence'), new Column('Désignation'),
                new Column('Commandé', Column::QTY), new Column('Reçu', Column::QTY),
                new Column('Endommagé', Column::QTY), new Column('Vendable', Column::QTY),
                new Column('Cartons', Column::QTY), new Column('Pièces en cartons', Column::QTY),
                new Column('Observations'),
            ],
            $rows,
            ['Total', '', ...$totals, ''],
            'Réception le '.($container->received_at?->format('d/m/Y') ?? '…………').'. Signature du réceptionnaire : ……………………',
        )];
    }

    private function observations(?int $gap, int $cartonGap): string
    {
        $notes = [];
        if ($gap === null) {
            $notes[] = 'Réception non saisie';
        } elseif ($gap !== 0) {
            $notes[] = ($gap < 0 ? 'Manque ' : 'Excédent ').abs($gap).' pièce(s)';
        }
        if ($cartonGap !== 0) {
            $notes[] = 'Écart cartons : '.($cartonGap > 0 ? '+' : '').$cartonGap;
        }

        return implode(' · ', $notes);
    }

    // 2. État détaillé des marchandises ------------------------------------

    private function goods(Container $container): array
    {
        $rows = [];
        $total = BigDecimal::zero();
        $weight = BigDecimal::zero();
        $volume = BigDecimal::zero();
        foreach ($this->items($container) as $item) {
            $purchase = $item->purchaseXof();
            $total = $total->plus($purchase);
            $w = $item->totalWeight();
            $v = $item->totalVolume();
            $weight = $weight->plus($w ?? 0);
            $volume = $volume->plus($v ?? 0);
            $rows[] = [
                $item->product->reference,
                $item->product->name,
                $item->product->category?->name,
                $item->product->hs_code,
                $item->quantity_ordered,
                (string) $item->unit_price,
                (string) BigDecimal::of($item->unit_price)->multipliedBy($item->quantity_ordered),
                (string) $purchase,
                $w === null ? null : (string) $w,
                $v === null ? null : (string) $v,
                $item->carton_mode === CartonMode::Uniform
                    ? $item->uniform_carton_count.' × '.$item->uniform_pieces_per_carton
                    : $item->cartons->count().' cartons variables',
            ];
        }

        return [new Table(
            'Marchandises',
            [
                new Column('Référence'), new Column('Désignation'), new Column('Catégorie'), new Column('Code SH'),
                new Column('Quantité', Column::QTY),
                new Column('Prix unitaire ('.$container->currency.')', Column::MONEY),
                new Column('Total ('.$container->currency.')', Column::MONEY),
                new Column('Achat (F CFA)', Column::XOF),
                new Column('Poids (kg)', Column::DEC4), new Column('Volume (m³)', Column::DEC4),
                new Column('Cartons'),
            ],
            $rows,
            ['Total', '', '', '', collect($rows)->sum(4), '', (string) collect($rows)->reduce(fn ($c, $r) => $c->plus($r[6]), BigDecimal::zero()), (string) $total, (string) $weight, (string) $volume, ''],
        )];
    }

    // 3. État des dépenses ---------------------------------------------------

    private function expenses(Container $container): array
    {
        $expenses = $container->expenses()->with('category')->orderBy('incurred_at')->orderBy('id')->get();
        $columns = [
            new Column('Date'), new Column('Catégorie'), new Column('Libellé'), new Column('Bénéficiaire'),
            new Column('Facture'), new Column('Montant', Column::MONEY), new Column('Devise'), new Column('Taux', Column::RATE),
            new Column('Montant (F CFA)', Column::XOF), new Column('Répartition'),
        ];
        $line = fn ($e) => [
            $e->incurred_at?->format('d/m/Y'), $e->category->name, $e->label, $e->beneficiary, $e->invoice_reference,
            (string) $e->amount, $e->currency, (string) $e->exchange_rate, (string) $e->amount_xof,
            $e->is_incorporable ? $e->allocation_method?->label() : '—',
        ];
        $sum = fn ($list) => (string) $list->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero());

        [$in, $out] = $expenses->partition(fn ($e) => $e->is_incorporable);

        $byCategory = ExpenseCategory::orderBy('position')->get()->map(function ($cat) use ($expenses) {
            $list = $expenses->where('expense_category_id', $cat->id);

            return [$cat->name, $list->count(),
                (string) $list->where('is_incorporable', true)->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero()),
                (string) $list->where('is_incorporable', false)->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero()),
            ];
        })->all();

        return [
            new Table('Dépenses incorporées au coût de revient', $columns, $in->map($line)->values()->all(),
                ['Total incorporé', '', '', '', '', '', '', '', $sum($in), '']),
            new Table('Dépenses non incorporées (TVA déductible…)', $columns, $out->map($line)->values()->all(),
                ['Total non incorporé', '', '', '', '', '', '', '', $sum($out), ''],
                'Ces dépenses sont présentées pour information : elles n\'entrent pas dans le coût de revient.'),
            new Table('Récapitulatif par catégorie', [
                new Column('Catégorie'), new Column('Nombre', Column::INT),
                new Column('Incorporé (F CFA)', Column::XOF), new Column('Non incorporé (F CFA)', Column::XOF),
            ], $byCategory, ['Total', $expenses->count(), $sum($in), $sum($out)]),
        ];
    }

    // 4. Répartition des charges --------------------------------------------

    private function allocation(CostCalculation $calculation): array
    {
        $allocations = $calculation->allocations()->with(['expense.category', 'item.product'])->get();
        $expenses = $allocations->pluck('expense')->unique('id')->sortBy('id')->values();
        $items = $allocations->pluck('item')->unique('id')->sortBy('position')->values();

        $columns = [new Column('Référence'), new Column('Désignation')];
        foreach ($expenses as $e) {
            $columns[] = new Column($e->category->name.' — '.$e->label, Column::XOF);
        }
        $columns[] = new Column('Total frais', Column::XOF);

        $rows = [];
        foreach ($items as $item) {
            $line = [$item->product->reference, $item->product->name];
            $total = BigDecimal::zero();
            foreach ($expenses as $e) {
                $a = $allocations->first(fn ($x) => $x->expense_id === $e->id && $x->container_item_id === $item->id);
                $amount = BigDecimal::of($a->amount_xof ?? 0);
                $total = $total->plus($amount);
                $line[] = (string) $amount;
            }
            $line[] = (string) $total;
            $rows[] = $line;
        }

        $footer = ['Total', ''];
        foreach ($expenses as $e) {
            $footer[] = (string) $allocations->where('expense_id', $e->id)->reduce(fn ($c, $a) => $c->plus($a->amount_xof), BigDecimal::zero());
        }
        $footer[] = (string) $allocations->reduce(fn ($c, $a) => $c->plus($a->amount_xof), BigDecimal::zero());

        $methods = $expenses->map(fn ($e) => [
            $e->category->name.' — '.$e->label,
            $allocations->firstWhere('expense_id', $e->id)?->method?->label(),
            (string) $e->amount_xof,
        ])->all();

        return [
            new Table('Répartition par article (F CFA, arrondi au franc par la méthode du plus fort reste)', $columns, $rows, $footer),
            new Table('Méthode retenue par dépense', [
                new Column('Dépense'), new Column('Méthode'), new Column('Montant (F CFA)', Column::XOF),
            ], $methods),
        ];
    }

    // 5. Coût de revient -----------------------------------------------------

    private function landedCosts(CostCalculation $calculation): array
    {
        $landed = $calculation->landedCosts()->with('item.product', 'item.cartons')->get()->sortBy('item.position');
        $rows = [];
        foreach ($landed as $l) {
            $item = $l->item;
            $unit = BigDecimal::of($l->unit_cost);
            $rows[] = [
                $item->product->reference,
                $item->product->name,
                (string) $l->purchase_xof,
                (string) $l->charges_xof,
                (string) $l->total_cost_xof,
                $l->sellable_quantity,
                (string) $unit,
                $this->cartonCost($item, $unit),
            ];
        }

        return [new Table(
            'Coût de revient par article',
            [
                new Column('Référence'), new Column('Désignation'),
                new Column('Achat (F CFA)', Column::XOF), new Column('Frais (F CFA)', Column::XOF),
                new Column('Coût total (F CFA)', Column::XOF), new Column('Pièces vendables', Column::QTY),
                new Column('Coût unitaire (F CFA)', Column::DEC4), new Column('Coût par carton'),
            ],
            array_values($rows),
            ['Total', '', (string) $calculation->total_purchase_xof, (string) $calculation->total_charges_xof,
                (string) $calculation->total_cost_xof, collect($rows)->sum(5), '', ''],
            'Coût unitaire = coût total ÷ pièces vendables (reçues − endommagées), conservé à 4 décimales.',
        )];
    }

    private function cartonCost(ContainerItem $item, BigDecimal $unit): string
    {
        if ($item->carton_mode === CartonMode::Uniform && $item->uniform_pieces_per_carton) {
            return Format::xof($unit->multipliedBy($item->uniform_pieces_per_carton)->toScale(0, RoundingMode::HalfUp));
        }
        $pieces = $item->cartons->pluck('pieces')->unique()->sort()->values();
        if ($pieces->isEmpty()) {
            return '';
        }
        $min = Format::xof($unit->multipliedBy($pieces->first())->toScale(0, RoundingMode::HalfUp));
        $max = Format::xof($unit->multipliedBy($pieces->last())->toScale(0, RoundingMode::HalfUp));

        return $min === $max ? $min : $min.' à '.$max;
    }

    // 6. Grille tarifaire ----------------------------------------------------

    private function priceGrid(CostCalculation $calculation): array
    {
        $tiers = $this->grid->tiers();
        $rounding = $this->grid->rounding();
        $rows = $this->grid->build($calculation, $tiers, $rounding);

        $columns = [new Column('Référence'), new Column('Désignation'), new Column('Coût unitaire', Column::DEC4)];
        foreach ($tiers as $tier) {
            $columns[] = new Column('Marge '.$tier->name, Column::PERCENT);
            $columns[] = new Column('Prix '.$tier->name, Column::XOF);
            if ($tier->threshold_unit === 'carton') {
                $columns[] = new Column('Prix carton '.$tier->name, Column::XOF);
            }
        }

        $lines = [];
        foreach ($rows as $row) {
            $line = [$row['reference'], $row['label'], (string) $row['cost']];
            foreach ($tiers as $tier) {
                $cell = $row['cells'][$tier->id];
                $line[] = (string) $cell['margin'];
                $line[] = (string) $cell['price'];
                if ($tier->threshold_unit === 'carton') {
                    $line[] = $cell['carton_price'] === null ? null : (string) $cell['carton_price'];
                }
            }
            $lines[] = $line;
        }

        $notices = [];
        $tierText = $tiers->map(fn ($t) => $t->name.' : à partir de '.$t->min_quantity.' '.($t->threshold_unit === 'carton' ? 'carton(s)' : 'pièce(s)'))->implode(' · ');
        $roundText = $rounding['step']
            ? 'Prix arrondis à '.$rounding['step'].' F '.($rounding['upward'] ? 'supérieurs' : 'les plus proches').'.'
            : 'Prix non arrondis.';
        $saved = $this->grid->savedState($calculation, $rows);
        if ($saved === null) {
            $notices[] = 'Grille non enregistrée : prix calculés avec les marges et l\'arrondi actuels.';
        } elseif ($saved['changed']) {
            $notices[] = 'Les marges ou l\'arrondi ont changé depuis l\'enregistrement de la grille du '.$saved['at']->format('d/m/Y').' : ce document montre les prix actuels.';
        }
        if ($this->grid->belowCost($rows)) {
            $notices[] = 'Attention : certains prix sont inférieurs au coût de revient.';
        }

        return [[new Table('Prix de vente par niveau de clientèle', $columns, $lines, null, $tierText.'. '.$roundText)], $notices, true];
    }

    // 7. Rentabilité -----------------------------------------------------------

    private function profitability(CostCalculation $calculation): array
    {
        $tiers = $this->grid->tiers();
        $rows = $this->grid->build($calculation, $tiers);

        $scenarios = [];
        foreach ($tiers as $tier) {
            $scenarios[] = ['Tout en '.mb_strtolower($tier->name), $this->grid->scenario($rows, [$tier->id => '1'], $calculation->total_cost_xof)];
        }
        $custom = [];
        $labels = [];
        foreach ($tiers->values() as $i => $tier) {
            $pct = self::DEFAULT_SHARES[$i] ?? 0;
            $custom[$tier->id] = BigDecimal::of($pct)->dividedBy(100, 4);
            $labels[] = $pct.' % '.mb_strtolower($tier->name);
        }
        $scenarios[] = ['Répartition '.implode(', ', $labels), $this->grid->scenario($rows, $custom, $calculation->total_cost_xof)];

        $scenarioRows = array_map(fn ($s) => [
            $s[0], (string) $s[1]['revenue'], (string) $s[1]['cost'], (string) $s[1]['profit'],
            $s[1]['margin_rate'] === null ? null : (string) $s[1]['margin_rate'],
            $s[1]['margin_on_cost'] === null ? null : (string) $s[1]['margin_on_cost'],
        ], $scenarios);

        $columns = [new Column('Référence'), new Column('Désignation'), new Column('Pièces vendables', Column::QTY)];
        foreach ($tiers as $tier) {
            $columns[] = new Column('Bénéfice '.$tier->name, Column::XOF);
        }
        $columns[] = new Column('Bénéfice répartition', Column::XOF);

        $articleRows = [];
        foreach ($rows as $row) {
            $line = [$row['reference'], $row['label'], $row['sellable']];
            foreach ($tiers as $tier) {
                $line[] = (string) $row['cells'][$tier->id]['profit']->toScale(0, RoundingMode::HalfUp);
            }
            $mixed = collect($custom)->reduce(fn ($c, $share, $tierId) => $c->plus($row['cells'][$tierId]['profit']->multipliedBy($share)), BigDecimal::zero());
            $line[] = (string) $mixed->toScale(0, RoundingMode::HalfUp);
            $articleRows[] = $line;
        }
        usort($articleRows, fn ($a, $b) => BigDecimal::of(end($b))->compareTo(end($a)));

        return [[
            new Table('Scénarios de vente', [
                new Column('Scénario'), new Column('Chiffre d\'affaires', Column::XOF), new Column('Coût total', Column::XOF),
                new Column('Bénéfice brut', Column::XOF), new Column('Taux de marge', Column::PERCENT), new Column('Marge sur coût', Column::PERCENT),
            ], $scenarioRows, null, 'Le coût total comprend les pièces endommagées. Taux de marge = bénéfice ÷ chiffre d\'affaires.'),
            new Table('Bénéfice par article (du plus rentable au moins rentable)', $columns, $articleRows),
        ], ['Bénéfice prévisionnel : il suppose que toute la marchandise est vendue aux prix de la grille. Ce n\'est pas un bénéfice réel.'], true];
    }

    // 8. Bilan récapitulatif ---------------------------------------------------

    private function summary(Container $container, ?CostCalculation $calculation): array
    {
        $items = $this->items($container);
        $expenses = $container->expenses()->with('category')->get();
        $sum = fn ($list) => (string) $list->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero());

        $general = [
            ['Articles', (string) $items->count()],
            ['Pièces commandées', Format::number($items->sum('quantity_ordered'))],
            ['Pièces reçues', $items->contains(fn ($i) => $i->quantity_received === null) ? 'réception incomplète' : Format::number($items->sum('quantity_received'))],
            ['Pièces endommagées', Format::number($items->sum('quantity_damaged'))],
            ['Pièces vendables', Format::number($items->sum(fn ($i) => $i->sellableQuantity()))],
            ['Cartons', Format::number($items->sum(fn ($i) => $i->cartonCount()))],
            ['Date de commande', $container->ordered_at?->format('d/m/Y') ?? '—'],
            ['Date d\'arrivée', $container->arrived_at?->format('d/m/Y') ?? '—'],
            ['Date de réception', $container->received_at?->format('d/m/Y') ?? '—'],
        ];

        $byCategory = ExpenseCategory::orderBy('position')->get()
            ->map(fn ($cat) => [$cat->name, $sum($expenses->where('expense_category_id', $cat->id)->where('is_incorporable', true))])
            ->filter(fn ($r) => ! BigDecimal::of($r[1])->isZero())->values()->all();

        $tables = [
            new Table('Conteneur', [new Column('Élément'), new Column('Valeur')], $general),
            new Table('Frais incorporés par catégorie', [new Column('Catégorie'), new Column('Montant (F CFA)', Column::XOF)], $byCategory,
                ['Total frais incorporés', $sum($expenses->where('is_incorporable', true))],
                'Dépenses non incorporées (pour information) : '.Format::xof($sum($expenses->where('is_incorporable', false))).'.'),
        ];

        $notices = [];
        if ($calculation) {
            $tables[] = new Table('Coût de revient', [new Column('Élément'), new Column('Montant (F CFA)', Column::XOF)], [
                ['Total des achats', (string) $calculation->total_purchase_xof],
                ['Total des frais incorporés', (string) $calculation->total_charges_xof],
                ['Coût total de revient', (string) $calculation->total_cost_xof],
            ], null, 'Frais / achats : '.(BigDecimal::of($calculation->total_purchase_xof)->isZero() ? '—'
                : Format::percent(BigDecimal::of($calculation->total_charges_xof)->dividedBy($calculation->total_purchase_xof, 4, RoundingMode::HalfUp), 1)).'.');

            [$profit] = $this->profitability($calculation);
            $tables[] = $profit[0];
            $notices[] = 'Bénéfice prévisionnel : il suppose que toute la marchandise est vendue aux prix de la grille. Ce n\'est pas un bénéfice réel.';
        } else {
            $notices[] = 'Aucun calcul : le coût de revient et la rentabilité ne sont pas encore disponibles.';
        }

        return [$tables, $notices, false];
    }
}
