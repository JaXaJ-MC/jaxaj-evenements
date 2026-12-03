<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** L'import de la feuille : séries et événements uniques, correspondance des organisateurs, relances, conflits. */
class ImporterFeuilleTest extends KernelTestCase
{
    private const ORGANISATEURS = ['Béarn=JaXaJ MC Béarn', 'Euskadi=JaXaJ MC Euskadi', 'Club=JaXaJ MC'];

    private function base(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function csv(string $contenu): string
    {
        $f = tempnam(sys_get_temp_dir(), 'feuille');
        file_put_contents($f, $contenu);

        return $f;
    }

    private function importer(string $fichier, array $options = []): CommandTester
    {
        $t = new CommandTester((new Application(static::bootKernel()))->find('evenements:importer-feuille'));
        $t->execute(['--source' => $fichier] + $options, ['verbosity' => OutputInterface::VERBOSITY_NORMAL]);  // phpunit.dist.xml met la console en silence

        return $t;
    }

    private function importes(): array
    {
        return $this->base()->fetchAllAssociative("select titre, debut, fin, regle, source_id from evenement.evenement where source = 'feuille' order by titre");
    }

    private const FEUILLE = "Quand,Libellé,Organisateur\n2e vendredi sauf janvier,Soirée du Béarn,Béarn\n2027-07-10,Concert d'été,Euskadi\n"
        ."\"dernier week end de juillet;\",Rassemblement,Club\n13 mars,Anniversaire du club,Club\n# une ligne ignorée\n,,,\n";

    public function testImportDeLaFeuille(): void
    {
        $f = $this->csv(self::FEUILLE);

        // Simulation : annoncé, rien d'écrit, la correspondance n'est pas retenue.
        $simulation = $this->importer($f, ['--organisateur' => self::ORGANISATEURS, '--simuler' => true]);
        self::assertSame(0, $simulation->getStatusCode(), $simulation->getDisplay());
        self::assertMatchesRegularExpression('/créés\s+4/', $simulation->getDisplay());
        self::assertSame([], $this->importes());
        self::assertSame(0, (int) $this->base()->fetchOne('select count(*) from evenement.correspondance_organisateur'));

        // Import : une date avec son année est un événement unique, le reste des séries.
        $import = $this->importer($f, ['--organisateur' => self::ORGANISATEURS]);
        self::assertSame(0, $import->getStatusCode(), $import->getDisplay());
        $evenements = array_column($this->importes(), null, 'titre');
        self::assertCount(4, $evenements);
        self::assertSame(['2027-07-10', '2027-07-10', null], [$evenements['Concert d\'été']['debut'], $evenements['Concert d\'été']['fin'], $evenements['Concert d\'été']['regle']]);
        self::assertSame([null, '2e vendredi sauf janvier'], [$evenements['Soirée du Béarn']['debut'], $evenements['Soirée du Béarn']['regle']]);
        self::assertSame('13 mars', $evenements['Anniversaire du club']['regle']);
        self::assertSame(3, (int) $this->base()->fetchOne('select count(*) from evenement.correspondance_organisateur'));

        // Les organisateurs sont ceux de l'annuaire.
        $organisateurs = $this->base()->fetchFirstColumn("select coalesce(o.nom, '?') from evenement.evenement e
            join evenement.organisateur eo on eo.evenement_id = e.id join annuaire.organisation o on o.id = eo.entite_id where e.titre = 'Rassemblement'");
        self::assertSame(['JaXaJ MC'], $organisateurs);

        // Relancé sans les correspondances (retenues) : rien de recréé.
        $relance = $this->importer($f);
        self::assertMatchesRegularExpression('/inchangés\s+4/', $relance->getDisplay());
        self::assertCount(4, $this->importes());

        // Une ligne retirée de la feuille est signalée, jamais supprimée ; une nouvelle est créée.
        $apres = $this->importer($this->csv(str_replace("13 mars,Anniversaire du club,Club\n", "2027-11-11,Armistice,Club\n", self::FEUILLE)));
        self::assertStringContainsString('Anniversaire du club', $apres->getDisplay());
        self::assertMatchesRegularExpression('/disparus de la feuille\s+1/', $apres->getDisplay());
        self::assertCount(5, $this->importes());
    }

    public function testErreursNEcriventRien(): void
    {
        $feuille = "Quand,Libellé,Organisateur\n2e vendredi,Soirée,Béarn\nn'importe quoi,Mystère,Béarn\n13 mars,Sans organisateur connu,Inconnu\n2e vendredi,,Béarn\n";
        $t = $this->importer($this->csv($feuille), ['--organisateur' => ['Béarn=JaXaJ MC Béarn']]);
        self::assertSame(1, $t->getStatusCode());
        $affichage = preg_replace('/\s+/', ' ', $t->getDisplay());
        self::assertStringContainsString('Ligne 3', $affichage);
        self::assertStringContainsString('« Inconnu » sans correspondance', $affichage);
        self::assertStringContainsString('Ligne 5 : libellé et organisateur sont obligatoires', $affichage);
        self::assertSame([], $this->importes());

        $mauvais = $this->importer($this->csv(self::FEUILLE), ['--organisateur' => ['Béarn=Un club qui n\'existe pas']]);
        self::assertSame(1, $mauvais->getStatusCode());
        self::assertStringContainsString('aucune organisation ni structure de ce nom', preg_replace('/\s+/', ' ', $mauvais->getDisplay()));
        self::assertSame(1, $this->importer('/chemin/inexistant.csv')->getStatusCode());
    }

    public function testIdentifiantStableEtConflit(): void
    {
        $base = "Quand,Libellé,Organisateur,Id\n2027-05-01,Fête du travail,Club,A1\n";
        $this->importer($this->csv($base), ['--organisateur' => self::ORGANISATEURS]);
        $id = $this->base()->fetchOne("select id from evenement.evenement where source_id = 'id:A1'");

        // Même identifiant, libellé corrigé dans la feuille : l'événement est mis à jour, pas dupliqué.
        $t = $this->importer($this->csv(str_replace('Fête du travail', 'Fête du Travail 2027', $base)));
        self::assertMatchesRegularExpression('/mis à jour\s+1/', $t->getDisplay());
        self::assertSame(['Fête du Travail 2027'], array_column($this->importes(), 'titre'));
        self::assertSame($id, $this->base()->fetchOne("select id from evenement.evenement where source_id = 'id:A1'"));

        // Retouché dans l'application depuis l'import, et changé dans la feuille aussi : conflit, rien n'est écrasé.
        $this->base()->executeStatement("update evenement.evenement set cree_le = cree_le - interval '2 minutes', titre = 'Fête retouchée à la main' where id = :i", ['i' => $id]);
        $conflit = $this->importer($this->csv(str_replace('Fête du travail', 'Fête encore corrigée', $base)));
        self::assertMatchesRegularExpression('/conflits\s+1/', $conflit->getDisplay());
        self::assertSame(['Fête retouchée à la main'], array_column($this->importes(), 'titre'));

        // Deux lignes avec le même identifiant : refusé.
        $double = $this->importer($this->csv($base."2027-05-08,Victoire 1945,Club,A1\n"));
        self::assertSame(1, $double->getStatusCode());
        self::assertStringContainsString('plusieurs fois', preg_replace('/\s+/', ' ', $double->getDisplay()));
    }
}
