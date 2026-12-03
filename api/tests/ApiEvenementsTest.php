<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * L'API des événements avec les jetons de l'appli comptes : séries et exceptions, calendriers
 * (arbre « dépend de », groupes, sous-types), partie publique, droits. Chaque test est annulé à la fin.
 */
class ApiEvenementsTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function jeton(array $droits): array
    {
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => 'test@example.org', 'compte' => '0190f1d2-0000-7000-8000-000000000001',
            'personne' => '0190f1d2-0000-7000-8000-000000000002', 'droits' => $droits,
        ]);

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt, 'HTTP_ACCEPT' => 'application/json'];
    }

    private function admin(): array
    {
        return $this->jeton(['evenements:admin']);
    }

    private function base(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function organisation(string $nom): string
    {
        return $this->base()->fetchOne('select id from annuaire.organisation where nom = :n', ['n' => $nom]);
    }

    /** Une fiche de club ou d'association, créée directement dans l'annuaire (l'API des membres n'est pas ici). */
    private function structure(string $nom, string $sousType, ?string $dependDe = null): string
    {
        return $this->base()->fetchOne("insert into annuaire.personne (nom, type, sous_type, depend_de) values (:n, 'structure', :s, :d) returning id",
            ['n' => $nom, 's' => $sousType, 'd' => $dependDe]);
    }

    private function envoyer(string $methode, string $chemin, ?array $corps = null, ?array $jeton = null): array
    {
        $type = 'PATCH' === $methode ? 'application/merge-patch+json' : 'application/json';
        $this->client->request($methode, $chemin, server: ($jeton ?? $this->admin()) + ['CONTENT_TYPE' => $type], content: null === $corps ? null : json_encode($corps));

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function lire(string $chemin, ?array $jeton = null): array
    {
        return $this->envoyer('GET', $chemin, null, $jeton);
    }

    private function public(string $chemin): array
    {
        $this->client->request('GET', $chemin, server: ['HTTP_ACCEPT' => 'application/json']);

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function evenement(array $plus = []): array
    {
        $r = $this->envoyer('POST', '/api/evenements', $plus + ['titre' => 'Essai', 'debut' => '2027-03-13', 'organisateurs' => [$this->organisation('JaXaJ MC Béarn')]]);

        return $r;
    }

    private function dates(array $occurrences): array
    {
        return array_map(fn ($o) => $o['debut'].($o['debut'] === $o['fin'] ? '' : '..'.$o['fin']).($o['statut'] === 'confirme' ? '' : ' ['.$o['statut'].']'), $occurrences);
    }

    public function testDroits(): void
    {
        $this->client->request('GET', '/api/evenements', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        $this->lire('/api/evenements', $this->jeton(['membres:admin', 'comptes:admin']));
        self::assertResponseStatusCodeSame(403);
        $this->lire('/api/evenements');
        self::assertResponseIsSuccessful();
        // La partie publique n'a pas besoin de jeton.
        $this->public('/public/calendriers');
        self::assertResponseIsSuccessful();
    }

    public function testEvenementUniqueEtValidation(): void
    {
        $bearn = $this->organisation('JaXaJ MC Béarn');
        $e = $this->evenement(['titre' => 'Concert de printemps', 'debut' => '2027-04-10', 'fin' => '2027-04-11', 'categorie' => 'concert', 'lienInscription' => 'https://exemple.org/inscription']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['2027-04-10', '2027-04-11', null, [['entite' => $bearn, 'nom' => 'JaXaJ MC Béarn', 'sousType' => 'club_moto', 'principal' => true,
            'couleurs' => ['#FFD700', '#FF0000', '#0000FF'], 'couleurTexte' => '#000000', 'couleurLiseret' => null]]],
            [$e['debut'], $e['fin'], $e['regle'], $e['organisateurs']]);

        // Une date seule : la fin est le même jour.
        self::assertSame('2027-05-01', $this->evenement(['debut' => '2027-05-01'])['fin']);

        // Refusés, avec la raison.
        $refus = fn (array $plus) => $this->evenement($plus)['detail'] ?? '';
        self::assertStringContainsString('titre', $refus(['titre' => ' ']));
        self::assertStringContainsString('précède', $refus(['debut' => '2027-04-12', 'fin' => '2027-04-10']));
        self::assertStringContainsString('AAAA-MM-JJ', $refus(['debut' => '10/04/2027']));
        self::assertStringContainsString('organisateurs', $refus(['organisateurs' => []]));
        self::assertStringContainsString('seul un club', $refus(['organisateurs' => [$this->base()->fetchOne("select annuaire.creer_personne('Quidam')")]]));
        self::assertStringContainsString('catégorie', $refus(['categorie' => 'inconnue']));
        self::assertStringContainsString('http', $refus(['lienInscription' => 'ftp://x']));
        self::assertStringContainsString('regle', $refus(['debut' => null, 'regle' => 'n\'importe quoi']));
        self::assertStringContainsString('pas de dates', $refus(['regle' => '2e vendredi']));
        self::assertResponseStatusCodeSame(422);

        // Réservé : seulement pour les événements de JaXaJ et de ses chapitres.
        $this->evenement(['ouvertJusqua' => 'suiveur']);
        self::assertResponseStatusCodeSame(201);
        $club = $this->structure('MC des Gaves', 'club_moto');
        $reserve = $this->evenement(['ouvertJusqua' => 'full_patch', 'organisateurs' => [$club]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('réservés', $reserve['detail']);

        // Modification partielle, puis suppression.
        $modifie = $this->envoyer('PATCH', '/api/evenements/'.$e['id'], ['titre' => 'Concert de printemps 2027', 'statut' => 'a_confirmer']);
        self::assertSame(['Concert de printemps 2027', 'a_confirmer', '2027-04-10'], [$modifie['titre'], $modifie['statut'], $modifie['debut']]);
        $this->envoyer('DELETE', '/api/evenements/'.$e['id']);
        self::assertResponseStatusCodeSame(204);
        $this->lire('/api/evenements/'.$e['id']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCouleursDesOrganisateurs(): void
    {
        $bearn = $this->organisation('JaXaJ MC Béarn');
        $mc = $this->structure('MC des Gaves', 'club_moto', $bearn);
        $asso = $this->structure('Les Amis de la Route', 'association', $mc);
        $this->evenement(['titre' => 'Sortie', 'debut' => '2027-05-01', 'organisateurs' => [$asso]]);
        $couleurs = fn () => $this->lire('/api/occurrences?du=2027-05-01&au=2027-05-31')[0]['organisateurs'][0];

        // Sans couleur propre, l'association prend celle de ce dont elle dépend, de loin en loin : ici le Béarn.
        self::assertSame([['#FFD700', '#FF0000', '#0000FF'], '#000000'], [$couleurs()['couleurs'], $couleurs()['couleurTexte']]);
        // Le MC choisit les siennes, et l'association hérite du MC.
        $this->base()->executeStatement("update annuaire.personne set couleurs = '{#00FF00,#FFFFFF}', couleur_texte = '#000000' where id = :i", ['i' => $mc]);
        self::assertSame(['#00FF00', '#FFFFFF'], $couleurs()['couleurs']);
        // Elle a les siennes : celles du MC ne comptent plus.
        $this->base()->executeStatement("update annuaire.personne set couleurs = '{#123456}', couleur_texte = null where id = :i", ['i' => $asso]);
        self::assertSame([['#123456'], null], [$couleurs()['couleurs'], $couleurs()['couleurTexte']]);
        // Le liseré suit les couleurs (celles de l'association, ici).
        $this->base()->executeStatement("update annuaire.personne set couleur_liseret = '#FF0000' where id = :i", ['i' => $asso]);
        self::assertSame('#FF0000', $couleurs()['couleurLiseret']);
        // Rien dans toute la chaîne : pas de couleur, c'est l'affichage qui choisit.
        $sansCouleur = $this->structure('MC du Nord', 'club_moto');
        $this->evenement(['titre' => 'Nord', 'debut' => '2027-05-02', 'organisateurs' => [$sansCouleur]]);
        $nord = array_values(array_filter($this->lire('/api/occurrences?du=2027-05-01&au=2027-05-31'), fn ($o) => 'Nord' === $o['titre']))[0];
        self::assertSame([[], null], [$nord['organisateurs'][0]['couleurs'], $nord['organisateurs'][0]['couleurTexte']]);
        // La partie publique les donne aussi.
        $this->envoyer('POST', '/api/calendriers', ['slug' => 'tout-mai', 'titre' => 'Tout mai', 'definition' => []]);
        self::assertSame(['#123456'], $this->public('/public/calendriers/tout-mai/occurrences?du=2027-05-01&au=2027-05-31')['occurrences'][0]['organisateurs'][0]['couleurs']);
    }

    public function testCalendrierSansMensuels(): void
    {
        $bearn = $this->organisation('JaXaJ MC Béarn');
        $e = fn (array $plus) => $this->evenement(['organisateurs' => [$bearn]] + $plus);
        $e(['titre' => 'Ouverture mensuelle', 'debut' => null, 'regle' => '2e vendredi']);
        $e(['titre' => 'Chaque mardi', 'debut' => null, 'regle' => 'chaque mardi sauf juillet, août']);
        $e(['titre' => 'Anniversaire', 'debut' => null, 'regle' => 'dernier samedi de janvier']);
        $e(['titre' => 'Concert', 'debut' => '2027-01-15']);
        $titres = fn (string $slug) => array_values(array_unique(array_column($this->public("/public/calendriers/$slug/occurrences?du=2027-01-01&au=2027-02-28")['occurrences'] ?? [], 'titre')));
        $this->envoyer('POST', '/api/calendriers', ['slug' => 'avec', 'titre' => 'Avec', 'definition' => []]);
        $this->envoyer('POST', '/api/calendriers', ['slug' => 'sans', 'titre' => 'Sans', 'definition' => ['sansMensuels' => true]]);
        self::assertResponseStatusCodeSame(201);
        self::assertContains('Ouverture mensuelle', $titres('avec'));
        // Sans : les séries à rythme mensuel disparaissent ; l'événement unique et la date annuelle restent.
        $sans = $titres('sans');
        self::assertNotContains('Ouverture mensuelle', $sans);
        self::assertNotContains('Chaque mardi', $sans);
        self::assertContains('Anniversaire', $sans);
        self::assertContains('Concert', $sans);
        // Faux ou absent : sans effet (et pas enregistré) ; une valeur qui n'est pas un booléen est refusée.
        $faux = $this->envoyer('POST', '/api/calendriers', ['slug' => 'faux', 'titre' => 'Faux', 'definition' => ['sansMensuels' => false]]);
        self::assertSame([], (array) $faux['definition']);
        $this->envoyer('POST', '/api/calendriers', ['slug' => 'mauvais', 'titre' => 'Mauvais', 'definition' => ['sansMensuels' => 'oui']]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testLieuGoogle(): void
    {
        // Sans clé Google, la recherche se dit indisponible mais ne casse rien.
        $r = $this->lire('/api/lieux/recherche?q=salle');
        self::assertFalse($r['disponible']);
        $lieu = $this->envoyer('POST', '/api/lieux', ['nom' => 'Salle des fêtes', 'googlePlaceId' => 'ChIJabcdefghij', 'latitude' => 43.295, 'longitude' => -0.37]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('ChIJabcdefghij', array_values(array_filter($this->lire('/api/lieux'), fn ($l) => $l['id'] === $lieu['id']))[0]['googlePlaceId']);
        $this->envoyer('POST', '/api/lieux', ['nom' => 'Mauvais', 'googlePlaceId' => 'a b']);
        self::assertResponseStatusCodeSame(422);
        // Modifier le nom garde l'identifiant.
        $this->envoyer('PATCH', '/api/lieux/'.$lieu['id'], ['nom' => 'Salle municipale']);
        self::assertSame('ChIJabcdefghij', array_values(array_filter($this->lire('/api/lieux'), fn ($l) => $l['id'] === $lieu['id']))[0]['googlePlaceId']);
    }

    public function testSerieEtExceptions(): void
    {
        $lieu = $this->envoyer('POST', '/api/lieux', ['nom' => 'Bar des Gaves', 'commune' => 'Pau', 'departement' => '64']);
        self::assertResponseStatusCodeSame(201);
        $serie = $this->evenement(['titre' => 'Soirée mensuelle', 'debut' => null, 'regle' => '2e vendredi', 'lieu' => $lieu['id'], 'categorie' => 'soiree']);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($serie['mensuelle']);
        $trimestre = fn () => $this->lire('/api/occurrences?du=2027-01-01&au=2027-03-31');

        self::assertSame(['2027-01-08', '2027-02-12', '2027-03-12'], $this->dates($trimestre()));
        self::assertSame('Bar des Gaves', $trimestre()[0]['lieu']['nom']);

        // Annulée, déplacée, modifiée : seule cette occurrence change.
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-01-08', 'type' => 'annulee']);
        self::assertResponseStatusCodeSame(201);
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-02-12', 'type' => 'deplacee', 'nouveauDebut' => '2027-02-19']);
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-03-12', 'type' => 'modifiee', 'titre' => 'Soirée de mars (spéciale)', 'statut' => 'a_confirmer']);
        $apres = $trimestre();
        self::assertSame(['2027-01-08 [annule]', '2027-02-19', '2027-03-12 [a_confirmer]'], $this->dates($apres));
        self::assertSame('Soirée de mars (spéciale)', $apres[2]['titre']);
        self::assertSame('2027-02-12', $apres[1]['jourSerie']);

        // Déplacée hors de la période : retrouvée à sa nouvelle date, plus à l'ancienne.
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-04-09', 'type' => 'deplacee', 'nouveauDebut' => '2027-03-30']);
        self::assertContains('2027-03-30', $this->dates($trimestre()));
        self::assertNotContains('2027-04-09', $this->dates($this->lire('/api/occurrences?du=2027-04-01&au=2027-04-30')));

        // Refusées : un jour qui n'est pas une occurrence, une exception en double, un type inconnu.
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-01-09', 'type' => 'annulee']);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-01-08', 'type' => 'annulee']);
        self::assertResponseStatusCodeSame(409);
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-05-14', 'type' => 'plouf']);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('POST', '/api/evenements/'.$serie['id'].'/exceptions', ['jour' => '2027-05-14', 'type' => 'deplacee']);
        self::assertResponseStatusCodeSame(422);

        // Retirer l'exception rétablit l'occurrence.
        $x = $this->lire('/api/evenements/'.$serie['id'])['exceptions'][0];
        $this->envoyer('DELETE', '/api/exceptions/'.$x['id']);
        self::assertResponseStatusCodeSame(204);
        self::assertContains('2027-01-08', $this->dates($trimestre()));

        // Une série bornée, et un événement unique n'a pas d'exceptions.
        $bornee = $this->evenement(['titre' => 'Hebdo d\'été', 'debut' => null, 'regle' => 'chaque mardi', 'valideDu' => '2027-06-01', 'valideAu' => '2027-06-30']);
        // Les mardis de juin 2027 : 1, 8, 15, 22 et 29.
        self::assertSame(['2027-06-01', '2027-06-08', '2027-06-15', '2027-06-22', '2027-06-29'],
            array_column(array_filter($this->lire('/api/occurrences?du=2027-01-01&au=2027-12-31'), fn ($o) => 'Hebdo d\'été' === $o['titre']), 'debut'));
        $unique = $this->evenement();
        $this->envoyer('POST', '/api/evenements/'.$unique['id'].'/exceptions', ['jour' => '2027-03-13', 'type' => 'annulee']);
        self::assertResponseStatusCodeSame(422);
        // Période mal demandée.
        $this->lire('/api/occurrences?du=2027-01-01&au=2029-01-01');
        self::assertResponseStatusCodeSame(422);
    }

    public function testCalendriersEtPartiePublique(): void
    {
        $mere = $this->organisation('JaXaJ MC');
        $bearn = $this->organisation('JaXaJ MC Béarn');
        $euskadi = $this->organisation('JaXaJ MC Euskadi');
        $productions = $this->organisation('JaXaJ Productions');
        // L'arbre : un MC du Béarn, une association qui dépend de ce MC, un MC sans lien avec JaXaJ.
        $mc = $this->structure('MC des Gaves', 'club_moto', $bearn);
        $asso = $this->structure('Les Amis de la Route', 'association', $mc);
        $autre = $this->structure('MC du Nord', 'club_moto');
        $jokers = $this->base()->fetchOne("select id from annuaire.groupe where nom = 'Clubs Jokers'");
        // Le MC des Gaves est membre de l'alliance depuis 2027 seulement.
        $this->base()->executeStatement("insert into annuaire.appartenance (groupe_id, entite_id, periode) values (:g, :e, '[2027-06-01,)')", ['g' => $jokers, 'e' => $mc]);

        $e = fn (string $titre, string $debut, string $organisateur, array $plus = []) => $this->evenement(['titre' => $titre, 'debut' => $debut, 'organisateurs' => [$organisateur]] + $plus)['id'];
        $e('Béarn public', '2027-03-01', $bearn, ['categorie' => 'concert']);
        $e('Euskadi public', '2027-03-02', $euskadi, ['categorie' => 'rassemblement']);
        $e('Béarn réservé', '2027-03-03', $bearn, ['ouvertJusqua' => 'full_patch']);
        $e('Productions', '2027-03-04', $productions);
        $e('MC Gaves avant l\'alliance', '2027-03-05', $mc);
        $e('MC Gaves dans l\'alliance', '2027-07-05', $mc);
        $e('Association du MC', '2027-03-06', $asso);
        $e('MC du Nord', '2027-03-07', $autre);
        $e('Mère', '2027-03-08', $mere);

        $calendrier = fn (string $slug, array $definition, array $plus = []) => $this->envoyer('POST', '/api/calendriers', ['slug' => $slug, 'titre' => ucfirst($slug), 'definition' => $definition] + $plus);
        $titres = fn (string $slug, string $periode = 'du=2027-03-01&au=2027-03-31', string $suite = '') => array_column($this->public("/public/calendriers/$slug/occurrences?$periode$suite")['occurrences'] ?? [], 'titre');

        // Les deux chapitres, ouverts au public : le réservé n'y est jamais.
        $chapitres = $calendrier('chapitres', ['organisateurs' => [['id' => $bearn], ['id' => $euskadi]]]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Béarn public', 'Euskadi public'], $titres('chapitres'));

        // Tout ce qui descend du Béarn : le chapitre, son MC, l'association du MC, pas le MC du Nord ni Euskadi.
        $calendrier('descendance-bearn', ['organisateurs' => [['id' => $bearn, 'descendants' => true]]]);
        self::assertSame(['Béarn public', 'MC Gaves avant l\'alliance', 'Association du MC'], $titres('descendance-bearn'));
        // Tout ce qui descend de la mère : ses deux chapitres, leur descendance, Productions n'en fait pas partie.
        $calendrier('mere', ['organisateurs' => [['id' => $mere, 'descendants' => true]]]);
        self::assertSame(['Béarn public', 'Euskadi public', 'MC Gaves avant l\'alliance', 'Association du MC', 'Mère'], $titres('mere'));

        // L'alliance : JaXaJ et ses chapitres depuis toujours, le MC des Gaves depuis juin 2027, à la date de l'événement.
        $calendrier('clubs-jokers', ['groupes' => [$jokers]]);
        self::assertSame(['Béarn public', 'Euskadi public', 'Mère'], $titres('clubs-jokers'));
        self::assertSame(['MC Gaves dans l\'alliance'], $titres('clubs-jokers', 'du=2027-07-01&au=2027-07-31'));

        // Les sous-types, les catégories, et leur combinaison (ET).
        $calendrier('assos', ['sousTypes' => ['association']]);
        self::assertSame(['Productions', 'Association du MC'], $titres('assos'));
        $calendrier('concerts', ['categories' => ['concert']]);
        self::assertSame(['Béarn public'], $titres('concerts'));
        $calendrier('mc-du-bearn', ['organisateurs' => [['id' => $bearn, 'descendants' => true]], 'sousTypes' => ['club_moto']]);
        self::assertSame(['Béarn public', 'MC Gaves avant l\'alliance'], $titres('mc-du-bearn'));

        // Ce que voit l'administration : le réservé aussi, hors calendrier.
        $tous = array_column($this->lire('/api/occurrences?du=2027-03-01&au=2027-03-31'), 'titre');
        self::assertContains('Béarn réservé', $tous);
        self::assertNotContains('Béarn réservé', $titres('chapitres'));
        self::assertNotContains('Béarn réservé', array_column($this->lire('/api/calendriers/'.$chapitres['id'].'/occurrences?du=2027-03-01&au=2027-03-31'), 'titre'));

        // La partie publique ne révèle rien de ce qui est réservé, et ne donne pas le niveau.
        $occ = $this->public('/public/calendriers/chapitres/occurrences?annee=2027')['occurrences'][0];
        self::assertArrayNotHasKey('ouvertJusqua', $occ);
        self::assertSame('JaXaJ MC Béarn', $occ['organisateurs'][0]['nom']);

        // Accès par lien : sans le secret, le calendrier n'existe pas.
        $secret = $calendrier('interne', ['organisateurs' => [['id' => $bearn]]], ['acces' => 'lien']);
        self::assertResponseStatusCodeSame(201);
        self::assertNotEmpty($secret['jeton']);
        $this->public('/public/calendriers/interne/occurrences?annee=2027');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['Béarn public'], $titres('interne', 'annee=2027', '&jeton='.$secret['jeton']));
        self::assertNotContains('interne', array_column($this->public('/public/calendriers'), 'slug'));
        self::assertContains('chapitres', array_column($this->public('/public/calendriers'), 'slug'));

        // Deux adresses pour le Béarn : l'une ouverte (publics seulement), l'autre secrète avec les réservés aussi.
        self::assertSame(['Béarn public'], $titres('interne', 'annee=2027', '&jeton='.$secret['jeton']));
        $complet = $calendrier('bearn-complet', ['organisateurs' => [['id' => $bearn]], 'niveau' => 'full_patch'], ['acces' => 'lien']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Béarn public', 'Béarn réservé'], $titres('bearn-complet', 'annee=2027', '&jeton='.$complet['jeton']));
        $this->public('/public/calendriers/bearn-complet/occurrences?annee=2027&jeton=faux');
        self::assertResponseStatusCodeSame(404);
        // Un niveau intermédiaire ne dévoile pas ce qui est réservé plus haut.
        $this->envoyer('PATCH', '/api/calendriers/'.$complet['id'], ['definition' => ['organisateurs' => [['id' => $bearn]], 'niveau' => 'support']]);
        self::assertSame(['Béarn public'], $titres('bearn-complet', 'annee=2027', '&jeton='.$complet['jeton']));
        // Un calendrier à adresse ouverte ne peut pas être réservé, ni le devenir en changeant d'accès.
        $calendrier('ouvert-reserve', ['niveau' => 'full_patch']);
        self::assertResponseStatusCodeSame(422);
        $this->envoyer('PATCH', '/api/calendriers/'.$complet['id'], ['acces' => 'public', 'definition' => ['niveau' => 'full_patch']]);
        self::assertResponseStatusCodeSame(422);
        $calendrier('niveau-bidon', ['niveau' => 'secret'], ['acces' => 'lien']);
        self::assertResponseStatusCodeSame(422);

        // Refusés : un critère inconnu, un slug mal formé, un doublon.
        $calendrier('bidon', ['couleur' => 'rouge']);
        self::assertResponseStatusCodeSame(422);
        $calendrier('Mauvais Slug', []);
        self::assertResponseStatusCodeSame(422);
        $calendrier('chapitres', []);
        self::assertResponseStatusCodeSame(409);
        $this->public('/public/calendriers/inexistant/occurrences?annee=2027');
        self::assertResponseStatusCodeSame(404);
    }

    /** Les calendriers de départ reproduisent l'image annuelle d'origine : le Club est commun à Béarn et Euskadi. */
    public function testCalendriersDeDepart(): void
    {
        $e = fn (string $titre, string $organisation, array $plus = []) => $this->evenement(['titre' => $titre, 'debut' => '2027-03-10', 'organisateurs' => [$this->organisation($organisation)]] + $plus)['id'];
        $e('Du Béarn', 'JaXaJ MC Béarn');
        $e('D\'Euskadi', 'JaXaJ MC Euskadi');
        $e('Du Club', 'JaXaJ MC');
        $e('De Productions', 'JaXaJ Productions');
        $e('Réservé du Club', 'JaXaJ MC', ['ouvertJusqua' => 'full_patch']);
        $serie = $this->evenement(['titre' => 'Ouverture mensuelle', 'debut' => null, 'regle' => '2e vendredi', 'organisateurs' => [$this->organisation('JaXaJ MC Béarn')]]);

        $titres = fn (string $slug) => array_column($this->public("/public/calendriers/$slug/occurrences?du=2027-03-01&au=2027-03-31")['occurrences'], 'titre');
        self::assertEqualsCanonicalizing(['tous', 'bearn', 'euskadi', 'club'], array_column($this->public('/public/calendriers'), 'slug'));
        self::assertEqualsCanonicalizing(['Du Béarn', 'Du Club', 'Ouverture mensuelle'], $titres('bearn'));
        self::assertEqualsCanonicalizing(['D\'Euskadi', 'Du Club'], $titres('euskadi'));
        self::assertSame(['Du Club'], $titres('club'));
        self::assertEqualsCanonicalizing(['Du Béarn', 'D\'Euskadi', 'Du Club', 'De Productions', 'Ouverture mensuelle'], $titres('tous'));
        self::assertSame('Calendrier JaXaJ MC Béarn', $this->public('/public/calendriers/bearn/occurrences?annee=2027')['calendrier']['titre']);

        // Une série donne sa règle et son rythme à qui dessine la légende ; un événement unique, pas de règle.
        $occ = array_values(array_filter($this->public('/public/calendriers/tous/occurrences?du=2027-03-01&au=2027-03-31')['occurrences'], fn ($o) => 'Ouverture mensuelle' === $o['titre']))[0];
        self::assertSame(['2e vendredi', true, '2027-03-12'], [$occ['regle'], $occ['mensuelle'], $occ['debut']]);
        self::assertNull($this->public('/public/calendriers/club/occurrences?annee=2027')['occurrences'][0]['regle']);
    }
}
