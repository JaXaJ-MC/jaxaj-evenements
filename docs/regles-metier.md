# Règles métier

Ce que fait l'application, et où ça vit dans le code. La conception générale est dans `conception.md`.

## Événements

Un événement est **unique** (`debut` et `fin`, la fin incluse ; sans `regle`) ou une **série** (une `regle` de récurrence, sans dates ; `valideDu` et `valideAu` la bornent). On passe de l'un à l'autre en donnant `regle` et en mettant `debut` et `fin` à `null`. Service `Evenements`.

Il a un titre, une description, un lieu (table des lieux), une catégorie, un statut (`confirme`, `a_confirmer`, `annule`), un lien d'inscription (`http` ou `https`) et un ou plusieurs **organisateurs**, dont un principal : des chapitres JaXaJ, des clubs, des associations de l'annuaire. Les champs d'heure sont prévus dans la base et pas encore utilisés.

**Niveau d'accès** (`ouvertJusqua`) : de `full_patch` (les full patch seulement) à `public`. Seuls les événements de JaXaJ et de ses chapitres peuvent être réservés : un événement dont aucun organisateur n'est une organisation JaXaJ est refusé s'il n'est pas public. Les calendriers publics ne montrent que les événements publics.

## La grammaire des règles

Reprise à l'identique de la feuille du calendrier (`Service/Regle`) : une date (`2027-03-13`, `13/03/2027`, `13 mars`), une période (`2027-09-10..2027-09-12`, `10/04 au 11/04`), un rythme mensuel (`2e vendredi`, `dernier vendredi sauf juillet, août`, `chaque mardi`), un jour de l'année (`dernier samedi de janvier`, `1er samedi d'avril`), un week-end (`2e week-end de janvier`, compté à partir du samedi). Une date sans année et une règle valent pour toutes les années. Une période de plus d'un an est refusée.

## Couleurs des organisateurs

Chaque organisateur est rendu avec ses couleurs, lues dans l'annuaire (`evenement.couleurs_de`) : `couleurs` (la principale, puis des bandes) et `couleurTexte`. Une structure sans couleur propre prend celles de la première structure dont elle dépend qui en a ; sans couleur dans toute la chaîne, la liste est vide et c'est l'affichage qui choisit. Elles sont dans les événements, dans les occurrences et dans la partie publique. Elles se règlent sur la fiche de l'organisateur (application des membres), pas ici.

## Occurrences et exceptions

Les occurrences d'une série se **calculent à la demande**, pour la période demandée (`Service/Occurrences`) : rien n'est stocké pour des années. Une **exception** vise une occurrence, repérée par son premier jour, qui doit exister dans la série :

- `annulee` : l'occurrence reste dans le résultat avec le statut `annule`, pour que les consommateurs choisissent de la montrer ou non ;
- `deplacee` : nouvelles dates ; retrouvée à sa nouvelle date même si l'ancienne est hors période, à trois mois près ;
- `modifiee` : le titre, le lieu ou le statut donnés remplacent ceux de la série pour cette occurrence.

Une exception par occurrence ; retirer l'exception rétablit l'occurrence.

## Calendriers

Un calendrier (`slug`, `titre`, `acces`, `definition`) est un **filtre enregistré** (`Service/Calendriers`, `Service/Correspondance`). Les critères d'un même type s'additionnent (OU), les types se combinent (ET) :

- `organisateurs` : `[{ id, descendants }]` : l'un des organisateurs est cette entité, ou, avec `descendants`, en descend à toute profondeur dans l'arbre « dépend de » de l'annuaire ;
- `groupes` : l'un des organisateurs appartient au groupe **à la date de l'occurrence** (un club entré dans l'alliance en juin n'y est pas en mars) ;
- `sousTypes` : `club_moto`, `association`, `autre` ; celui d'une fiche structure est le sien, la mère et les chapitres JaXaJ sont des clubs moto, Productions une association ;
- `categories` : codes de catégories.

- `sansMensuels` : `true` écarte les séries à rythme mensuel (`2e vendredi`, `chaque mardi`…), par exemple les ouvertures mensuelles ; les événements uniques et les dates annuelles restent. Faux ou absent : sans effet.
- `niveau` : le niveau de la personne servie, de `famille` à `full_patch` : on garde les événements ouverts jusqu'à ce niveau ou plus largement (un calendrier `support` montre les événements réservés aux supports, à la famille, et les publics ; `full_patch` montre tout). Absent : `public`, les événements publics seuls.

Un calendrier sans `niveau` ne montre que des événements publics ; un `niveau` réservé n'est accepté que sur un calendrier **par lien secret** (refusé en 422 sur un accès public, y compris en changeant l'accès), et la partie publique l'ignore pour un accès public. Pour un chapitre qui veut une adresse pour tout et une adresse pour le public : deux calendriers du même organisateur, l'un par lien avec `niveau: full_patch`, l'autre public.

L'accès d'un calendrier est `public` (adresse ouverte, listé) ou `lien` (adresse avec un secret `jeton`, absent de la liste ; sans le secret, le calendrier n'existe pas : 404).

## Partie publique

`/public/…` n'a pas de connexion. Elle ne donne ni le niveau d'accès, ni le jour d'origine d'une occurrence de série. Les réponses sont mises en cache cinq minutes pour un calendrier public, jamais pour un calendrier par lien.

## Droits

Aujourd'hui un seul : `evenements:admin`, qui donne tout. Les comptes qui créent des événements pour leur organisation viendront plus tard, avec un droit limité à une entité.
