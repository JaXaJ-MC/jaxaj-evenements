<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\Request;

/** La période demandée par ?du=AAAA-MM-JJ&au=AAAA-MM-JJ (ou ?annee=AAAA), au plus 400 jours. */
final class Periode
{
    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    public static function lire(Request $requete): array
    {
        $date = fn (?string $v) => $v ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        if ($annee = $requete->query->get('annee')) {
            if (!preg_match('/^\d{4}$/', (string) $annee)) {
                throw new \DomainException('annee : quatre chiffres.');
            }
            [$du, $au] = [new \DateTimeImmutable("$annee-01-01"), new \DateTimeImmutable("$annee-12-31")];
        } else {
            [$du, $au] = [$date($requete->query->get('du')), $date($requete->query->get('au'))];
        }
        if (!$du || !$au || $au < $du) {
            throw new \DomainException('Indiquez la période : du et au (AAAA-MM-JJ), ou annee.');
        }
        if ($du->diff($au)->days > 400) {
            throw new \DomainException('Période trop longue : 400 jours au plus.');
        }

        return [$du, $au];
    }
}
