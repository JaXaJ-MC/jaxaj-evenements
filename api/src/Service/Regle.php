<?php

namespace App\Service;

/**
 * La grammaire des dates et des récurrences de la feuille du calendrier, reprise à l'identique.
 *
 *   une date           2027-03-13, 13/03/2027, 13 mars, sam. 13 mars 2027
 *   une période        2027-09-10..2027-09-12, 10/04 au 11/04, 10 au 12 septembre
 *   un rythme mensuel  2e vendredi, dernier vendredi sauf juillet, août, chaque mardi
 *   un jour de l'année dernier samedi de janvier, 1er samedi d'avril
 *   un week-end        2e week-end de janvier (samedi et dimanche, compté à partir du samedi)
 *
 * Une date sans année et une règle valent pour toutes les années : on demande leurs occurrences
 * pour une année donnée.
 */
final class Regle
{
    private const JOURS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MOIS = ['janvier', 'fevrier', 'mars', 'avril', 'mai', 'juin', 'juillet', 'aout', 'septembre', 'octobre', 'novembre', 'decembre'];
    private const RANGS = [
        '1er' => 1, '1re' => 1, '1ere' => 1, 'premier' => 1, 'premiere' => 1,
        '2e' => 2, '2eme' => 2, 'deuxieme' => 2, 'second' => 2, 'seconde' => 2,
        '3e' => 3, '3eme' => 3, 'troisieme' => 3,
        '4e' => 4, '4eme' => 4, 'quatrieme' => 4,
        '5e' => 5, '5eme' => 5, 'cinquieme' => 5,
        'dernier' => -1, 'derniere' => -1, 'avant-dernier' => -2, 'avant-derniere' => -2,
        'chaque' => 0, 'tous les' => 0, 'toutes les' => 0,
    ];
    private const RE_JOUR = '(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|weekend)s?';

    /**
     * Les occurrences de la règle pour une année : une liste de [début, fin] (fin incluse). Une règle
     * avec une année explicite (« 2027-03-13 ») rend ses dates, même hors de l'année demandée.
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     * @throws \InvalidArgumentException si la règle n'est pas comprise
     */
    public static function occurrences(string $brut, int $annee): array
    {
        $q = self::norm($brut);
        $q = preg_replace('/\s+/', ' ', $q);
        $q = preg_replace('/week[- ]?end/', 'weekend', $q);
        if ('' === $q) {
            throw new \InvalidArgumentException('règle vide');
        }
        $sauf = $seul = null;
        if (preg_match('/^(.*?) sauf (.+)$/', $q, $m)) {
            $q = $m[1];
            $sauf = self::lireMois($m[2]);
        }
        $q = preg_replace('/^(le|la) /', '', $q);
        $q = preg_replace('/ (de chaque mois|chaque mois|du mois|de tous les mois|tous les mois)$/', '', $q);
        // « dernier samedi de janvier », « 1er samedi d'avril », « 2e vendredi en mars »
        if (preg_match('/^(.+? '.self::RE_JOUR.") (?:de |d'|du mois de |du mois d'|en )(.+)$/", $q, $m)) {
            $q = $m[1];
            $seul = self::lireMois($m[3]);
        }

        // Période
        $morceaux = preg_split('/ ?\.\. ?| au /', $q);
        if (count($morceaux) > 2) {
            throw new \InvalidArgumentException(sprintf('« %s » : une seule période par règle', trim($brut)));
        }
        if (2 === count($morceaux)) {
            [$a, $b] = array_map('trim', $morceaux);
            $fin = self::lireDate($b, $annee) ?? throw new \InvalidArgumentException(sprintf('fin de période « %s » non reconnue', $b));
            $debut = preg_match('/^(1er|\d{1,2})$/', $a)
                ? $fin->setDate((int) $fin->format('Y'), (int) $fin->format('n'), '1er' === $a ? 1 : (int) $a)
                : self::lireDate($a, $annee);
            $debut ??= throw new \InvalidArgumentException(sprintf('début de période « %s » non reconnu', $a));
            if ($debut > $fin) {
                throw new \InvalidArgumentException(sprintf('« %s » : la fin précède le début', trim($brut)));
            }
            if ($debut->diff($fin)->days > 370) {
                throw new \InvalidArgumentException(sprintf('« %s » : période de plus d\'un an', trim($brut)));
            }

            return [[$debut, $fin]];
        }

        // Journée
        if (null !== ($jour = self::lireDate($q, $annee))) {
            return [[$jour, $jour]];
        }

        // Règle récurrente, mensuelle ou annuelle
        if (preg_match('/^(.+?) '.self::RE_JOUR.'$/', $q, $m) && array_key_exists($m[1], self::RANGS)) {
            $rang = self::RANGS[$m[1]];
            $weekend = 'weekend' === $m[2];
            $jw = $weekend ? 6 : array_search($m[2], self::JOURS, true);
            $occurrences = [];
            for ($mois = 1; $mois <= 12; ++$mois) {
                if (($sauf && in_array($mois - 1, $sauf, true)) || ($seul && !in_array($mois - 1, $seul, true))) {
                    continue;
                }
                $liste = [];
                $nb = (int) (new \DateTimeImmutable(sprintf('%d-%02d-01', $annee, $mois)))->format('t');
                for ($j = 1; $j <= $nb; ++$j) {
                    $d = new \DateTimeImmutable(sprintf('%d-%02d-%02d', $annee, $mois, $j));
                    if ((int) $d->format('w') === $jw) {
                        $liste[] = $d;
                    }
                }
                $choisis = 0 === $rang ? $liste : array_filter([$rang > 0 ? ($liste[$rang - 1] ?? null) : ($liste[count($liste) + $rang] ?? null)]);
                foreach ($choisis as $x) {
                    $occurrences[] = [$x, $weekend ? $x->modify('+1 day') : $x];
                }
            }

            return $occurrences;
        }
        throw new \InvalidArgumentException(sprintf('« %s » non reconnu', trim($brut)));
    }

