-- Le liseré facultatif des couleurs d'organisateur (colonne ajoutée par jaxaj-membres). Rejouable.
-- Les couleurs d'une entité : les siennes, sinon celles de la première entité dont elle dépend qui en a, sinon aucune.
-- { "couleurs": ["#FFD700", "#FF0000"], "texte": "#000000", "liseret": null } ; la première couleur est la principale, les autres des bandes.
create or replace function evenement.couleurs_de(p_entite uuid) returns jsonb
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
