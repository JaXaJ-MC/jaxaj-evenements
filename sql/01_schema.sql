-- Événements du club et de la région : schéma `evenement`.
--
-- Les organisateurs sont des entités de l'annuaire (jaxaj-membres) : un chapitre JaXaJ, un club, une
-- association. L'arbre « dépend de » et les groupes (alliances) de l'annuaire servent à définir des
-- calendriers. Une application est seule à écrire dans ses tables ; celle-ci ne fait que lire
-- l'annuaire (voir installation/etapes/50-postgresql.sh dans infra-dedibox pour les droits).

create schema evenement;

-- Lieux réutilisables : une salle, une commune, plus tard un point de départ ou une étape.
create table evenement.lieu (
  id          uuid primary key default gen_random_uuid(),
  nom         text not null,
  commune     text,
  departement text,
  pays        char(2) not null default 'FR' check (pays ~ '^[A-Z]{2}$'),  -- ISO 3166-1
  latitude    numeric(9, 6),
  longitude   numeric(9, 6),
  google_place_id text,  -- identifiant Google Maps (place_id), seule donnée de Google conservée
  cree_le     timestamptz not null default now(),
  modifie_le  timestamptz not null default now(),
  check ((latitude is null) = (longitude is null))
);

create table evenement.categorie (
  code    text primary key,
  libelle text not null,
  ordre   int not null
);

-- Un événement est soit unique (début et fin, sans règle), soit une série (une règle de récurrence,
-- sans dates ; valide_du et valide_au bornent la série si besoin). La règle suit la grammaire de la
-- feuille : « 2e vendredi », « dernier vendredi sauf juillet, août », « chaque mardi »,
-- « dernier samedi de janvier », « 2e week-end de janvier », « 13 mars », « 10/04 au 11/04 ».
create table evenement.evenement (
  id               uuid primary key default gen_random_uuid(),
  titre            text not null,
  description      text,
  debut            date,   -- événement unique : premier jour
  fin              date,   -- événement unique : dernier jour, inclus
  regle            text,   -- série : règle de récurrence
  valide_du        date,   -- série : première date possible
  valide_au        date,   -- série : dernière date possible, incluse
  lieu_id          uuid references evenement.lieu (id),
  categorie        text references evenement.categorie (code),
  statut           text not null default 'confirme' check (statut in ('confirme', 'a_confirmer', 'annule')),
  -- Le niveau le plus large qui peut le voir : full_patch (les full patch seulement) jusqu'à public.
  -- Seuls les événements de JaXaJ et de ses chapitres peuvent être réservés.
  ouvert_jusqua    text not null default 'public'
                     check (ouvert_jusqua in ('full_patch', 'observateur', 'suiveur', 'support', 'famille', 'public')),
  lien_inscription text,
  heure_debut      time,   -- réservées : pas encore utilisées
  heure_fin        time,
  source           text not null default 'saisie' check (source in ('saisie', 'feuille')),
  source_id        text,   -- identifiant de la ligne dans la feuille d'origine
  cree_le          timestamptz not null default now(),
  modifie_le       timestamptz not null default now(),
  check (
    (regle is null and debut is not null and fin is not null and fin >= debut)
    or (regle is not null and debut is null and fin is null)
  ),
  check (valide_du is null or valide_au is null or valide_au >= valide_du),
  check (regle is not null or (valide_du is null and valide_au is null)),
  check (source_id is null or source = 'feuille')
);
create unique index evenement_source on evenement.evenement (source, source_id) where source_id is not null;
create index evenement_debut on evenement.evenement (debut);

