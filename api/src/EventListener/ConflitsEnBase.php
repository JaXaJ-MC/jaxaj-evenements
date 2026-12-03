<?php

namespace App\EventListener;

use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Les règles garanties par PostgreSQL (doublons, références, valeurs) et les règles métier refusées
 * deviennent des réponses lisibles, pas des erreurs 500 : \DomainException → 422.
 */
#[AsEventListener(priority: 10)]
final class ConflitsEnBase
{
    private const MESSAGES = [
        '23505' => [409, 'Doublon : cet élément existe déjà.'],
        '23503' => [409, 'Référence inconnue ou encore utilisée.'],
        '23514' => [422, 'Valeur refusée par une règle de la base.'],
    ];

    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        while ($e && !$e instanceof DriverException && !$e instanceof \DomainException) {
            $e = $e->getPrevious();
        }
        if ($e instanceof \DomainException) {
            $event->setResponse($this->probleme(422, $e->getMessage()));
        } elseif ($e instanceof DriverException && isset(self::MESSAGES[$e->getSQLState()])) {
            [$statut, $detail] = self::MESSAGES[$e->getSQLState()];
            $event->setResponse($this->probleme($statut, $detail));
        }
    }

    private function probleme(int $statut, string $detail): JsonResponse
    {
        return new JsonResponse(['title' => 409 === $statut ? 'Conflit' : 'Refusé', 'status' => $statut, 'detail' => $detail],
            $statut, ['Content-Type' => 'application/problem+json']);
    }
}
