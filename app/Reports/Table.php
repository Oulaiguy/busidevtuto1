<?php

namespace App\Reports;

/** Tableau d'un rapport : valeurs brutes (chaînes décimales), mises en forme au rendu. */
final class Table
{
    /**
     * @param  list<Column>  $columns
     * @param  list<list<mixed>>  $rows
     * @param  list<mixed>|null  $footer  ligne de total
     */
    public function __construct(
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows,
        public readonly ?array $footer = null,
        public readonly ?string $note = null,
    ) {}
}
