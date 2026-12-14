<?php

namespace App\Reports;

use App\Models\Container;
use App\Models\CostCalculation;

final class Report
{
    /**
     * @param  array<string, string>  $meta  informations d'en-tête
     * @param  list<Table>  $tables
     * @param  list<string>  $notices  avertissements (calcul provisoire…)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly Container $container,
        public readonly ?CostCalculation $calculation,
        public readonly array $meta,
        public readonly array $tables,
        public readonly array $notices = [],
        public readonly bool $landscape = false,
    ) {}

    public function filename(string $extension): string
    {
        return str($this->title)->slug().'-'.str($this->container->internal_reference)->slug()
            .($this->calculation ? '-v'.$this->calculation->version : '').'.'.$extension;
    }
}
