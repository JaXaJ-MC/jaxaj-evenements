# API membres JaXaJ MC

Symfony 7.4 LTS, API Platform 5, Doctrine ORM, PHP 8.4. Les tables sont définies par `../sql/` : Doctrine les lit, il ne les crée pas. Documentation interactive : `/api/docs`.

## Authentification

L'API vérifie le JWT délivré par l'appli comptes (`jaxaj-comptes`), avec la clé publique de celle-ci (`JWT_PUBLIC_KEY`, par défaut `config/jwt/comptes-public.pem`), sans l'appeler. Elle n'a ni comptes ni mots de passe à elle. En-tête : `Authorization: Bearer <jwt>`.

## Droits

| Droit (dans le JWT) | Permet |
|---|---|
| `membres:admin` | tout |
| `membres:gestion[:asso]` | les trois capacités suivantes |
| `membres:inscription[:asso]` | créer des fiches et de nouvelles adhésions |
| `membres:historique[:asso]` | corriger adhésions, niveaux, exemptions et rôles ; calculer les cotisations |
| `membres:tresorerie[:asso]` | encaisser, créer des cotisations |
| `membres:accueil[:asso]` | à l'entrée : chercher dans tout le monde, inscrire une personne, la faire adhérer comme public |

Une capacité limitée à des associations ne montre que les personnes qui ont ou ont eu une adhésion ou un rôle dans ces associations, avec leur détail et leur historique. Le détail complet est dans `../docs/droits.md`.

## Ressources

| Chemin | Opérations | Remarques |
|---|---|---|
| `/api/personnes` | liste, lecture, création, modification | `?q=` : mots cherchés dans nom, prénom et surnom, sans accents ni majuscules ; adresse principale, téléphone et e-mail intégrés à la fiche ; `type` (personne, artiste, structure), `sousType` et `dependDe` (structures seulement), `statut` (actif, disparu) et `disparuLe` ; `detail: true` quand les coordonnées sont visibles |
| `/api/liste` | lecture | `?mois=AAAA-MM` (mois en cours par défaut) : les personnes visibles, triées par nom, avec leur adhésion principale du mois, toutes leurs adhésions du mois, l'état de la cotisation (`aucune_adhesion`, `a_payer`, `partiel`, `paye`, `gratuit`, `sans_tarif`), le montant dû, la date de la dernière cotisation réglée, le premier passage full patch, les rôles en cours, le type, le statut et la complétude de la fiche (voir `../docs/regles-metier.md`) |
| `/api/personnes/{id}/paiement-mois` | création | `{"mois": "AAAA-MM", "moyen": "especes"}` : crée si besoin la cotisation du mois au tarif en vigueur sur l'adhésion principale, puis enregistre le paiement du reste dû ; refusé si déjà réglée |
| `/api/personnes/{id}/cotisations` | lecture | les cotisations de la personne avec ce qui est réglé (`regle`, `aJour`), si elles sont calculées (`calculee`) ou réglées par un paiement « Historique reconstitué » (`historique`) |
| `/api/personnes/{id}/cotisations/calcul` | création | `{"regleesJusquau": "AAAA-MM-JJ", "simuler": true}` : calcule les cotisations d'après les adhésions et les tarifs ; administration ou capacité « historique » ; voir `../docs/regles-metier.md` |
| `/api/personnes/{id}/completude` | lecture | `{"manquants": ["telephone"], "total": 8}` : ce qui manque à la fiche |
| `/api/personnes/{id}/fusion` | création | `{"absorber": uuid}` : fusionne l'autre fiche dans celle-ci (administration) |
| `/api/structures` | lecture | l'arbre « dépend de » : organisations et fiches de structures avec leur parent, leur sous-type et leur statut |
| `/api/personnes/{id}/famille` | lecture | les liens famille d'une personne, dans les deux sens (avec le détail de la fiche) ; `POST /api/liens-famille` `{"personne", "membre", "nature"}` et `DELETE /api/liens-famille/{id}` |
| `/api/groupes` | lecture, écriture | les groupes (alliances) avec leurs membres et leurs dates ; `POST /api/groupes`, `PATCH` et `DELETE /api/groupes/{id}`, `POST /api/groupes/{id}/membres` `{"entites": [...], "debut", "fin"}`, `PATCH` et `DELETE /api/appartenances/{id}` ; écriture réservée à l'administration |
| `/api/doublons` | lecture | groupes de fiches qui se ressemblent (administration) ; `POST /api/doublons/ecarter` `{"ids": [...]}` : ce ne sont pas des doublons |
| `/api/homonymes` | lecture | `?nom=&prenom=` : nombre de fiches de même nom, et celles que l'utilisateur voit, avant de créer une fiche |
| `/api/personnes/{id}/acces` | lecture | `?jour=AAAA-MM-JJ&association=<uuid>` : a-t-elle une cotisation réglée ou gratuite ce jour-là ? |
| `/api/adhesions` | liste, lecture, création, modification, suppression | `?membre=`, `?association=` ; `debut` et `fin` inclus, fin vide = en cours ; `exemption` : motif d'exemption de cotisation ; la catégorie doit être du volet de l'association (422) ; chevauchement refusé avec le nom de l'adhésion en conflit (422) ; suppression réservée à l'administration, refusée si l'adhésion a des cotisations |
| `/api/adhesions/{id}/changement` | création | `{"categorie": "full_patch", "date": "AAAA-MM-JJ"}` : change de niveau, en close l'adhésion la veille et ouvre la nouvelle à la date, même association, en une transaction |
| `/api/roles` | liste, lecture, création, modification, suppression | rôle d'une personne dans une organisation (president, vice_president, tresorier, vice_tresorier, secretaire, sergent_armes, chef_de_file, representant) sur une période ; `?personne=`, `?organisation=` ; un seul titulaire à la fois par organisation, sauf « representant » (422, le message nomme le titulaire en place) ; fin de mandat par `fin` ; suppression réservée à l'administration |
| `/api/cotisations` | liste, lecture, création | `?adhesion=`, `?membre=` ; sans `fin`, couvre le mois ; sans `montant`, le tarif en vigueur s'applique |
| `/api/organisations` | liste, lecture | associations JaXaJ (avec leur volet), clubs… ; `dependDe` : l'entité dont l'organisation dépend ; `PATCH /api/organisations/{id}/depend-de` `{"dependDe": uuid ou null}` (administration, sans boucle) |
| `/api/categories` | liste, lecture | catégories avec leur volet (club, evenementiel) et leur mode de cotisation |
| `/api/tarifs` | liste, lecture, création, modification, suppression | écriture réservée à l'administration ; `typeFiche` facultatif ; 0 € = gratuit ; refus (409) si deux tarifs se chevauchent, suppression refusée s'il a servi à une cotisation |

Formats : JSON-LD (`application/ld+json`) ou JSON (`application/json`) ; modification partielle en `application/merge-patch+json`.

Les règles garanties par PostgreSQL (périodes qui se chevauchent, doublons) répondent 409, les règles métier 422 (tarif introuvable, chevauchement d'adhésions ou de rôles, catégorie d'un autre volet, par exemple). Les listes (personnes, adhésions, cotisations, rôles) ne contiennent que ce que l'utilisateur a le droit de voir.

## Tests

```sh
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres bin/preparer-tests   # clés de test et base membres_test
php bin/phpunit
```

Les tests fabriquent des jetons avec une paire de clés propre aux tests ; chaque test est annulé à la fin.
