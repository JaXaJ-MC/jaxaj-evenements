# Calendrier des événements : conception

Statut : **conception validée** (3 et 4 décembre 2026), mise en œuvre commencée le 5 décembre : l'application existe en local avec le schéma, les événements uniques et en série, les exceptions, les lieux, les calendriers et la partie publique (voir `../README.md` pour ce qui reste). L'image annuelle actuelle est dans `calendrier-annuel`.

## Objectif, par étapes

- **Court terme** : un calendrier assez complet des événements de la région, avec qui les organise, où, de façon récurrente ou non ; et pouvoir en partager plusieurs versions, chacune avec ses informations (les deux chapitres JaXaJ ouverts au public, toutes les associations du Béarn, celles d'Euskadi, tous les MC de la région…). La saisie est faite par l'administration et les chapitres, qui collectent l'information.
- **Moyen terme** : des liens d'inscription sur les événements, puis des comptes qui créent des événements, puis des comptes qui s'inscrivent à des événements (un calendrier des inscriptions).
- **Long terme** : un plan de route pour les chefs de file d'un déplacement (heures de départ et d'arrivée prévues, kilomètres, lieux des nuits, étapes). Pas construit maintenant, mais le modèle ne doit pas l'empêcher.

## Principes

1. **Les événements existent une seule fois**, dans une base. Un **calendrier** est un *filtre enregistré* (quels organisateurs, quels niveaux d'accès, quelles catégories) avec un titre, un public et un format de sortie. Ajouter un calendrier est une donnée, pas du code.
2. **Les règles d'accès se gardent côté serveur.** Un calendrier public ne peut jamais montrer un événement qui ne l'est pas, quelle que soit la façon de le demander. C'est le principe déjà appliqué aux membres.
3. **L'annuaire des membres est le référentiel** des organisateurs et des personnes. On ne recrée pas une seconde liste de clubs.
4. **Les comptes existants servent** (`jaxaj-comptes`) : le jeton dit qui est connecté et ses droits.

## Les organisateurs : un arbre « dépend de »

Un organisateur est une **entité** de l'annuaire (`annuaire.entite`) : un chapitre JaXaJ (une organisation) ou un club ou une association (une fiche de type « structure »). On garde les fiches « structure » telles quelles, sans les convertir en organisations : tout ce qui existe (complétude, doublons, statut « n'existe plus ») continue de marcher.

Chaque club ou association porte une relation **« dépend de »** vers une autre entité : en général une association dépend d'un MC, et un MC dépend d'un MC au-dessus de lui. Les chapitres JaXaJ dépendent de la mère (`organisation.parent_id`), et la mère elle-même peut dépendre d'un MC au-dessus d'elle : « dépend de » vise indifféremment une organisation ou une fiche de club. L'ensemble forme un arbre, sans boucle (refusée à la saisie, à travers les deux tables) ; une entité sans parent est un sommet. « La région » est toute la forêt, sans filtre.

Un calendrier peut demander **tout ce qui descend de** un organisateur : par exemple tout ce qui descend de JaXaJ MC Béarn, à toute profondeur, lui compris.

Les fiches « structure » ont aussi un **sous-type** : club moto, association, autre. Il sert à distinguer « tous les MC » de « toutes les associations » dans un calendrier.

## Les événements

