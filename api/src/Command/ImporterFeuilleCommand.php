<?php

namespace App\Command;

use App\Service\Evenements;
use App\Service\Regle;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Importe la feuille du calendrier (CSV publié) : une ligne devient un événement. Une date ou une
 * période avec son année donne un événement unique ; sans année, ou un rythme (« 2e vendredi »), une
 * série. Peut être relancé : une ligne déjà importée n'est pas recréée.
 *
 *   Colonnes : quand, libellé, organisateur ; facultatives : id (identifiant stable de la ligne).
 *   Sans colonne id, l'identité d'une ligne est son contenu : modifier le libellé crée un nouvel
 *   événement et signale l'ancien comme disparu, rien n'est jamais supprimé.
 *
 * Le nom d'un organisateur de la feuille est rapproché d'une entité de l'annuaire (--organisateur
 * « Béarn=JaXaJ MC Béarn »), retenu pour les fois suivantes.
 */
#[AsCommand(name: 'evenements:importer-feuille', description: 'Importe la feuille du calendrier (CSV) en événements')]
final class ImporterFeuilleCommand extends Command
{
    public function __construct(private Connection $base, private Evenements $evenements)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Adresse du CSV publié, ou chemin d\'un fichier')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'config.json du calendrier, dont la clé « source » donne l\'adresse')
            ->addOption('organisateur', 'o', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '« Nom dans la feuille=Nom dans l\'annuaire »')
            ->addOption('simuler', null, InputOption::VALUE_NONE, 'Montre ce qui serait fait, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $simuler = (bool) $input->getOption('simuler');
        $csv = $this->lire($input->getOption('source'), $input->getOption('config'), $io);
        if (null === $csv) {
            return Command::FAILURE;
        }
        [$lignes, $erreurs] = $this->analyser($csv);
        $correspondance = $this->correspondance((array) $input->getOption('organisateur'), $simuler, $io);
        if (null === $correspondance) {
            return Command::FAILURE;
        }
        foreach ($lignes as $l) {
            if (!isset($correspondance[Regle::normer($l['organisateur'])])) {
                $erreurs[] = sprintf('Ligne %d : organisateur « %s » sans correspondance (--organisateur "%s=Nom dans l\'annuaire").', $l['numero'], $l['organisateur'], $l['organisateur']);
            }
        }
        if ($erreurs) {
            $io->error(array_merge(['Import annulé, rien n\'a été écrit :'], array_values(array_unique($erreurs))));

            return Command::FAILURE;
        }

        $compte = ['créés' => [], 'inchangés' => [], 'mis à jour' => [], 'conflits' => []];
        $vus = [];
        foreach ($lignes as $l) {
            $vus[$l['cle']] = true;
            $d = $this->corps($l, $correspondance[Regle::normer($l['organisateur'])]);
            $existant = $this->base->fetchAssociative("select id, modifie_le > cree_le + interval '1 minute' as retouche from evenement.evenement where source = 'feuille' and source_id = :c", ['c' => $l['cle']]);
            if (!$existant) {
                $simuler || $this->evenements->enregistrer(null, $d, ['feuille', $l['cle']]);
                $compte['créés'][] = $l['libelle'];
            } elseif ($this->identique($existant['id'], $d)) {
                $compte['inchangés'][] = $l['libelle'];
            } elseif ($existant['retouche']) {
                $compte['conflits'][] = $l['libelle'].' (modifié dans l\'appli depuis l\'import : la feuille a changé aussi)';
            } else {
                $simuler || $this->evenements->enregistrer($existant['id'], $d);
                $compte['mis à jour'][] = $l['libelle'];
            }
        }
        $disparus = array_column($this->base->fetchAllAssociative("select titre, source_id from evenement.evenement where source = 'feuille'"), 'titre', 'source_id');
        $disparus = array_values(array_diff_key($disparus, $vus));

        $io->title($simuler ? 'Simulation de l\'import' : 'Import de la feuille');
        $io->table(['', 'Nombre'], array_merge(array_map(fn ($k, $v) => [$k, count($v)], array_keys($compte), $compte), [['disparus de la feuille', count($disparus)]]));
        foreach (['créés', 'mis à jour', 'conflits'] as $k) {
            if ($compte[$k]) {
                $io->section(ucfirst($k));
                $io->listing($compte[$k]);
            }
        }
        if ($disparus) {
            $io->section('Disparus de la feuille (à relire, rien n\'est supprimé)');
            $io->listing($disparus);
        }

        return Command::SUCCESS;
    }

    private function lire(?string $source, ?string $config, SymfonyStyle $io): ?string
    {
        if (!$source && $config) {
            $source = (json_decode((string) @file_get_contents($config), true) ?: [])['source'] ?? null;
            if (!$source) {
                $io->error("Pas de clé « source » dans $config.");

                return null;
            }
        }
        if (!$source) {
            $io->error('Indiquez --source (adresse ou fichier) ou --config (config.json du calendrier).');

            return null;
        }
        $csv = @file_get_contents($source, false, stream_context_create(['http' => ['timeout' => 20, 'follow_location' => 1]]));
        if (false === $csv || '' === trim($csv)) {
            $io->error('La feuille n\'a pas pu être lue.');

            return null;
        }

        return $csv;
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<string>} les lignes et les erreurs */
    private function analyser(string $csv): array
    {
        $lignes = $erreurs = [];
        $brutes = preg_split('/\r?\n/', $csv);
        $utiles = array_values(array_filter($brutes, fn ($l) => '' !== trim($l) && !str_starts_with(trim($l), '#')));
        $sep = str_contains($utiles[0] ?? '', ';') ? ';' : (str_contains($utiles[0] ?? '', "\t") ? "\t" : ',');
        $colonnes = ['quand' => 0, 'libelle' => 1, 'organisateur' => 2, 'id' => null];
        foreach ($brutes as $i => $l) {
            if ('' === trim($l) || str_starts_with(trim($l), '#')) {
                continue;
            }
            $c = array_map('trim', str_getcsv($l, $sep, '"', ''));
            if (in_array(Regle::normer($c[0] ?? ''), ['quand', 'date', 'dates'], true)) {   // l'en-tête donne l'ordre des colonnes
                foreach ($c as $j => $nom) {
                    $nom = Regle::normer($nom);
                    $colonnes[match ($nom) { 'libelle', 'titre' => 'libelle', 'quand', 'date', 'dates' => 'quand', default => $nom }] = $j;
                }
                continue;
            }
            if (!array_filter($c)) {
                continue;   // ligne vide d'un tableur : « ;;; »
            }
            [$quand, $libelle, $organisateur] = [$c[$colonnes['quand']] ?? '', $c[$colonnes['libelle']] ?? '', $c[$colonnes['organisateur']] ?? ''];
            $id = null !== $colonnes['id'] ? ($c[$colonnes['id']] ?? '') : '';
            if ('' === $libelle || '' === $organisateur) {
                $erreurs[] = sprintf('Ligne %d : libellé et organisateur sont obligatoires.', $i + 1);
                continue;
            }
            if (null !== ($erreur = Regle::valider($quand))) {
                $erreurs[] = sprintf('Ligne %d : %s.', $i + 1, $erreur);
                continue;
            }
            $lignes[] = ['numero' => $i + 1, 'quand' => $quand, 'libelle' => $libelle, 'organisateur' => $organisateur,
                'cle' => '' !== $id ? 'id:'.$id : substr(sha1(Regle::normer($quand).'|'.Regle::normer($libelle).'|'.Regle::normer($organisateur)), 0, 16)];
        }
        $doubles = array_keys(array_filter(array_count_values(array_column($lignes, 'cle')), fn ($n) => $n > 1));
        foreach ($doubles as $cle) {
            $erreurs[] = 'La même ligne apparaît plusieurs fois'.(str_starts_with($cle, 'id:') ? ' (identifiant « '.substr($cle, 3).' »)' : '').' : '.implode(', ', array_column(array_filter($lignes, fn ($l) => $l['cle'] === $cle), 'libelle')).'.';
        }

        return [$lignes, $erreurs];
    }

    /**
     * La correspondance nom de la feuille → entité, mise à jour avec les --organisateur donnés.
     *
     * @return array<string, string>|null nom normalisé → identifiant de l'entité
     */
    private function correspondance(array $donnees, bool $simuler, SymfonyStyle $io): ?array
    {
        $table = array_column($this->base->fetchAllAssociative('select nom, entite_id from evenement.correspondance_organisateur'), 'entite_id', 'nom');
        foreach ($donnees as $d) {
            [$nom, $entite] = array_pad(explode('=', $d, 2), 2, '');
            $ids = $this->base->fetchFirstColumn("select id from annuaire.organisation where nom = :n union all select id from annuaire.personne where nom = :n and type = 'structure'", ['n' => trim($entite)]);
            if ('' === trim($nom) || 1 !== count($ids)) {
                $io->error(sprintf('--organisateur « %s » : %s.', $d, '' === trim($nom) ? 'le nom de la feuille est vide' : (0 === count($ids) ? 'aucune organisation ni structure de ce nom' : 'plusieurs entités portent ce nom')));

                return null;
            }
            $table[Regle::normer($nom)] = $ids[0];
            $simuler || $this->base->executeStatement('insert into evenement.correspondance_organisateur (nom, entite_id) values (:n, :e) on conflict (nom) do update set entite_id = excluded.entite_id',
                ['n' => Regle::normer($nom), 'e' => $ids[0]]);
        }

        return $table;
    }

    /** Les valeurs d'un événement pour une ligne : une série, ou un événement unique si l'année est donnée. */
    private function corps(array $l, string $entite): array
    {
        $fixe = Regle::fixe($l['quand']);
        $d = ['titre' => $l['libelle'], 'organisateurs' => [['entite' => $entite, 'principal' => true]], 'valideDu' => null, 'valideAu' => null];

        return $d + ($fixe ? ['debut' => $fixe[0], 'fin' => $fixe[1], 'regle' => null] : ['debut' => null, 'fin' => null, 'regle' => trim($l['quand'])]);
    }

    private function identique(string $id, array $d): bool
    {
        $e = $this->evenements->lire($id);

        return $e['titre'] === $d['titre'] && $e['debut'] === $d['debut'] && $e['fin'] === $d['fin'] && $e['regle'] === $d['regle']
            && array_column($e['organisateurs'], 'entite') === array_column($d['organisateurs'], 'entite');
    }
}
