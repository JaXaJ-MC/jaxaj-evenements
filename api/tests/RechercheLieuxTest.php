<?php

namespace App\Tests;

use App\Service\RechercheLieux;
use PHPUnit\Framework\TestCase;

/** La lecture des réponses de Google Places (le réseau lui-même n'est pas appelé). */
class RechercheLieuxTest extends TestCase
{
    public function testSuggestions(): void
    {
        $reponse = ['suggestions' => [
            ['placePrediction' => ['placeId' => 'ChIJabcdefghij', 'structuredFormat' => ['mainText' => ['text' => 'Salle des fêtes'], 'secondaryText' => ['text' => 'Pau, France']]]],
            ['queryPrediction' => ['text' => ['text' => 'ignorée']]],
        ]];
        self::assertSame([['id' => 'ChIJabcdefghij', 'nom' => 'Salle des fêtes', 'detail' => 'Pau, France']], RechercheLieux::suggestions($reponse));
        self::assertSame([], RechercheLieux::suggestions([]));
    }

    public function testDetail(): void
    {
        $lieu = RechercheLieux::lire([
            'id' => 'ChIJabcdefghij', 'displayName' => ['text' => 'Salle des fêtes'], 'formattedAddress' => '1 rue X, 64000 Pau, France',
            'location' => ['latitude' => 43.2951234567, 'longitude' => -0.3707],
            'addressComponents' => [
                ['longText' => 'Pau', 'shortText' => 'Pau', 'types' => ['locality', 'political']],
                ['longText' => 'Pyrénées-Atlantiques', 'shortText' => '64', 'types' => ['administrative_area_level_2', 'political']],
                ['longText' => 'France', 'shortText' => 'FR', 'types' => ['country', 'political']],
            ],
        ], 'ChIJabcdefghij');
        self::assertSame(['ChIJabcdefghij', 'Salle des fêtes', 'Pau', 'Pyrénées-Atlantiques', 'FR', 43.295123, -0.3707],
            [$lieu['googlePlaceId'], $lieu['nom'], $lieu['commune'], $lieu['departement'], $lieu['pays'], $lieu['latitude'], $lieu['longitude']]);
    }

    public function testSansCle(): void
    {
        self::assertFalse((new RechercheLieux(null))->disponible());
        self::assertFalse((new RechercheLieux(' '))->disponible());
        self::assertTrue((new RechercheLieux('abc'))->disponible());
    }
}
