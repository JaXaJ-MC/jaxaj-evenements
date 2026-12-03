# Événements JaXaJ MC

Les événements du club et de la région : qui les organise, où, quand, de façon unique ou récurrente, et des **calendriers** (des filtres enregistrés) à partager : les deux chapitres JaXaJ ouverts au public, toutes les associations qui dépendent du Béarn, tous les clubs de l'alliance Jokers…

Symfony 7.4 LTS, PHP 8.4, PostgreSQL (schéma `evenement`, à côté de l'annuaire de `jaxaj-membres`). Les jetons sont ceux de l'appli comptes (`jaxaj-comptes`) ; l'application n'a ni comptes ni mots de passe à elle.

- `docs/conception.md` : la conception, les décisions prises et ce qui reste.
- `docs/regles-metier.md` : événements, séries, exceptions, calendriers, partie publique.
- `sql/01_schema.sql`, `sql/02_reference.sql` : le schéma `evenement` et ses catégories ; `sql/migrations/` : évolutions d'une base existante.
- `api/` : l'API.

## Organisateurs, arbre et groupes

Un organisateur est une entité de l'annuaire : un chapitre JaXaJ ou la mère (organisations), un club ou une association (fiches de type « structure »). L'arbre « dépend de » et les groupes (alliances) de l'annuaire servent à définir les calendriers ; cette application ne fait que les lire.

## API

Toutes les routes `/api` demandent un jeton avec le droit `evenements:admin`. Le détail des champs est dans les commentaires des contrôleurs.

| Route | Rôle |
|---|---|
| `GET/POST /api/evenements`, `GET/PATCH/DELETE /api/evenements/{id}` | événements uniques (`debut`, `fin`) ou séries (`regle`), organisateurs, lieu, catégorie, statut, niveau d'accès, lien d'inscription |
| `POST /api/evenements/{id}/exceptions`, `DELETE /api/exceptions/{id}` | une occurrence d'une série annulée, déplacée ou modifiée |
| `GET /api/occurrences?du=&au=` (ou `annee=`) | les occurrences de la période, réservées comprises |
| `GET/POST /api/lieux`, `PATCH/DELETE /api/lieux/{id}` | lieux réutilisables |
| `GET /api/categories` | catégories |
| `GET/POST /api/calendriers`, `GET/PATCH/DELETE /api/calendriers/{id}` | calendriers (filtres enregistrés) |
| `GET /api/calendriers/{id}/occurrences?du=&au=` | ce que montre un calendrier |
| `GET /public/calendriers` | les calendriers publics |
| `GET /public/calendriers/{slug}/occurrences?du=&au=` (ou `annee=`, `jeton=`) | les occurrences d'un calendrier, **sans connexion**, événements ouverts à tous seulement |

Règles refusées : 422 avec le message ; doublons et références : 409.

## Déploiement

Une poussée sur `main` lance les tests sur GitHub, puis `jaxaj-deployer evenements` sur la Dédibox (voir `infra-dedibox`). L'API est servie sous `https://jaxaj.maxo2.eu/evenements/`, la partie publique sous `/evenements/public/`. Le rôle PostgreSQL `evenements` ne lit de l'annuaire que ce qui n'est pas personnel : ni dates de naissance, ni coordonnées, ni adhésions.

## Développement et tests

```sh
cd api
composer install
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres bin/preparer-tests   # base evenements_test : annuaire de ../../jaxaj-membres, puis ce schéma
php bin/phpunit
```

Les tests fabriquent des jetons avec une paire de clés propre aux tests ; chaque test est annulé à la fin. Il faut le dépôt `jaxaj-membres` à côté de celui-ci (variable `MEMBRES` pour un autre emplacement).

## À faire

- Import de la feuille Google, avec une file « à relire ».
- L'image annuelle du calendrier (`calendrier-annuel`) lue depuis `/public/calendriers/…` au lieu de la feuille.
- Écrans de saisie dans `jaxaj-gestion`.
- Niveaux d'accès pour les événements réservés (le niveau d'un visiteur se déduit de ses adhésions), flux iCal, page web, liens d'inscription puis inscriptions.
- L'application n'utilise pas Doctrine ORM ni API Platform, repris du squelette des membres : à alléger.
