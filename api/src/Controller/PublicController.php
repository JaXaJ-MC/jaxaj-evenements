<?php

namespace App\Controller;

use App\Service\Calendriers;
use App\Service\Occurrences;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La partie publique, sans connexion : les calendriers et leurs occurrences, seulement des événements
 * ouverts à tous. Un calendrier d'accès « lien » demande son secret (?jeton=) ; sans lui, il n'existe pas.
 *   GET /public/calendriers
 *   GET /public/calendriers/{slug}/occurrences?du=&au=   (ou ?annee=)
 */
final class PublicController extends AbstractController
{
    public function __construct(private Calendriers $calendriers, private Occurrences $occurrences) {}

    #[Route('/public/calendriers', methods: ['GET'])]
    public function liste(): JsonResponse
    {
        return $this->cache($this->json(array_values(array_map(
            fn ($c) => ['slug' => $c['slug'], 'titre' => $c['titre']],
            array_filter($this->calendriers->liste(), fn ($c) => 'public' === $c['acces'])))));
    }

    #[Route('/public/calendriers/{slug}/occurrences', methods: ['GET'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function occurrences(string $slug, Request $requete): JsonResponse
    {
        $c = $this->calendriers->parSlug($slug);
        $jeton = (string) $requete->query->get('jeton', '');
        if (!$c || ('lien' === $c['acces'] && !hash_equals((string) $c['jeton'], $jeton))) {
            return $this->json(['detail' => 'Calendrier inconnu.'], 404);
        }
        [$du, $au] = Periode::lire($requete);
        $definition = (array) $c['definition'];
        if ('public' === $c['acces']) {
            unset($definition['niveau']);  // un calendrier à adresse ouverte ne montre jamais de réservé
        }
        $occurrences = $this->occurrences->entre($du, $au, $definition);

        return $this->cache($this->json(['calendrier' => ['slug' => $c['slug'], 'titre' => $c['titre']],
            'occurrences' => array_map(fn ($o) => array_diff_key($o, ['ouvertJusqua' => 1, 'jourSerie' => 1]), $occurrences)]), 'public' === $c['acces']);
    }

    private function cache(JsonResponse $r, bool $public = true): JsonResponse
    {
        return $public ? $r->setPublic()->setMaxAge(300) : $r->setPrivate();
    }
}
