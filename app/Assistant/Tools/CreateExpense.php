<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\AllocationMethod;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Containers\ContainerRules;
use App\Services\Expenses\ExpenseRules;
use App\Services\Expenses\ExpenseService;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Storage;

final class CreateExpense extends Tool
{
    use ContainerParam;
    use ItemInput;
    use ValidatesInput;

    public function __construct(private readonly ExpenseService $expenses) {}

    public function name(): string
    {
        return 'creer_depense';
    }

    public function description(): string
    {
        return 'Propose l\'enregistrement d\'une dépense d\'un conteneur (fret, douane, transit…). Le montant en F CFA est calculé par l\'application (montant × taux, arrondi au franc). Sans méthode indiquée, la méthode conseillée de la catégorie s\'applique. Le prix d\'achat des marchandises n\'est jamais une dépense. Rien n\'est enregistré avant confirmation.';
    }

    public function permission(): ?Permission
    {
        return Permission::ManageExpenses;
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            ...$this->containerProperty(),
            'categorie' => ['type' => 'string', 'enum' => ExpenseCategory::orderBy('position')->pluck('code')->all(), 'description' => 'Code de la catégorie ('.ExpenseCategory::orderBy('position')->get()->map(fn ($c) => "{$c->code} = {$c->name}")->implode(', ').').'],
            'libelle' => ['type' => 'string'],
            'montant' => ['type' => 'number', 'description' => 'Montant dans la devise d\'origine.'],
            'devise' => ['type' => 'string', 'enum' => ContainerRules::currencies()],
            'taux_change' => ['type' => 'number', 'description' => 'Obligatoire hors XOF : valeur d\'une unité en F CFA.'],
            'date_taux' => ['type' => 'string', 'description' => 'AAAA-MM-JJ, obligatoire hors XOF.'],
            'date' => ['type' => 'string', 'description' => 'Date de la dépense, AAAA-MM-JJ.'],
            'beneficiaire' => ['type' => 'string'],
            'facture' => ['type' => 'string', 'description' => 'Référence de la facture.'],
            'incorporable' => ['type' => 'boolean', 'description' => 'Faux pour une taxe récupérable (TVA déductible) : exclue du coût de revient.'],
            'methode' => ['type' => 'string', 'enum' => array_map(fn ($m) => $m->value, AllocationMethod::cases())],
            'imputation' => ['type' => 'object', 'additionalProperties' => ['type' => ['number', 'null']], 'description' => 'Méthode direct : référence article → montant (null si un seul article reçoit tout).'],
            'pourcentages' => ['type' => 'object', 'additionalProperties' => ['type' => 'number'], 'description' => 'Méthode manual : référence article → %, total 100.'],
            'ponderations' => ['type' => 'object', 'additionalProperties' => ['type' => 'number'], 'description' => 'Méthode combined : base (purchase_value, piece_count, weight, volume, carton_count) → %, total 100.'],
            'justificatif' => ['type' => 'integer', 'description' => 'Numéro du fichier joint à la conversation (facture) à rattacher.'],
        ];
    }

    protected function required(): array
    {
        return ['categorie', 'montant', 'devise'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $container = $context->container($this->string($input, 'conteneur'));
        $this->allow($context->user, 'manageExpenses', $container, "Les dépenses de {$container->internal_reference} ne sont pas modifiables par cet utilisateur (droits ou statut « {$container->status->label()} »).");

        $category = ExpenseCategory::where('code', $this->string($input, 'categorie'))->first()
            ?? throw new ToolError('Catégorie inconnue.');
        $method = AllocationMethod::tryFrom((string) ($input['methode'] ?? '')) ?? $category->default_method;
        $currency = strtoupper((string) $this->string($input, 'devise'));
        $rate = $currency === 'XOF' ? null : $this->number($input['taux_change'] ?? null);

        $data = $this->check([
            'expense_category_id' => $category->id,
            'label' => $this->string($input, 'libelle') ?? $category->description ?? $category->name,
            'amount' => $this->number($input['montant'] ?? null),
            'currency' => $currency,
            'exchange_rate' => $rate,
            'exchange_rate_date' => $currency === 'XOF' ? null : $this->string($input, 'date_taux'),
            'incurred_at' => $this->string($input, 'date'),
            'beneficiary' => $this->string($input, 'beneficiaire'),
            'invoice_reference' => $this->string($input, 'facture'),
            'is_incorporable' => (bool) ($input['incorporable'] ?? $category->default_incorporable),
            'allocation_method' => $method->value,
            'parameters' => $this->parameters($container, $method, $input),
        ], ExpenseRules::rules(), ExpenseRules::attributes());

        $attachment = isset($input['justificatif']) ? $this->document($context, (int) $input['justificatif']) : null;
        $xof = Expense::toXof($data['amount'], $currency === 'XOF' ? '1' : $data['exchange_rate']);

        return [
            'summary' => "Enregistrer « {$data['label']} » ({$category->name}) sur {$container->internal_reference}",
            'lines' => array_values(array_filter([
                ['Catégorie', $category->name],
                ['Montant', Format::number($data['amount'], 2).' '.$currency.($currency === 'XOF' ? '' : ' × '.Format::rate($data['exchange_rate']).' (taux du '.$data['exchange_rate_date'].')')],
                ['Montant en F CFA', Format::xof($xof)],
                ['Répartition', $method->label().$this->parametersLabel($container, $method, $data['parameters'])],
                ['Incorporée au coût', $data['is_incorporable'] ? 'oui' : 'non (taxe récupérable)'],
                $data['beneficiary'] ?? null ? ['Bénéficiaire', $data['beneficiary']] : null,
                $data['invoice_reference'] ?? null ? ['Facture', $data['invoice_reference']] : null,
                $attachment ? ['Justificatif', $attachment->original_name] : null,
            ])),
            'params' => ['container' => $container->id, 'data' => $data, 'attachment' => $attachment?->id],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $container = Container::findOrFail($params['container']);
        $this->allow($context->user, 'manageExpenses', $container, 'Les dépenses ne sont plus modifiables.');
        $expense = $this->attempt(fn () => $this->expenses->create($container, $context->user, $params['data']));

        if ($params['attachment'] && ($doc = $context->conversation->documents()->find($params['attachment']))) {
            $path = "expenses/{$expense->id}/".basename($doc->path);
            Storage::disk($doc->disk)->copy($doc->path, $path);
            $expense->documents()->create([...$doc->only(['disk', 'original_name', 'mime_type', 'size']), 'type' => 'justificatif', 'path' => $path, 'uploaded_by' => $context->user->id]);
        }

        return [
            'message' => "Dépense enregistrée : {$expense->label}, ".Format::xof($expense->amount_xof).'.',
            'ecran' => $context->url('containers.expenses', $container),
        ];
    }

    /** Paramètres de répartition au format de l'application (articles désignés par leur identifiant). */
    private function parameters(Container $container, AllocationMethod $method, array $input): array
    {
        return match ($method) {
            AllocationMethod::Direct => collect((array) ($input['imputation'] ?? []))
                ->mapWithKeys(fn ($amount, $ref) => [$this->findItem($container, (string) $ref)->id => $amount === null ? null : $this->number($amount)])->all(),
            AllocationMethod::Manual => collect((array) ($input['pourcentages'] ?? []))
                ->mapWithKeys(fn ($pct, $ref) => [$this->findItem($container, (string) $ref)->id => $this->number($pct)])->all(),
            AllocationMethod::Combined => array_map(fn ($pct) => $this->number($pct), (array) ($input['ponderations'] ?? [])),
            default => [],
        };
    }

    private function parametersLabel(Container $container, AllocationMethod $method, array $parameters): string
    {
        if ($parameters === []) {
            return '';
        }
        $names = $container->items()->with('product')->get()->mapWithKeys(fn ($i) => [$i->id => $i->product->name]);

        return ' : '.collect($parameters)->map(fn ($v, $k) => match ($method) {
            AllocationMethod::Combined => AllocationMethod::from($k)->label()." {$v} %",
            AllocationMethod::Manual => ($names[$k] ?? $k)." {$v} %",
            default => ($names[$k] ?? $k).($v === null ? '' : ' '.Format::xof(BigDecimal::of($v)->toScale(0, RoundingMode::HalfUp))),
        })->implode(', ');
    }

    private function document(ToolContext $context, int $id): Document
    {
        return $context->conversation->documents()->find($id)
            ?? throw new ToolError("Fichier joint n° {$id} introuvable dans cette conversation.");
    }
}
