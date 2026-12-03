<?php

namespace App\Controller;

use App\Security\Utilisateur;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Lieux réutilisables (administration) : une salle, une commune, plus tard un point de départ ou une étape.
 *   GET /api/lieux, POST /api/lieux, PATCH et DELETE /api/lieux/{id}   { nom, commune, departement, pays, latitude, longitude }
 */
#[IsGranted(Utilisateur::ADMIN)]
final class LieuxController extends AbstractController
{
    public function __construct(private Connection $base) {}

    #[Route('/api/lieux', methods: ['GET'])]
    public function liste(): JsonResponse
    {
        return $this->json($this->base->fetchAllAssociative('select id, nom, commune, departement, pays, latitude, longitude from evenement.lieu order by nom'));
    }

    #[Route('/api/lieux', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        $d = $this->valeurs($requete);
        $id = (string) Uuid::v7();
        $this->base->transactional(fn () => $this->base->insert('evenement.lieu', ['id' => $id] + $d));

        return $this->json(['id' => $id], 201);
    }

    #[Route('/api/lieux/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        $d = $this->valeurs($requete, $this->base->fetchAssociative('select nom, commune, departement, pays, latitude, longitude from evenement.lieu where id = :i', ['i' => $id]) ?: null);

        return $this->base->transactional(fn () => $this->base->update('evenement.lieu', $d, ['id' => $id]))
            ? $this->json(['id' => $id]) : $this->json(['detail' => 'Lieu inconnu.'], 404);
    }

    #[Route('/api/lieux/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        // Refusé (409) s'il sert à un événement ou à une exception.
        return $this->base->transactional(fn () => $this->base->delete('evenement.lieu', ['id' => $id]))
            ? $this->json(null, 204) : $this->json(['detail' => 'Lieu inconnu.'], 404);
    }

    /** Les champs du lieu, vérifiés ; en modification, ceux qui ne sont pas donnés restent ce qu'ils étaient. */
    private function valeurs(Request $requete, ?array $actuel = null): array
    {
        $d = (json_decode($requete->getContent(), true) ?: []) + ($actuel ?? ['pays' => 'FR']);
        $texte = fn (string $c, int $max = 120) => '' === ($v = mb_substr(trim((string) ($d[$c] ?? '')), 0, $max)) ? null : $v;
        $nom = $texte('nom', 150);
        if (null === $nom) {
            throw new \DomainException('nom : le nom du lieu est obligatoire.');
        }
        $pays = strtoupper((string) ($d['pays'] ?? 'FR'));
        if (!preg_match('/^[A-Z]{2}$/', $pays)) {
            throw new \DomainException('pays : code ISO à deux lettres (FR, ES…).');
        }
        $lat = $d['latitude'] ?? null;
        $lon = $d['longitude'] ?? null;
        if ((null === $lat) !== (null === $lon) || (null !== $lat && (!is_numeric($lat) || !is_numeric($lon) || abs($lat) > 90 || abs($lon) > 180))) {
            throw new \DomainException('latitude et longitude vont ensemble (degrés décimaux).');
        }

        return ['nom' => $nom, 'commune' => $texte('commune'), 'departement' => $texte('departement', 60), 'pays' => $pays, 'latitude' => $lat, 'longitude' => $lon];
    }
}
