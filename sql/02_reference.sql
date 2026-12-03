-- Données de référence : catégories d'événements.
insert into evenement.categorie (code, libelle, ordre) values
  ('concert',      'Concert',               10),
  ('rassemblement', 'Rassemblement',        20),
  ('sortie',       'Sortie, balade, run',   30),
  ('reunion',      'Réunion',               40),
  ('salon',        'Salon, foire',          50),
  ('soiree',       'Soirée',                60),
  ('autre',        'Autre',                 90);

-- ---------------------------------------------------------------- calendriers

-- Les calendriers de départ : ceux de l'image annuelle d'origine. Béarn et Euskadi montrent leurs
-- événements et ceux du Club (JaXaJ MC) ; « club » seulement ceux du Club ; « tous » tout ce qui est public.
insert into evenement.calendrier (slug, titre, definition)
select 'tous', 'Calendrier JaXaJ MC', '{}'::jsonb
where not exists (select 1 from evenement.calendrier where slug = 'tous');

insert into evenement.calendrier (slug, titre, definition)
select v.slug, v.titre, jsonb_build_object('organisateurs', (
  select jsonb_agg(jsonb_build_object('id', o.id, 'descendants', false))
  from annuaire.organisation o where o.nom = any (v.organisations)))
from (values
  ('bearn',   'Calendrier JaXaJ MC Béarn',   array['JaXaJ MC Béarn',   'JaXaJ MC']),
  ('euskadi', 'Calendrier JaXaJ MC Euskadi', array['JaXaJ MC Euskadi', 'JaXaJ MC']),
  ('club',    'Calendrier JaXaJ MC Club',    array['JaXaJ MC'])
) as v (slug, titre, organisations)
where not exists (select 1 from evenement.calendrier c where c.slug = v.slug)
  and (select count(*) from annuaire.organisation o where o.nom = any (v.organisations)) = cardinality(v.organisations);
