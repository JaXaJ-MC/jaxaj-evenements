<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Les occurrences des événements entre deux dates : événements uniques, séries calculées d'après leur
 * règle, exceptions appliquées (annulée, déplacée, modifiée), puis filtre d'un calendrier.
 *
 * Filtre (les critères d'un même type s'additionnent, les types se combinent) :
 *   organisateurs  [{ id, descendants }]   l'un des organisateurs est cette entité, ou en descend
 *   groupes        [uuid]                  l'un des organisateurs appartient au groupe à la date de l'occurrence
 *   sousTypes      [club_moto|association|autre]
 *   categories     [code]
 *   sansMensuels   true                     écarte les séries à rythme mensuel (« 2e vendredi », « dernier samedi »…)
 *   niveau         full_patch…public       le niveau de la personne servie : on garde les événements ouverts jusqu'à ce
 *                                          niveau ou plus large (absent : public, donc les événements publics seuls)
 *
 * Une occurrence déplacée est retrouvée même si sa date d'origine est hors de la période, tant que
 * l'écart reste de trois mois au plus.
 */
final class Occurrences
{
    private const MARGE = '3 months';

    public function __construct(private Connection $base) {}

    /**
     * @param array<string, mixed> $filtre
     * @param bool $publicSeulement garde les événements du niveau du filtre (public s'il n'en a pas) ; faux : tous
     * @return list<array<string, mixed>> triées par date
     */
    public function entre(\DateTimeImmutable $du, \DateTimeImmutable $au, array $filtre = [], bool $publicSeulement = true): array
    {
        $evenements = $this->evenements($du, $au, $filtre['categories'] ?? [], $publicSeulement ? ($filtre['niveau'] ?? 'public') : null);
        if (!$evenements) {
            return [];
        }
        $organisateurs = $this->organisateurs(array_keys($evenements));
        $exceptions = $this->exceptions(array_keys($evenements));
        $lieux = $this->lieux();
        $correspondance = new Correspondance($this->base, $filtre, array_unique(array_merge([], ...array_values(array_map(fn ($o) => array_column($o, 'entite'), $organisateurs)))));

        $resultat = [];
        $sansMensuels = !empty($filtre['sansMensuels']);
        foreach ($evenements as $id => $e) {
            if ($sansMensuels && $e['regle'] && Regle::estMensuelle($e['regle'])) {
                continue;
            }
            foreach ($this->dates($e, $du, $au) as [$origine, $debut, $fin]) {
                $x = $exceptions[$id][$origine->format('Y-m-d')] ?? null;
                $statut = $e['statut'];
                $titre = $e['titre'];
                $lieu = $e['lieu_id'];
                if ($x) {
                    if ('deplacee' === $x['type']) {
                        [$debut, $fin] = [new \DateTimeImmutable($x['nouveau_debut']), new \DateTimeImmutable($x['nouvelle_fin'])];
                    } elseif ('annulee' === $x['type']) {
                        $statut = 'annule';
                    }
                    $titre = $x['titre'] ?? $titre;
                    $lieu = $x['lieu_id'] ?? $lieu;
                    $statut = $x['statut'] ?? $statut;
                }
                if ($fin < $du || $debut > $au || !$correspondance->accepte($organisateurs[$id] ?? [], $debut)) {
                    continue;
                }
                $resultat[] = [
                    'evenement' => $id, 'titre' => $titre, 'description' => $e['description'],
                    'debut' => $debut->format('Y-m-d'), 'fin' => $fin->format('Y-m-d'),
                    'jourSerie' => $e['regle'] ? $origine->format('Y-m-d') : null, 'serie' => null !== $e['regle'],
                    'regle' => $e['regle'], 'mensuelle' => $e['regle'] ? Regle::estMensuelle($e['regle']) : false,
                    'statut' => $statut, 'categorie' => $e['categorie'], 'ouvertJusqua' => $e['ouvert_jusqua'],
                    'lienInscription' => $e['lien_inscription'], 'lieu' => null === $lieu ? null : ($lieux[$lieu] ?? null),
                    'organisateurs' => array_map(fn ($o) => ['id' => $o['entite'], 'nom' => $o['nom'], 'principal' => $o['principal'], 'couleurs' => $o['couleurs'], 'couleurTexte' => $o['couleurTexte'], 'couleurLiseret' => $o['couleurLiseret']], $organisateurs[$id] ?? []),
                ];
            }
        }
        usort($resultat, fn ($a, $b) => [$a['debut'], $a['fin'], $a['titre']] <=> [$b['debut'], $b['fin'], $b['titre']]);

        return $resultat;
    }

