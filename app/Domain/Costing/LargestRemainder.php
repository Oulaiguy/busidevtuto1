<?php

namespace App\Domain\Costing;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use InvalidArgumentException;

/**
 * Répartition d'un montant entier de francs proportionnellement à des poids,
 * par la méthode du plus fort reste (règle 6 de la section 11).
 *
 * Chaque part reçoit d'abord la partie entière de sa part exacte ; les francs
 * restants vont, un par un, aux parts dont le reste est le plus grand.
 * En cas d'égalité de reste, la part la plus grande passe d'abord, puis
 * l'ordre de saisie : le résultat est donc toujours le même.
 */
final class LargestRemainder
{
    /**
     * @param  array<int|string, BigDecimal|BigRational>  $weights  Poids positifs ou nuls ; total > 0
     * @return array<int|string, array{exact: BigRational, amount: BigInteger}>
     */
    public static function allocate(BigInteger $total, array $weights): array
    {
        if ($total->isNegative()) {
            throw new InvalidArgumentException('Le montant à répartir doit être positif ou nul.');
        }

        $sum = BigRational::zero();
        foreach ($weights as $weight) {
            $weight = $weight->toBigRational();
            if ($weight->isNegative()) {
                throw new InvalidArgumentException('Un poids de répartition ne peut pas être négatif.');
            }
            $sum = $sum->plus($weight);
        }

        if ($sum->isZero()) {
            throw new InvalidArgumentException('La somme des poids de répartition est nulle.');
        }

        $result = [];
        $distributed = BigInteger::zero();
        $order = [];
        $position = 0;

        foreach ($weights as $key => $weight) {
            $exact = $weight->toBigRational()->multipliedBy($total)->dividedBy($sum)->simplified();
            $floor = $exact->getIntegralPart();
            $result[$key] = ['exact' => $exact, 'amount' => $floor];
            $distributed = $distributed->plus($floor);
            $order[] = [
                'key' => $key,
                'remainder' => $exact->getFractionalPart(),
                'exact' => $exact,
                'position' => $position++,
            ];
        }

        $left = $total->minus($distributed)->toInt();

        usort($order, function (array $a, array $b): int {
            return $b['remainder']->compareTo($a['remainder'])
                ?: $b['exact']->compareTo($a['exact'])
                ?: $a['position'] <=> $b['position'];
        });

        for ($i = 0; $i < $left; $i++) {
            $key = $order[$i]['key'];
            $result[$key]['amount'] = $result[$key]['amount']->plus(1);
        }

        return $result;
    }
}
