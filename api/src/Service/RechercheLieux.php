<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Recherche d'un lieu dans Google Maps (Places API, nouvelle version) pour pré-remplir la fiche d'un lieu.
 * La clé reste sur le serveur (`GOOGLE_PLACES_KEY`, jamais dans le dépôt) ; sans elle, la recherche est
 * simplement indisponible. Seul l'identifiant du lieu (place_id) est conservé : le reste est repris
 * dans la fiche après relecture par la personne qui saisit.
 */
class RechercheLieux
{
    private const BASE = 'https://places.googleapis.com/v1';

    public function __construct(#[Autowire(env: 'default::GOOGLE_PLACES_KEY')] private ?string $cle = null) {}

    public function disponible(): bool
    {
        return null !== $this->cle && '' !== trim($this->cle);
    }

    /**
     * @return list<array{id: string, nom: string, detail: string}>
     */
    public function chercher(string $texte, ?string $session): array
    {
        $corps = ['input' => $texte, 'languageCode' => 'fr'];
        if ($session) {
            $corps['sessionToken'] = $session;
        }

        return self::suggestions($this->appeler('POST', '/places:autocomplete', $corps));
    }

    /** @return array<string, mixed> */
    public function detail(string $placeId, ?string $session): array
    {
        $requete = '/places/'.rawurlencode($placeId).'?languageCode=fr'.($session ? '&sessionToken='.rawurlencode($session) : '');

        return self::lire($this->appeler('GET', $requete, null, 'id,displayName,formattedAddress,location,addressComponents'), $placeId);
    }

    /** @return list<array{id: string, nom: string, detail: string}> */
    public static function suggestions(array $reponse): array
    {
        $resultat = [];
        foreach ($reponse['suggestions'] ?? [] as $s) {
            $p = $s['placePrediction'] ?? null;
            if (!is_array($p) || empty($p['placeId'])) {
                continue;
            }
            $resultat[] = [
                'id' => (string) $p['placeId'],
                'nom' => (string) ($p['structuredFormat']['mainText']['text'] ?? $p['text']['text'] ?? ''),
                'detail' => (string) ($p['structuredFormat']['secondaryText']['text'] ?? ''),
            ];
        }

        return $resultat;
    }

    /** Les champs d'un lieu du club tirés de la réponse de Google. */
    public static function lire(array $r, string $placeId): array
    {
        $composant = function (array $types, string $champ = 'longText') use ($r): ?string {
            foreach ($r['addressComponents'] ?? [] as $c) {
                if (array_intersect($types, $c['types'] ?? [])) {
                    return $c[$champ] ?? null;
                }
            }

            return null;
        };

        return [
            'googlePlaceId' => (string) ($r['id'] ?? $placeId),
            'nom' => (string) ($r['displayName']['text'] ?? ''),
            'adresse' => $r['formattedAddress'] ?? null,
            'commune' => $composant(['locality', 'postal_town', 'administrative_area_level_3']),
            'departement' => $composant(['administrative_area_level_2']),
            'pays' => $composant(['country'], 'shortText'),
            'latitude' => isset($r['location']['latitude']) ? round((float) $r['location']['latitude'], 6) : null,
            'longitude' => isset($r['location']['longitude']) ? round((float) $r['location']['longitude'], 6) : null,
        ];
    }

    /** @return array<string, mixed> */
    protected function appeler(string $methode, string $chemin, ?array $corps = null, ?string $champs = null): array
    {
        if (!$this->disponible()) {
            throw new \RuntimeException('La recherche Google n\'est pas configurée.');
        }
        $entetes = ['Content-Type: application/json', 'X-Goog-Api-Key: '.trim((string) $this->cle)];
        if ($champs) {
            $entetes[] = 'X-Goog-FieldMask: '.$champs;
        }
        $contexte = stream_context_create([
            'http' => ['method' => $methode, 'header' => implode("\r\n", $entetes), 'content' => null === $corps ? '' : json_encode($corps), 'timeout' => 8, 'ignore_errors' => true],
            // IPv4 seulement : la clé est restreinte à l'adresse IPv4 du serveur.
            'socket' => ['bindto' => '0:0'],
        ]);
        $texte = @file_get_contents(self::BASE.$chemin, false, $contexte);
        if (false === $texte) {
            throw new \RuntimeException('Google Maps ne répond pas.');
        }
        $json = json_decode($texte, true);
        if (!is_array($json)) {
            throw new \RuntimeException('Réponse de Google Maps illisible.');
        }
        if (isset($json['error'])) {
            throw new \RuntimeException('Google Maps : '.($json['error']['message'] ?? 'erreur').'.');
        }

        return $json;
    }
}
