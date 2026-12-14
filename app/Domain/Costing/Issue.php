<?php

namespace App\Domain\Costing;

/**
 * Anomalie qui bloque un calcul.
 */
final readonly class Issue
{
    public const MISSING_BASIS = 'missing_basis';

    public const ZERO_BASIS_TOTAL = 'zero_basis_total';

    public const NOT_SELLABLE = 'not_sellable';

    public const PERCENT_TOTAL = 'percent_total';

    public const DIRECT_TOTAL = 'direct_total';

    public const UNKNOWN_ITEM = 'unknown_item';

    public const INVALID_PARAMETER = 'invalid_parameter';

    public const NOT_WHOLE_FRANCS = 'not_whole_francs';

    public const NO_ITEMS = 'no_items';

    /**
     * @param  list<int|string>  $itemIds
     */
    public function __construct(
        public string $code,
        public string $message,
        public int|string|null $expenseId = null,
        public array $itemIds = [],
    ) {}
}
