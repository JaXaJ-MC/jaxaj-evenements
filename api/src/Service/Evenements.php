<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Lecture, validation et enregistrement des événements et de leurs exceptions. Tout ce qui est refusé
 * l'est par une \DomainException (réponse 422 avec le message).
 */
final class Evenements
{
    public const STATUTS = ['confirme', 'a_confirmer', 'annule'];
    public const NIVEAUX = ['full_patch', 'observateur', 'suiveur', 'support', 'famille', 'public'];

    public function __construct(private Connection $base) {}

    /** L'événement avec ses organisateurs et ses exceptions, ou null. */
    public function lire(string $id): ?array
    {
        $e = $this->base->fetchAssociative(
            'select e.*, l.nom as lieu_nom, l.commune as lieu_commune from evenement.evenement e left join evenement.lieu l on l.id = e.lieu_id where e.id = :i', ['i' => $id]);
        if (!$e) {
            return null;
        }

        return $this->representer($e);
    }

    /** @return list<array<string, mixed>> */
    public function liste(?string $q = null, ?string $organisateur = null): array
    {
        $lignes = $this->base->fetchAllAssociative(
            "select e.*, l.nom as lieu_nom, l.commune as lieu_commune from evenement.evenement e left join evenement.lieu l on l.id = e.lieu_id
             where (cast(:q as text) is null or annuaire.normaliser(e.titre) like '%' || annuaire.normaliser(cast(:q as text)) || '%')
               and (cast(:o as uuid) is null or exists (select 1 from evenement.organisateur o where o.evenement_id = e.id and o.entite_id = cast(:o as uuid)))
             order by coalesce(e.debut, e.valide_du), e.titre",
            ['q' => $q ?: null, 'o' => $organisateur ?: null]);

        return array_map(fn ($e) => $this->representer($e), $lignes);
    }

