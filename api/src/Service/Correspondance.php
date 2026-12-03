<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Le filtre d'un calendrier appliqué aux organisateurs d'une occurrence (voir Occurrences). Les
 * réponses de l'annuaire sont chargées une fois pour tous les organisateurs de la période.
 */
final class Correspondance
{
    /** @var array<string, array<string, bool>> racine → entité → descend */
    private array $descend = [];
    /** @var array<string, list<array{0: ?string, 1: ?string}>> "groupe|entité" → périodes [début, fin exclue] */
    private array $appartenances = [];

    /** @param list<string> $entites */
    public function __construct(private Connection $base, private array $filtre, array $entites)
    {
        $entites = array_values($entites);
        foreach ($filtre['organisateurs'] ?? [] as $o) {
            foreach ($entites as $e) {
                $this->descend[$o['id']][$e] = !empty($o['descendants'])
                    ? (bool) $base->fetchOne('select evenement.descend_de(cast(:e as uuid), cast(:r as uuid))', ['e' => $e, 'r' => $o['id']])
                    : $e === $o['id'];
            }
        }
        if (($filtre['groupes'] ?? []) && $entites) {
            foreach ($base->fetchAllAssociative(
                'select groupe_id, entite_id, lower(periode) as du, upper(periode) as au from annuaire.appartenance
                 where groupe_id = any (cast(:g as uuid[])) and entite_id = any (cast(:e as uuid[]))',
                ['g' => '{'.implode(',', $filtre['groupes']).'}', 'e' => '{'.implode(',', $entites).'}']) as $a) {
                $this->appartenances[$a['groupe_id'].'|'.$a['entite_id']][] = [$a['du'], $a['au']];
            }
        }
    }

    /** @param list<array{entite: string, sousType: ?string}> $organisateurs */
    public function accepte(array $organisateurs, \DateTimeImmutable $jour): bool
    {
        $j = $jour->format('Y-m-d');
        if ($racines = $this->filtre['organisateurs'] ?? []) {
            $ok = false;
            foreach ($racines as $r) {
                foreach ($organisateurs as $o) {
                    $ok = $ok || ($this->descend[$r['id']][$o['entite']] ?? false);
                }
            }
            if (!$ok) {
                return false;
            }
        }
        if ($groupes = $this->filtre['groupes'] ?? []) {
            $ok = false;
            foreach ($groupes as $g) {
                foreach ($organisateurs as $o) {
                    foreach ($this->appartenances[$g.'|'.$o['entite']] ?? [] as [$du, $au]) {
                        $ok = $ok || ((null === $du || $du <= $j) && (null === $au || $j < $au));
                    }
                }
            }
            if (!$ok) {
                return false;
            }
        }
        if ($types = $this->filtre['sousTypes'] ?? []) {
            if (!array_filter($organisateurs, fn ($o) => in_array($o['sousType'], $types, true))) {
                return false;
            }
        }

        return true;
    }
}