    /**
     * Une date ou une période avec son année (« 2027-03-13 », « 10/04/2027 au 11/04/2027 ») est un
     * événement unique : [début, fin] en AAAA-MM-JJ. Sans année (« 13 mars »), ou pour un rythme
     * (« 2e vendredi »), c'est une série et on rend null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function fixe(string $brut): ?array
    {
        $a = self::occurrences($brut, 2028);
        $b = self::occurrences($brut, 2032);   // deux années bissextiles : le 29 février passe
        if (1 !== count($a) || 1 !== count($b) || $a[0][0] != $b[0][0] || $a[0][1] != $b[0][1]) {
            return null;
        }

        return [$a[0][0]->format('Y-m-d'), $a[0][1]->format('Y-m-d')];
    }

    /** Un nom sans accents ni majuscules, pour comparer (« Béarn » → « bearn »). */
    public static function normer(string $s): string
    {
        return self::norm($s);
    }

    /** La règle est-elle comprise ? On essaie une année bissextile, pour accepter le 29 février. */
    public static function valider(string $brut): ?string
    {
        try {
            self::occurrences($brut, 2028);

            return null;
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /** Un rythme mensuel (« 2e vendredi », « chaque mardi ») plutôt qu'un jour de l'année (« dernier samedi de janvier »). */
    public static function estMensuelle(string $brut): bool
    {
        $q = preg_replace('/week[- ]?end/', 'weekend', preg_replace('/\s+/', ' ', self::norm($brut)));
        $q = preg_replace('/^(.*?) sauf .+$/', '$1', $q);
        $q = preg_replace('/ (de chaque mois|chaque mois|du mois|de tous les mois|tous les mois)$/', '', preg_replace('/^(le|la) /', '', $q));
        $recurrente = (bool) preg_match('/^(.+?) '.self::RE_JOUR.'$/', $q, $m) && array_key_exists($m[1], self::RANGS);

        return $recurrente && !preg_match('/^.+? '.self::RE_JOUR." (?:de |d'|du mois de |du mois d'|en ).+$/", $q);
    }

    /** Sans accents ni majuscules ; apostrophes droites. */
    private static function norm(string $s): string
    {
        $s = \Normalizer::normalize($s, \Normalizer::FORM_D);

        return trim(mb_strtolower(preg_replace(['/\p{Mn}/u', "/[’`]/u"], ['', "'"], $s)));
    }

    /** @return list<int> numéros de mois, de 0 (janvier) à 11 */
    private static function lireMois(string $t): array
    {
        $t = preg_replace("/\\b(et|de|du)\\b|d'/", ' ', $t);
        $mois = [];
        foreach (preg_split('/[\s,;]+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $x) {
            $x = rtrim($x, '.');
            if (preg_match('/^\d{1,2}$/', $x) && (int) $x >= 1 && (int) $x <= 12) {
                $mois[] = (int) $x - 1;
                continue;
            }
            $i = self::indexMois($x);
            if (null === $i) {
                throw new \InvalidArgumentException(sprintf('mois « %s » inconnu', $x));
            }
            $mois[] = $i;
        }

        return $mois;
    }

    private static function indexMois(string $x): ?int
    {
        if (strlen($x) < 3) {
            return null;
        }
        foreach (self::MOIS as $i => $nom) {
            if (str_starts_with($nom, $x)) {
                return $i;
            }
        }

        return null;
    }

    private static function lireDate(string $t, int $annee): ?\DateTimeImmutable
    {
        $t = trim($t);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $t, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/.](\d{1,2})(?:[\/.](\d{2}|\d{4}))?$/', $t, $m)) {
            $y = isset($m[3]) && '' !== $m[3] ? (2 === strlen($m[3]) ? 2000 + (int) $m[3] : (int) $m[3]) : $annee;
            [$mo, $d] = [(int) $m[2], (int) $m[1]];
        } elseif (preg_match('/^(?:(?:lun|mar|mer|jeu|ven|sam|dim)[a-z]*\.? )?(1er|\d{1,2}) ([a-z]+)\.?(?: (\d{4}))?$/', $t, $m)) {
            $i = self::indexMois($m[2]);
            if (null === $i) {
                return null;
            }
            [$d, $mo, $y] = ['1er' === $m[1] ? 1 : (int) $m[1], $i + 1, isset($m[3]) && '' !== $m[3] ? (int) $m[3] : $annee];
        } else {
            return null;
        }
        if (!checkdate($mo, $d, $y)) {
            throw new \InvalidArgumentException(sprintf('date « %s » invalide', $t));
        }

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d));
    }
}