    private function representer(array $e): array
    {
        $id = $e['id'];
        $organisateurs = $this->base->fetchAllAssociative(
            "select o.entite_id as entite, o.principal,
                    coalesce((select nom from annuaire.organisation where id = o.entite_id), (select nom from annuaire.personne where id = o.entite_id)) as nom,
                    evenement.sous_type_de(o.entite_id) as \"sousType\", evenement.couleurs_de(o.entite_id) as couleurs
             from evenement.organisateur o where o.evenement_id = :i order by o.principal desc, 3", ['i' => $id]);

        return [
            'id' => $id, 'titre' => $e['titre'], 'description' => $e['description'],
            'debut' => $e['debut'], 'fin' => $e['fin'], 'regle' => $e['regle'], 'valideDu' => $e['valide_du'], 'valideAu' => $e['valide_au'],
            'mensuelle' => $e['regle'] ? Regle::estMensuelle($e['regle']) : false,
            'lieu' => $e['lieu_id'] ? ['id' => $e['lieu_id'], 'nom' => $e['lieu_nom'], 'commune' => $e['lieu_commune']] : null,
            'categorie' => $e['categorie'], 'statut' => $e['statut'], 'ouvertJusqua' => $e['ouvert_jusqua'], 'lienInscription' => $e['lien_inscription'],
            'organisateurs' => array_map(fn ($o) => ['entite' => $o['entite'], 'nom' => $o['nom'], 'sousType' => $o['sousType'], 'principal' => (bool) $o['principal']]
                + self::couleurs($o['couleurs']), $organisateurs),
            'exceptions' => $e['regle'] ? $this->base->fetchAllAssociative(
                'select id, jour, type, nouveau_debut as "nouveauDebut", nouvelle_fin as "nouvelleFin", titre, lieu_id as lieu, statut
                 from evenement.exception where evenement_id = :i order by jour', ['i' => $id]) : [],
            'source' => $e['source'], 'sourceId' => $e['source_id'],
        ];
    }

    /** @return array{couleurs: list<string>, couleurTexte: ?string, couleurLiseret: ?string} les couleurs lues dans l'annuaire (jsonb) */
    public static function couleurs(string $json): array
    {
        $c = json_decode($json, true) ?: [];

        return ['couleurs' => $c['couleurs'] ?? [], 'couleurTexte' => $c['texte'] ?? null, 'couleurLiseret' => $c['liseret'] ?? null];
    }

    /**
     * Crée ($id null) ou modifie un événement. En modification, les clés absentes de $d gardent leur
     * valeur ; pour passer d'un événement unique à une série (ou l'inverse), on donne `regle` et on
     * met `debut` et `fin` à null. `$origine` ([source, identifiant]) marque un événement importé.
     */
    public function enregistrer(?string $id, array $d, ?array $origine = null): string
    {
        if (null !== $id) {
            $actuel = $this->lire($id) ?? throw new \DomainException('Événement inconnu.');
            $d += [
                'titre' => $actuel['titre'], 'description' => $actuel['description'], 'debut' => $actuel['debut'], 'fin' => $actuel['fin'],
                'regle' => $actuel['regle'], 'valideDu' => $actuel['valideDu'], 'valideAu' => $actuel['valideAu'], 'lieu' => $actuel['lieu']['id'] ?? null,
                'categorie' => $actuel['categorie'], 'statut' => $actuel['statut'], 'ouvertJusqua' => $actuel['ouvertJusqua'],
                'lienInscription' => $actuel['lienInscription'],
                'organisateurs' => array_map(fn ($o) => ['entite' => $o['entite'], 'principal' => $o['principal']], $actuel['organisateurs']),
            ];
        }
        $v = $this->valider($d);
        $id ??= (string) Uuid::v7();
        $this->base->transactional(function () use ($id, $v, $d, $origine) {
            $champs = ['titre' => $v['titre'], 'description' => $v['description'], 'debut' => $v['debut'], 'fin' => $v['fin'], 'regle' => $v['regle'],
                'valide_du' => $v['valideDu'], 'valide_au' => $v['valideAu'], 'lieu_id' => $v['lieu'], 'categorie' => $v['categorie'],
                'statut' => $v['statut'], 'ouvert_jusqua' => $v['ouvertJusqua'], 'lien_inscription' => $v['lienInscription']];
            if ($this->base->fetchOne('select 1 from evenement.evenement where id = :i', ['i' => $id])) {
                $this->base->update('evenement.evenement', $champs, ['id' => $id]);
            } else {
                $this->base->insert('evenement.evenement', ['id' => $id] + $champs + ($origine ? ['source' => $origine[0], 'source_id' => $origine[1]] : []));
            }
            $this->base->delete('evenement.organisateur', ['evenement_id' => $id]);
            foreach ($v['organisateurs'] as $o) {
                $this->base->insert('evenement.organisateur', ['evenement_id' => $id, 'entite_id' => $o['entite'], 'principal' => $o['principal'] ? 'true' : 'false'],
                    ['principal' => \Doctrine\DBAL\ParameterType::STRING]);
            }
            // Une série qui devient un événement unique n'a plus d'exceptions.
            if (null === $v['regle']) {
                $this->base->delete('evenement.exception', ['evenement_id' => $id]);
            }
        });

        return $id;
    }

    public function supprimer(string $id): bool
    {
        return (bool) $this->base->delete('evenement.evenement', ['id' => $id]);
    }

    /** @return array<string, mixed> les valeurs vérifiées et normalisées */
    private function valider(array $d): array
    {
        $texte = fn (string $c, int $max) => '' === ($v = mb_substr(trim((string) ($d[$c] ?? '')), 0, $max)) ? null : $v;
        $titre = $texte('titre', 200) ?? throw new \DomainException('titre : le titre est obligatoire.');
        $regle = $texte('regle', 200);
        $debut = $this->date($d['debut'] ?? null, 'debut');
        $fin = $this->date($d['fin'] ?? null, 'fin');
        $valideDu = $this->date($d['valideDu'] ?? null, 'valideDu');
        $valideAu = $this->date($d['valideAu'] ?? null, 'valideAu');
        if (null !== $regle) {
            if (null !== $debut || null !== $fin) {
                throw new \DomainException('Une série a une règle, pas de dates : mettez debut et fin à null.');
            }
            if (null !== ($erreur = Regle::valider($regle))) {
                throw new \DomainException('regle : '.$erreur.'.');
            }
            if ($valideDu && $valideAu && $valideAu < $valideDu) {
                throw new \DomainException('La fin de validité précède son début.');
            }
        } else {
            if (null === $debut) {
                throw new \DomainException('debut : la date de début est obligatoire (ou une règle, pour une série).');
            }
            $fin ??= $debut;
            if ($fin < $debut) {
                throw new \DomainException('La fin précède le début.');
            }
            if (null !== $valideDu || null !== $valideAu) {
                throw new \DomainException('valideDu et valideAu bornent une série : un événement unique n\'en a pas.');
            }
        }
        $statut = $d['statut'] ?? 'confirme';
        $niveau = $d['ouvertJusqua'] ?? 'public';
        if (!in_array($statut, self::STATUTS, true)) {
            throw new \DomainException('statut : confirme, a_confirmer ou annule.');
        }
        if (!in_array($niveau, self::NIVEAUX, true)) {
            throw new \DomainException('ouvertJusqua : '.implode(', ', self::NIVEAUX).'.');
        }
        $lieu = $d['lieu'] ?? null;
        if (null !== $lieu && (!is_string($lieu) || !Uuid::isValid($lieu) || !$this->base->fetchOne('select 1 from evenement.lieu where id = :i', ['i' => $lieu]))) {
            throw new \DomainException('lieu : lieu inconnu.');
        }
        $categorie = $d['categorie'] ?? null;
        if (null !== $categorie && !$this->base->fetchOne('select 1 from evenement.categorie where code = :c', ['c' => (string) $categorie])) {
            throw new \DomainException('categorie : catégorie inconnue.');
        }
        $lien = $texte('lienInscription', 500);
        if (null !== $lien && !preg_match('#^https?://[^\s]+$#i', $lien)) {
            throw new \DomainException('lienInscription : une adresse commençant par http:// ou https://.');
        }
        $organisateurs = $this->organisateurs($d['organisateurs'] ?? []);
        if ('public' !== $niveau && !$this->base->fetchOne(
            "select 1 from annuaire.organisation where genre = 'association_jaxaj' and id = any (cast(:ids as uuid[]))",
            ['ids' => '{'.implode(',', array_column($organisateurs, 'entite')).'}'])) {
            throw new \DomainException('Seuls les événements de JaXaJ et de ses chapitres peuvent être réservés : ajoutez-en un comme organisateur, ou ouvrez l\'événement au public.');
        }

        return ['titre' => $titre, 'description' => $texte('description', 5000), 'debut' => $debut, 'fin' => null === $regle ? $fin : null,
            'regle' => $regle, 'valideDu' => $valideDu, 'valideAu' => $valideAu, 'lieu' => $lieu, 'categorie' => $categorie,
            'statut' => $statut, 'ouvertJusqua' => $niveau, 'lienInscription' => $lien, 'organisateurs' => $organisateurs];
    }

    /** @return list<array{entite: string, principal: bool}> au moins un, un seul principal */
    private function organisateurs(mixed $liste): array
    {
        if (!is_array($liste) || !$liste) {
            throw new \DomainException('organisateurs : au moins un club, une association ou un chapitre.');
        }
        $resultat = [];
        foreach ($liste as $o) {
            $entite = is_array($o) ? ($o['entite'] ?? null) : $o;
            if (!is_string($entite) || !Uuid::isValid($entite)) {
                throw new \DomainException('organisateurs : identifiants de clubs, d\'associations ou de chapitres attendus.');
            }
            if (!$this->base->fetchOne("select 1 from annuaire.organisation where id = :e union all select 1 from annuaire.personne where id = :e and type = 'structure' limit 1", ['e' => $entite])) {
                throw new \DomainException('organisateurs : seul un club, une association ou un chapitre JaXaJ peut organiser.');
            }
            $resultat[$entite] = ['entite' => $entite, 'principal' => is_array($o) && !empty($o['principal'])];
        }
        $resultat = array_values($resultat);
        $principaux = array_keys(array_filter($resultat, fn ($o) => $o['principal']));
        if (count($principaux) > 1) {
            throw new \DomainException('organisateurs : un seul organisateur principal.');
        }
        $resultat[$principaux[0] ?? 0]['principal'] = true;

        return $resultat;
    }

    private function date(mixed $v, string $champ): ?string
    {
        if (null === $v || '' === $v) {
            return null;
        }
        $d = is_string($v) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new \DomainException(sprintf('%s : date attendue au format AAAA-MM-JJ.', $champ));
        }

        return $v;
    }

    /** Ajoute une exception à une occurrence d'une série. @return string l'identifiant */
    public function ajouterException(string $evenement, array $d): string
    {
        $e = $this->lire($evenement) ?? throw new \DomainException('Événement inconnu.');
        if (null === $e['regle']) {
            throw new \DomainException('Les exceptions concernent les séries : un événement unique se modifie directement.');
        }
        $jour = $this->date($d['jour'] ?? null, 'jour') ?? throw new \DomainException('jour : le premier jour de l\'occurrence est obligatoire.');
        $annee = (int) substr($jour, 0, 4);
        if (!array_filter(Regle::occurrences($e['regle'], $annee), fn ($o) => $o[0]->format('Y-m-d') === $jour)) {
            throw new \DomainException('jour : ce n\'est pas le premier jour d\'une occurrence de la série.');
        }
        $type = $d['type'] ?? null;
        $nouveauDebut = $this->date($d['nouveauDebut'] ?? null, 'nouveauDebut');
        $nouvelleFin = $this->date($d['nouvelleFin'] ?? null, 'nouvelleFin') ?? $nouveauDebut;
        $titre = '' === ($t = trim((string) ($d['titre'] ?? ''))) ? null : mb_substr($t, 0, 200);
        $lieu = $d['lieu'] ?? null;
        $statut = $d['statut'] ?? null;
        match ($type) {
            'annulee' => null,
            'deplacee' => (null !== $nouveauDebut && $nouvelleFin >= $nouveauDebut) ? null
                : throw new \DomainException('deplacee : nouveauDebut est obligatoire, nouvelleFin ne le précède pas.'),
            'modifiee' => (null !== $titre || null !== $lieu || null !== $statut) ? null
                : throw new \DomainException('modifiee : indiquez ce qui change (titre, lieu, statut).'),
            default => throw new \DomainException('type : annulee, deplacee ou modifiee.'),
        };
        if (null !== $statut && !in_array($statut, self::STATUTS, true)) {
            throw new \DomainException('statut : confirme, a_confirmer ou annule.');
        }
        if (null !== $lieu && (!is_string($lieu) || !Uuid::isValid($lieu) || !$this->base->fetchOne('select 1 from evenement.lieu where id = :i', ['i' => $lieu]))) {
            throw new \DomainException('lieu : lieu inconnu.');
        }
        $id = (string) Uuid::v7();
        $this->base->transactional(fn () => $this->base->insert('evenement.exception', [
            'id' => $id, 'evenement_id' => $evenement, 'jour' => $jour, 'type' => $type,
            'nouveau_debut' => 'deplacee' === $type ? $nouveauDebut : null, 'nouvelle_fin' => 'deplacee' === $type ? $nouvelleFin : null,
            'titre' => 'modifiee' === $type ? $titre : null, 'lieu_id' => 'modifiee' === $type ? $lieu : null, 'statut' => 'modifiee' === $type ? $statut : null,
        ]));

        return $id;
    }

    public function retirerException(string $id): bool
    {
        return (bool) $this->base->delete('evenement.exception', ['id' => $id]);
    }
}
