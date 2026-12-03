<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Les calendriers : des filtres enregistrés (voir Occurrences pour leur sens), avec un titre et un
 * accès. Aujourd'hui un calendrier ne montre que les événements publics.
 */
final class Calendriers
{
    public function __construct(private Connection $base) {}

    /** @return list<array<string, mixed>> */
    public function liste(): array
    {
        return array_map($this->representer(...), $this->base->fetchAllAssociative('select * from evenement.calendrier order by titre'));
    }

    public function lire(string $id): ?array
    {
        $c = $this->base->fetchAssociative('select * from evenement.calendrier where id = :i', ['i' => $id]);

        return $c ? $this->representer($c) : null;
    }

    public function parSlug(string $slug): ?array
    {
        $c = $this->base->fetchAssociative('select * from evenement.calendrier where slug = :s', ['s' => $slug]);

        return $c ? $this->representer($c) : null;
    }

    private function representer(array $c): array
    {
        return ['id' => $c['id'], 'slug' => $c['slug'], 'titre' => $c['titre'], 'acces' => $c['acces'], 'jeton' => $c['jeton'],
            'definition' => json_decode($c['definition'], true) ?: new \stdClass()];
    }

    public function enregistrer(?string $id, array $d): string
    {
        if (null !== $id) {
            $actuel = $this->lire($id) ?? throw new \DomainException('Calendrier inconnu.');
            $d += ['slug' => $actuel['slug'], 'titre' => $actuel['titre'], 'acces' => $actuel['acces'], 'definition' => (array) $actuel['definition']];
        }
        $slug = (string) ($d['slug'] ?? '');
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
            throw new \DomainException('slug : lettres minuscules, chiffres et tirets (par exemple « clubs-jokers »).');
        }
        $titre = mb_substr(trim((string) ($d['titre'] ?? '')), 0, 150);
        if ('' === $titre) {
            throw new \DomainException('titre : le titre est obligatoire.');
        }
        $acces = $d['acces'] ?? 'public';
        if (!in_array($acces, ['public', 'lien'], true)) {
            throw new \DomainException('acces : public (adresse ouverte) ou lien (adresse avec un secret).');
        }
        $definition = $this->definition($d['definition'] ?? []);
        if (isset($definition['niveau']) && 'lien' !== $acces) {
            throw new \DomainException('Un calendrier public ne montre que des événements publics : pour des événements réservés, choisissez l\'accès par lien secret.');
        }
        $id ??= (string) Uuid::v7();
        $jeton = 'lien' === $acces ? ($this->base->fetchOne('select jeton from evenement.calendrier where id = :i', ['i' => $id]) ?: bin2hex(random_bytes(16))) : null;
        $this->base->transactional(function () use ($id, $slug, $titre, $definition, $acces, $jeton) {
            $champs = ['slug' => $slug, 'titre' => $titre, 'definition' => json_encode($definition, JSON_UNESCAPED_UNICODE), 'acces' => $acces, 'jeton' => $jeton];
            if ($this->base->fetchOne('select 1 from evenement.calendrier where id = :i', ['i' => $id])) {
                $this->base->update('evenement.calendrier', $champs, ['id' => $id]);
            } else {
                $this->base->insert('evenement.calendrier', ['id' => $id] + $champs);
            }
        });

        return $id;
    }

    public function supprimer(string $id): bool
    {
        return (bool) $this->base->delete('evenement.calendrier', ['id' => $id]);
    }

    /** @return array<string, mixed> la définition vérifiée : seuls les critères connus, sans doublon */
    private function definition(mixed $d): array
    {
        if (!is_array($d)) {
            throw new \DomainException('definition : un objet est attendu.');
        }
        if ($inconnus = array_diff(array_keys($d), ['organisateurs', 'groupes', 'sousTypes', 'categories', 'niveau', 'sansMensuels'])) {
            throw new \DomainException('definition : critère inconnu « '.reset($inconnus).' » (organisateurs, groupes, sousTypes, categories, niveau, sansMensuels).');
        }
        $uuids = fn (array $l, string $quoi) => array_values(array_unique(array_map(
            fn ($x) => is_string($x) && Uuid::isValid($x) ? $x : throw new \DomainException("definition : $quoi : identifiants attendus."), $l)));
        $r = [];
        if (!empty($d['organisateurs'])) {
            $organisateurs = [];
            foreach ((array) $d['organisateurs'] as $o) {
                $id = is_array($o) ? ($o['id'] ?? null) : $o;
                if (!is_string($id) || !Uuid::isValid($id)) {
                    throw new \DomainException('definition : organisateurs : identifiants attendus.');
                }
                $organisateurs[$id] = ['id' => $id, 'descendants' => is_array($o) && !empty($o['descendants'])];
            }
            $r['organisateurs'] = array_values($organisateurs);
        }
        if (!empty($d['groupes'])) {
            $r['groupes'] = $uuids((array) $d['groupes'], 'groupes');
        }
        if (!empty($d['sousTypes'])) {
            $types = array_values(array_unique((array) $d['sousTypes']));
            if (array_diff($types, ['club_moto', 'association', 'autre'])) {
                throw new \DomainException('definition : sousTypes : club_moto, association ou autre.');
            }
            $r['sousTypes'] = $types;
        }
        if (array_key_exists('sansMensuels', $d) && !is_bool($d['sansMensuels'])) {
            throw new \DomainException('definition : sansMensuels : true ou false.');
        }
        if (!empty($d['sansMensuels'])) {
            $r['sansMensuels'] = true;
        }
        if (!empty($d['niveau']) && 'public' !== $d['niveau']) {
            if (!in_array($d['niveau'], Evenements::NIVEAUX, true)) {
                throw new \DomainException('definition : niveau : '.implode(', ', Evenements::NIVEAUX).'.');
            }
            $r['niveau'] = $d['niveau'];
        }
        if (!empty($d['categories'])) {
            $codes = array_values(array_unique(array_map('strval', (array) $d['categories'])));
            $connus = $this->base->fetchFirstColumn('select code from evenement.categorie');
            if ($inconnue = array_diff($codes, $connus)) {
                throw new \DomainException('definition : categories : catégorie inconnue « '.reset($inconnue).' ».');
            }
            $r['categories'] = $codes;
        }

        return $r;
    }
}
