<?php

namespace App\Domain\Costing;

use App\Enums\AllocationMethod;
use Brick\Math\BigDecimal;

/**
 * Une dépense telle que le moteur la voit.
 *
 * Contenu de $parameters selon la méthode :
 *  - Direct   : [itemId => montant XOF entier] ; un seul article avec null = 100 % sur cet article
 *  - Manual   : [itemId => pourcentage] ; total = 100
 *  - Combined : [valeur de AllocationMethod de base => pondération en %] ; total = 100
 *  - autres   : ignoré
 */
final readonly class ExpenseInput
{
    /**
     * @param  array<int|string, BigDecimal|null>  $parameters
     */
    public function __construct(
        public int|string $id,
        public string $label,
        public BigDecimal $amountXof,
        public AllocationMethod $method,
        public bool $incorporable = true,
        public array $parameters = [],
    ) {}

    /**
     * @param  array<int|string, string|int|null>  $parameters
     */
    public static function make(
        int|string $id,
        string $label,
        string|int $amountXof,
        AllocationMethod $method,
        bool $incorporable = true,
        array $parameters = [],
    ): self {
        return new self(
            $id,
            $label,
            BigDecimal::of($amountXof),
            $method,
            $incorporable,
            array_map(fn ($v) => $v === null ? null : BigDecimal::of($v), $parameters),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'amount_xof' => (string) $this->amountXof,
            'method' => $this->method->value,
            'incorporable' => $this->incorporable,
            'parameters' => array_map(fn ($v) => $v === null ? null : (string) $v, $this->parameters),
        ];
    }
}
