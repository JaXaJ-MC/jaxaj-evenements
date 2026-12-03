-- Identifiant Google Maps d'un lieu (place_id), pour le retrouver sur la carte. Rejouable.
alter table evenement.lieu add column if not exists google_place_id text;
create index if not exists lieu_google_place_id_idx on evenement.lieu (google_place_id) where google_place_id is not null;
