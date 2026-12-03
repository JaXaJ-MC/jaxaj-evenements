-- Correspondance entre les noms d'organisateur de la feuille (« Béarn », « Club ») et les entités de
-- l'annuaire. Remplie par l'import ; le nom est sans accents ni majuscules.
create table if not exists evenement.correspondance_organisateur (
  nom       text primary key,
  entite_id uuid not null references annuaire.entite (id),
  cree_le   timestamptz not null default now()
);
