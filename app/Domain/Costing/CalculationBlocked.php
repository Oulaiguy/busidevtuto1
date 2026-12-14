<?php

namespace App\Domain\Costing;

use RuntimeException;

/**
 * Le calcul ne peut pas être fait : la liste des anomalies dit pourquoi
 * (règles 11, 12 et 13 de la section 11).
 */
final class CalculationBlocked extends RuntimeException
{
    /**
     * @param  list<Issue>  $issues
     */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(
            "Calcul bloqué :\n- ".implode("\n- ", array_map(fn (Issue $i) => $i->message, $issues))
        );
    }
}