    /** Les événements qui peuvent avoir une occurrence dans la période, marge des déplacements comprise. */
    private function evenements(\DateTimeImmutable $du, \DateTimeImmutable $au, array $categories, ?string $niveau): array
    {
        $de = $du->modify('-'.self::MARGE)->format('Y-m-d');
        $a = $au->modify('+'.self::MARGE)->format('Y-m-d');
        $lignes = $this->base->fetchAllAssociative(
            "select e.* from evenement.evenement e
             where ((e.regle is null and e.debut <= :a and e.fin >= :de)
                 or (e.regle is not null and (e.valide_du is null or e.valide_du <= :a) and (e.valide_au is null or e.valide_au >= :de)))
               and (cast(:niveau as text) is null
                    or array_position(array['full_patch','observateur','suiveur','support','famille','public'], e.ouvert_jusqua)
                       >= array_position(array['full_patch','observateur','suiveur','support','famille','public'], cast(:niveau as text)))
               and (cast(:categories as text[]) = '{}' or e.categorie = any (cast(:categories as text[])))",
            ['a' => $a, 'de' => $de, 'niveau' => $niveau, 'categories' => '{'.implode(',', array_map(fn ($c) => '"'.addslashes($c).'"', $categories)).'}']);

        return array_column($lignes, null, 'id');
    }

    /** @return array<string, list<array{entite: string, nom: string, principal: bool, sousType: ?string}>> */
    private function organisateurs(array $ids): array
    {
        $parEvenement = [];
        foreach ($this->base->fetchAllAssociative(
            "select o.evenement_id, o.entite_id as entite, o.principal,
                    coalesce((select nom from annuaire.organisation where id = o.entite_id), (select nom from annuaire.personne where id = o.entite_id)) as nom,
                    evenement.sous_type_de(o.entite_id) as \"sousType\", evenement.couleurs_de(o.entite_id) as couleurs
             from evenement.organisateur o where o.evenement_id = any (cast(:ids as uuid[])) order by o.principal desc, 4",
            ['ids' => '{'.implode(',', $ids).'}']) as $l) {
            $parEvenement[$l['evenement_id']][] = ['entite' => $l['entite'], 'nom' => $l['nom'], 'principal' => (bool) $l['principal'], 'sousType' => $l['sousType']] + Evenements::couleurs($l['couleurs']);
        }

        return $parEvenement;
    }

    /** @return array<string, array<string, array<string, mixed>>> par événement puis par jour d'origine */
    private function exceptions(array $ids): array
    {
        $parEvenement = [];
        foreach ($this->base->fetchAllAssociative('select * from evenement.exception where evenement_id = any (cast(:ids as uuid[]))', ['ids' => '{'.implode(',', $ids).'}']) as $x) {
            $parEvenement[$x['evenement_id']][$x['jour']] = $x;
        }

        return $parEvenement;
    }

    private function lieux(): array
    {
        return array_column($this->base->fetchAllAssociative('select id, nom, commune, departement, pays, latitude, longitude from evenement.lieu'), null, 'id');
    }

    /**
     * Les [jour d'origine, début, fin] d'un événement, dans la période élargie de la marge.
     *
     * @return iterable<array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: \DateTimeImmutable}>
     */
    private function dates(array $e, \DateTimeImmutable $du, \DateTimeImmutable $au): iterable
    {
        if (null === $e['regle']) {
            $d = new \DateTimeImmutable($e['debut']);
            yield [$d, $d, new \DateTimeImmutable($e['fin'])];

            return;
        }
        $de = $du->modify('-'.self::MARGE);
        $a = $au->modify('+'.self::MARGE);
        $vus = [];
        for ($annee = (int) $de->format('Y'); $annee <= (int) $a->format('Y'); ++$annee) {
            foreach (Regle::occurrences($e['regle'], $annee) as [$debut, $fin]) {
                $cle = $debut->format('Y-m-d');
                if (isset($vus[$cle]) || $fin < $de || $debut > $a
                    || ($e['valide_du'] && $debut->format('Y-m-d') < $e['valide_du']) || ($e['valide_au'] && $debut->format('Y-m-d') > $e['valide_au'])) {
                    continue;
                }
                $vus[$cle] = true;
                yield [$debut, $debut, $fin];
            }
        }
    }
}
