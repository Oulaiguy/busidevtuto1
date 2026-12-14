<?php

namespace App\Assistant\Tools;

use App\Assistant\ToolError;
use App\Domain\Pricing\PriceCalculator;
use App\Models\PricingTier;
use App\Services\Pricing\PriceGrid;
use App\Support\Numbers;
use Illuminate\Support\Collection;

/** Niveaux de clientèle et arrondi, éventuellement modifiés le temps d'une simulation (rien n'est enregistré). */
trait PricingInputs
{
    protected function tierCodesDescription(): string
    {
        return PricingTier::orderBy('position')->get()->map(fn ($t) => "{$t->code} ({$t->name})")->implode(', ');
    }

    protected function marginsProperty(): array
    {
        return ['marges' => [
            'type' => 'object',
            'description' => 'Simulation : marge sur coût en % par niveau, qui remplace pour tous les articles les marges enregistrées. Clés : '.$this->tierCodesDescription().'. Ex. {"retail": 20}.',
            'additionalProperties' => ['type' => 'number'],
        ]];
    }

    /** @return array{0: Collection<int, PricingTier>, 1: array{step: ?int, upward: bool}, 2: list<string>} */
    protected function pricingInputs(PriceGrid $grid, array $input): array
    {
        $tiers = $grid->tiers();
        $rounding = $grid->rounding();
        $notes = [];

        foreach ((array) ($input['marges'] ?? []) as $code => $pct) {
            $tier = $tiers->firstWhere('code', $code) ?? $tiers->first(fn ($t) => mb_strtolower($t->name) === mb_strtolower((string) $code));
            if (! $tier) {
                throw new ToolError("Niveau « {$code} » inconnu. Niveaux : ".$this->tierCodesDescription().'.');
            }
            $fraction = Numbers::percentToFraction((string) $pct);
            if (! is_string($fraction) || $fraction < -0.9 || $fraction > 10) {
                throw new ToolError("Marge « {$pct} » refusée pour {$tier->name} : entre −90 % et 1 000 %.");
            }
            $tier->default_margin = $fraction; // en mémoire seulement
            $tier->setRelation('rules', collect());
            $notes[] = "Simulation : marge {$tier->name} fixée à {$pct} % pour tous les articles (non enregistrée).";
        }

        if (array_key_exists('arrondi', $input) && $input['arrondi'] !== null) {
            $step = (int) $input['arrondi'];
            if ($step !== 0 && ! in_array($step, PriceCalculator::ALLOWED_STEPS, true)) {
                throw new ToolError('Arrondi possible : 0 (aucun), '.implode(', ', PriceCalculator::ALLOWED_STEPS).' F.');
            }
            $rounding['step'] = $step ?: null;
            $notes[] = 'Simulation : arrondi '.($step ? "à {$step} F" : 'désactivé').' (non enregistré).';
        }

        return [$tiers, $rounding, $notes];
    }
}