| Champ | Contenu |
|---|---|
| titre, description | texte |
| début, fin | des **dates** (un événement peut durer plusieurs jours) ; des champs d'heure prévus mais vides pour plus tard |
| lieu | une entrée de la table des **lieux** (nom, commune, département, pays, coordonnées facultatives), réutilisable |
| organisateurs | un ou plusieurs ; l'un est principal et donne la couleur dans l'image |
| catégorie | concert, rassemblement, sortie, réunion… (à préciser à l'usage) |
| statut | confirmé, à confirmer, annulé |
| ouvert jusqu'à | le niveau d'accès (voir plus bas) |
| lien d'inscription | une adresse, étape suivante |
| identifiant | stable, pour qu'une autre application (inscriptions, plan de route) puisse y renvoyer |

### Récurrence et exceptions

Une récurrence est une **règle**, dans la grammaire déjà utilisée par la feuille (« 2e vendredi », « dernier vendredi sauf juillet, août », « chaque mardi », « dernier samedi de janvier », « 2e week-end de janvier »). Les occurrences se **calculent à la demande**, dans la période demandée : on ne stocke rien pour des années.

Une **exception** vise une occurrence précise, repérée par sa date, et dit : annulée, déplacée à telle date, ou modifiée (titre, lieu, statut). Le reste de la série ne bouge pas.

## Les niveaux d'accès

Les événements de JaXaJ et de ses chapitres peuvent être réservés ; ceux des autres organisateurs sont **toujours publics**. Les niveaux forment une échelle ordonnée, du plus restreint au plus large :

| Rang | Niveau | Qui le voit |
|---|---|---|
| 1 | full patch | les full patch |
| 2 | observateur | + les observateurs |
| 3 | suiveur | + les suiveurs |
| 4 | support | + les supports |
| 5 | famille | + la famille des membres |
| 6 | public | tout le monde |

Un événement « ouvert jusqu'à » un rang est vu de tout visiteur dont le niveau est au moins ce rang.

Le **niveau d'un visiteur** se déduit de son compte, donc de sa fiche :

- **full patch, observateur, suiveur, support** : l'adhésion du club en cours, **toutes associations du club confondues** (un full patch du Béarn voit les événements réservés aux full patch d'Euskadi). Avec plusieurs adhésions, le niveau le plus élevé compte ;
- **famille** : un **lien vers un membre**, à créer sur la fiche, vers un membre du club dont l'adhésion est en cours. Sans ce lien, la personne est un support ponctuel classique, c'est-à-dire du public ;
- **public** : tout le reste, y compris sans compte.

Conséquence pour le partage : un calendrier qui contient du non-public demande d'être connecté. Pour s'abonner depuis un téléphone, qui ne peut pas se connecter, il faudra un **lien secret personnel**, révocable, qui ne montre que ce que le niveau de la personne permet. L'image d'un niveau non public ne peut être protégée que par un lien secret : si elle est transférée, le secret saute. Les premières versions ne montrent que du public ; ce point sera tranché quand on y arrivera.

## Les calendriers

Un calendrier enregistre :

