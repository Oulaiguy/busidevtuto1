<?php

namespace App\Services\Expenses;

use App\Enums\AllocationMethod;
use App\Models\Container;
use App\Models\Document;
use App\Models\Expense;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Dépenses d'un conteneur (module 4).
 *
 * Le montant XOF est toujours recalculé à partir du montant d'origine et du taux,
 * arrondi au franc (modèle Expense). Les paramètres de répartition sont contrôlés
 * ici pour signaler l'erreur dès la saisie ; le moteur les contrôle à nouveau.
 */
final class ExpenseService
{
    /**
     * @param  array<string, mixed>  $data  Champs validés par ExpenseRules
     */
    public function create(Container $container, User $actor, array $data, ?UploadedFile $attachment = null): Expense
    {
        $this->ensureEditable($container);
        $data = $this->normalize($data);
        $parameters = $this->checkParameters($container, $data);

        return DB::transaction(function () use ($container, $actor, $data, $parameters, $attachment) {
            $expense = $container->expenses()->create([...$this->attributes($data), 'created_by' => $actor->id]);
            $this->syncParameters($expense, $parameters);
            if ($attachment) {
                $this->attach($expense, $actor, $attachment);
            }

            return $expense;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Expense $expense, User $actor, array $data, ?UploadedFile $attachment = null): Expense
    {
        $this->ensureEditable($expense->container);
        $data = $this->normalize($data);
        $parameters = $this->checkParameters($expense->container, $data);

        return DB::transaction(function () use ($expense, $actor, $data, $parameters, $attachment) {
            $expense->update($this->attributes($data));
            $this->syncParameters($expense, $parameters);
            if ($attachment) {
                $this->attach($expense, $actor, $attachment);
            }

            return $expense->refresh();
        });
    }

    public function delete(Expense $expense): void
    {
        $this->ensureEditable($expense->container);

        $expense->delete();
    }

    public function removeAttachment(Document $document): void
    {
        $expense = $document->documentable;
        abort_unless($expense instanceof Expense, 404);
        $this->ensureEditable($expense->container);

        Storage::disk($document->disk)->delete($document->path);
        $document->delete();
    }

    /**
     * Données actuelles d'une dépense, dans le format de saisie.
     *
     * @return array<string, mixed>
     */
    public function currentData(Expense $expense): array
    {
        $expense->loadMissing('allocationInputs');

        $parameters = [];
        foreach ($expense->allocationInputs as $input) {
            $key = $expense->allocation_method === AllocationMethod::Combined ? $input->basis->value : $input->container_item_id;
            $parameters[$key] = $input->value;
        }

        return [
            'expense_category_id' => $expense->expense_category_id,
            'label' => $expense->label,
            'amount' => $expense->amount,
            'currency' => $expense->currency,
            'exchange_rate' => $expense->exchange_rate,
            'exchange_rate_date' => $expense->exchange_rate_date?->toDateString(),
            'incurred_at' => $expense->incurred_at?->toDateString(),
            'beneficiary' => $expense->beneficiary,
            'invoice_reference' => $expense->invoice_reference,
            'is_incorporable' => $expense->is_incorporable,
            'allocation_method' => $expense->allocation_method->value,
            'parameters' => $parameters,
        ];
    }

    /**
     * Contrôle les paramètres de la méthode et renvoie ceux à enregistrer.
     *
     * @param  array<string, mixed>  $data
     * @return array<int|string, string|null>
     */
    public function checkParameters(Container $container, array $data): array
    {
        $method = AllocationMethod::from($data['allocation_method']);
        // Les cases laissées vides ne comptent pas. En imputation directe, null signifie « 100 % sur cet article ».
        $parameters = array_filter(
            $data['parameters'] ?? [],
            fn ($v) => $v !== '' && ($v !== null || $method === AllocationMethod::Direct)
        );

        $fail = fn (string $message) => throw ValidationException::withMessages(['parameters' => $message]);
        $sum = fn (array $values) => array_reduce($values, fn (BigDecimal $c, $v) => $c->plus($v), BigDecimal::zero());

        if (in_array($method, [AllocationMethod::Direct, AllocationMethod::Manual], true)) {
            $itemIds = $container->items()->pluck('id')->map(fn ($id) => (string) $id)->all();
            foreach (array_keys($parameters) as $id) {
                if (! in_array((string) $id, $itemIds, true)) {
                    $fail("Un article choisi n'appartient pas à ce conteneur.");
                }
            }
        }

        switch ($method) {
            case AllocationMethod::Direct:
                if ($parameters === []) {
                    $fail("Choisissez l'article (ou les articles) qui porte(nt) cette dépense.");
                }
                if (count($parameters) === 1 && reset($parameters) === null) {
                    return $parameters; // 100 % sur un article
                }
                foreach ($parameters as $value) {
                    $isWholeFrancs = is_numeric($value)
                        && BigDecimal::of($value)->strippedOfTrailingZeros()->getScale() <= 0
                        && ! BigDecimal::of($value)->isNegative();
                    if (! $isWholeFrancs) {
                        $fail('Les montants imputés sont des nombres entiers de francs, positifs.');
                    }
                }
                $xof = Expense::toXof($data['amount'], $data['exchange_rate']);
                if (! $sum($parameters)->isEqualTo($xof)) {
                    $fail('Les montants imputés totalisent '.$sum($parameters).' F au lieu de '.$xof->toScale(0).' F.');
                }

                return $parameters;

            case AllocationMethod::Manual:
                foreach ($parameters as $value) {
                    if (! is_numeric($value) || BigDecimal::of($value)->isNegative()) {
                        $fail('Les pourcentages sont des nombres positifs.');
                    }
                }
                if (! $sum($parameters)->isEqualTo(100)) {
                    $fail('Les pourcentages totalisent '.$sum($parameters).' % au lieu de 100 %.');
                }

                return $parameters;

            case AllocationMethod::Combined:
                foreach ($parameters as $basis => $value) {
                    if (! AllocationMethod::tryFrom((string) $basis)?->isBasis() || ! is_numeric($value) || BigDecimal::of($value)->isNegative()) {
                        $fail('Pondération invalide.');
                    }
                }
                if (count($parameters) < 2) {
                    $fail('Une méthode combinée pondère au moins deux bases.');
                }
                if (! $sum($parameters)->isEqualTo(100)) {
                    $fail('Les pondérations totalisent '.$sum($parameters).' % au lieu de 100 %.');
                }

                return $parameters;

            default:
                return [];
        }
    }

    /**
     * @param  array<int|string, string|null>  $parameters
     */
    private function syncParameters(Expense $expense, array $parameters): void
    {
        $expense->allocationInputs()->delete();

        foreach ($parameters as $key => $value) {
            $expense->allocationInputs()->create(
                $expense->allocation_method === AllocationMethod::Combined
                    ? ['basis' => $key, 'value' => $value]
                    : ['container_item_id' => $key, 'value' => $value]
            );
        }
    }

    private function attach(Expense $expense, User $actor, UploadedFile $file): Document
    {
        $path = $file->store("expenses/{$expense->id}", 'local');

        return $expense->documents()->create([
            'type' => 'justificatif',
            'disk' => 'local',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
            'uploaded_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return [
            'expense_category_id' => $data['expense_category_id'],
            'label' => trim($data['label']),
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'exchange_rate' => $data['exchange_rate'],
            'exchange_rate_date' => $data['exchange_rate_date'],
            'incurred_at' => $data['incurred_at'] ?? null,
            'beneficiary' => $data['beneficiary'] ?? null,
            'invoice_reference' => $data['invoice_reference'] ?? null,
            'is_incorporable' => (bool) ($data['is_incorporable'] ?? true),
            'allocation_method' => $data['allocation_method'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $data['currency'] = strtoupper($data['currency']);
        if ($data['currency'] === 'XOF') {
            $data['exchange_rate'] = '1';
            $data['exchange_rate_date'] = null;
        }
        foreach (['incurred_at', 'beneficiary', 'invoice_reference', 'exchange_rate_date'] as $key) {
            if (($data[$key] ?? null) === '') {
                $data[$key] = null;
            }
        }

        return $data;
    }

    private function ensureEditable(Container $container): void
    {
        if (! $container->isEditable()) {
            throw ValidationException::withMessages([
                'container' => "Le conteneur est verrouillé ({$container->status->label()}) : rouvrez le calcul pour ajouter ou corriger une dépense.",
            ]);
        }
    }
}