-- Les organisateurs d'un événement, un ou plusieurs ; l'un est principal (sa couleur dans l'image).
create table evenement.organisateur (
  evenement_id uuid not null references evenement.evenement (id) on delete cascade,
  entite_id    uuid not null references annuaire.entite (id),
  principal    boolean not null default false,
  primary key (evenement_id, entite_id)
);
create unique index organisateur_principal on evenement.organisateur (evenement_id) where principal;
create index organisateur_entite on evenement.organisateur (entite_id);

-- Une exception vise une occurrence d'une série, repérée par son premier jour : annulée, déplacée,
-- ou modifiée (les champs renseignés remplacent ceux de la série pour cette occurrence).
create table evenement.exception (
  id             uuid primary key default gen_random_uuid(),
  evenement_id   uuid not null references evenement.evenement (id) on delete cascade,
  jour           date not null,
  type           text not null check (type in ('annulee', 'deplacee', 'modifiee')),
  nouveau_debut  date,
  nouvelle_fin   date,
  titre          text,
  lieu_id        uuid references evenement.lieu (id),
  statut         text check (statut in ('confirme', 'a_confirmer', 'annule')),
  cree_le        timestamptz not null default now(),
  unique (evenement_id, jour),
  check (type <> 'deplacee' or (nouveau_debut is not null and nouvelle_fin is not null and nouvelle_fin >= nouveau_debut)),
  check (type = 'deplacee' or (nouveau_debut is null and nouvelle_fin is null))
);

-- Correspondance entre les noms d'organisateur de la feuille (« Béarn », « Club ») et les entités de
-- l'annuaire. Remplie par l'import ; le nom est sans accents ni majuscules.
create table evenement.correspondance_organisateur (
  nom       text primary key,
  entite_id uuid not null references annuaire.entite (id),
  cree_le   timestamptz not null default now()
);

-- Un calendrier est un filtre enregistré, avec un titre et un accès. La définition (JSON) dit quels
-- événements il montre : { organisateurs: [{ id, descendants }], groupes: [uuid], sousTypes: [...],
-- categories: [...] }. Les critères d'un même type s'additionnent (OU), les types se combinent (ET).
-- Aujourd'hui, un calendrier ne montre que les événements publics.
create table evenement.calendrier (
  id         uuid primary key default gen_random_uuid(),
  slug       text not null unique check (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
  titre      text not null,
  definition jsonb not null default '{}',
  acces      text not null default 'public' check (acces in ('public', 'lien')),
  jeton      text,   -- accès « lien » : secret à joindre à l'adresse
  cree_le    timestamptz not null default now(),
  modifie_le timestamptz not null default now(),
  check (acces = 'public' or jeton is not null)
);

-- Les organisateurs, vus de l'annuaire -------------------------------------------------------

-- Le sous-type d'une entité : celui de sa fiche de structure ; pour une organisation, un chapitre
-- ou la mère JaXaJ est un club moto, Productions une association.
create function evenement.sous_type_de(p_entite uuid) returns text
language sql stable as $$
  select coalesce(
    (select sous_type from annuaire.personne where id = p_entite and type = 'structure'),
    (select case when o.genre = 'club_moto' or (o.genre = 'association_jaxaj' and o.volet = 'club') then 'club_moto'
                 when o.genre in ('association', 'association_jaxaj') then 'association'
                 else 'autre' end
     from annuaire.organisation o where o.id = p_entite))
$$;

-- L'entité $1 est-elle $2, ou en descend-elle (à toute profondeur) dans l'arbre « dépend de » ?
create function evenement.descend_de(p_entite uuid, p_racine uuid) returns boolean
language sql stable as $$
  with recursive ascendants(id) as (
    select p_entite
    union
    select x.p from ascendants a, lateral (select annuaire.parent_de(a.id) as p) x where x.p is not null
  )
  select exists (select 1 from ascendants where id = p_racine)
$$;

-- Les couleurs d'une entité : les siennes, sinon celles de la première entité dont elle dépend qui en a, sinon aucune.
-- { "couleurs": ["#FFD700", "#FF0000"], "texte": "#000000", "liseret": null } ; la première couleur est la principale, les autres des bandes.
create function evenement.couleurs_de(p_entite uuid) returns jsonb
language sql stable as $$
  with recursive ascendants(id, n) as (
    select p_entite, 0
    union all
    select x.p, a.n + 1 from ascendants a, lateral (select annuaire.parent_de(a.id) as p) x where x.p is not null and a.n < 20
  ), propres as (
    select a.n,
           coalesce((select couleurs from annuaire.personne where id = a.id), (select couleurs from annuaire.organisation where id = a.id)) as c,
           coalesce((select couleur_texte from annuaire.personne where id = a.id), (select couleur_texte from annuaire.organisation where id = a.id)) as t,
           coalesce((select couleur_liseret from annuaire.personne where id = a.id), (select couleur_liseret from annuaire.organisation where id = a.id)) as l
    from ascendants a
  )
  select coalesce(
    (select jsonb_build_object('couleurs', to_jsonb(c), 'texte', t, 'liseret', l) from propres where cardinality(c) > 0 order by n limit 1),
    jsonb_build_object('couleurs', '[]'::jsonb, 'texte', null, 'liseret', null))
$$;

create trigger maj before update on evenement.lieu for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on evenement.evenement for each row execute function annuaire.maj_modifie_le();
create trigger maj before update on evenement.calendrier for each row execute function annuaire.maj_modifie_le();