- **les organisateurs** retenus, chacun éventuellement avec « et tout ce qui en descend » ;
- **les groupes** : « les organisateurs qui appartiennent à tel groupe » (par exemple les clubs Jokers), à la date de l'événement ;
- **les sous-types** (club moto, association) ;
- **le niveau le plus bas visible** (public, ou jusqu'où descendre pour un calendrier interne) ;
- les catégories, la période, le titre et les couleurs ;
- **l'accès** : public, ou par lien secret.

Les exemples de départ, à affiner à mesure que les événements seront saisis : les événements ouverts au public des deux chapitres JaXaJ ; toutes les associations qui descendent de JaXaJ MC Béarn ; celles qui descendent de JaXaJ MC Euskadi ; tous les MC de la région ; un calendrier interne par niveau. La liste se construira au fur et à mesure, parce qu'elle n'est pas encore claire : les calendriers sont donc des données modifiables, pas des fichiers de configuration.

## Les sorties, dans l'ordre

1. **L'image annuelle** (PNG, SVG), déjà en place. Son rendu est conservé, mais elle lit la base et la définition d'un calendrier plutôt que la feuille.
2. **Une page web** du calendrier, avec les liens d'inscription : une image n'est pas cliquable, donc les liens demandent cette page (ou un code QR sur l'image).
3. **Un flux iCal**, pour s'abonner depuis un téléphone ou Google Agenda, public ou par lien personnel.
4. **Les inscriptions** par des comptes, avec un calendrier des inscriptions.

## La feuille Google reste une source de saisie

Colonnes actuelles : `quand`, `libellé`, `organisateur`, `couleur`. On ajoute une colonne **`id`**, stable, qui permet de reconnaître une ligne après modification.

Un import périodique lit la feuille et met les différences dans une **file « à relire »** : ligne nouvelle, modifiée ou disparue. Quelqu'un les accepte ou les refuse ; rien n'écrase silencieusement ce qui a été corrigé dans l'appli. L'organisateur de la feuille (un nom) est rapproché d'une entité de l'annuaire par une table de correspondance, remplie la première fois. Les exceptions (annulé, déplacé) ne se saisissent que dans l'appli.

## Les droits

Phase 1 : l'administration saisit tout. Plus tard, un droit propre au calendrier, limité à un organisateur (« peut créer et modifier les événements de cet organisateur »), pour les comptes qui créent des événements. Les inscriptions auront leur propre règle.

## Plan de route (long terme)

Un événement pourra avoir des **étapes** (jour, lieu de départ, heure de départ, lieu d'arrivée, heure prévue, kilomètres, lieu de la nuit), visibles seulement des personnes qui tiennent le rôle de chef de file (rôle déjà présent dans l'annuaire). On ne le construit pas ; on garde l'identifiant stable des événements, les champs d'heure, et la table des lieux, qui servira aux départs, arrivées et nuits.

## Architecture proposée

- Une **nouvelle application** de la même famille que `jaxaj-membres` et `jaxaj-comptes` : Symfony, API Platform, PostgreSQL (un schéma `evenement` dans la même base), jetons de l'appli comptes. Elle s'appelle **`jaxaj-evenements`** et porte aussi, à terme, les inscriptions : une inscription est un lien entre un compte et un événement de sa base.
- Le calendrier actuel en Node devient un **client** de cette API : il garde son rendu d'image, la source change.
- Côté **membres**, quatre ajouts, **faits les 3 et 4 décembre 2026** :
  1. la relation **« dépend de »** sur les fiches de type structure, avec refus des boucles ;
  2. le **sous-type** des structures (club moto, association, autre) ;
  3. le **lien famille** entre une personne et un membre ;
  4. les **groupes** (alliances) : un regroupement daté de clubs, d'associations et de chapitres, hors de l'arbre, qui sert de filtre. L'alliance des clubs Jokers est livrée avec JaXaJ MC et ses chapitres.

  Reste à faire, avec le calendrier : que l'API des membres donne le **niveau courant** d'une personne, que le calendrier utilise.

## Décisions prises

- Saisie par l'administration et les chapitres ; pas de compte d'organisateur extérieur pour l'instant.
- Niveaux réservés seulement pour JaXaJ et ses chapitres ; échelle ordonnée de full patch à public.
- Le niveau full patch (et les autres) vaut pour toutes les associations du club.
- La famille se reconnaît par un lien vers un membre.
- Récurrence avec exceptions.
- Dates seules au départ, heures et plan de route gardés en tête.
- Lieux : une table réutilisable.
- « Dépend de » : un arbre (association, MC, MC au-dessus), renseigné sur la fiche.
- La feuille reste une source, avec une colonne `id` et une file « à relire ».
- L'image d'abord, puis la page web et les liens d'inscription, puis les inscriptions.
- Les calendriers à produire se définissent au fur et à mesure.
- Les clubs Jokers forment un groupe, pas une organisation : l'alliance n'organise rien en son nom. Son événement annuel, tenu à tour de rôle par un chapitre ou un pays, a ce chapitre ou ce pays pour organisateur. Un calendrier « clubs Jokers » filtre sur l'appartenance au groupe ; marquer l'événement annuel de l'alliance (catégorie ou étiquette sur l'événement) se décidera avec le modèle des événements.
- « Le Béarn » désigne tout ce qui descend de JaXaJ MC Béarn dans l'arbre.
- Le lien famille pointe vers n'importe quel membre du club dont l'adhésion est en cours, quel que soit son niveau.
- La nouvelle application s'appelle `jaxaj-evenements` (API sous `/evenements/`, schéma `evenement`) et porte les événements, les calendriers et, à terme, les inscriptions. Le dépôt actuel `calendrier-annuel` garde son nom : il continue de produire l'image de l'année, à partir de la nouvelle application.

## À confirmer

- La création du dépôt `jaxaj-evenements` sur GitHub, qui demandera l'accord explicite de l'administration le moment venu.
