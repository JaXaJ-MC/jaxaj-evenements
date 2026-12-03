-- Le titre d'un calendrier est maintenant le titre de l'image, l'année ajoutée (plus de préfixe imposé) : les calendriers
-- de départ reçoivent un titre complet, s'ils n'ont pas été renommés. Rejouable.
update evenement.calendrier set titre = 'Calendrier JaXaJ MC' where slug = 'tous' and titre = 'Tous les événements';
update evenement.calendrier set titre = 'Calendrier JaXaJ MC Béarn' where slug = 'bearn' and titre = 'Béarn';
update evenement.calendrier set titre = 'Calendrier JaXaJ MC Euskadi' where slug = 'euskadi' and titre = 'Euskadi';
update evenement.calendrier set titre = 'Calendrier JaXaJ MC Club' where slug = 'club' and titre = 'Club';
