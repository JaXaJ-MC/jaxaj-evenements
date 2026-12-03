<?php

namespace App\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;

/**
 * Utilisateur reconstruit à partir du JWT émis par l'appli comptes.
 * Droits : « application:role » ou « application:role:perimetre » (UUID d'une entité de l'annuaire).
 * Cette application lit ceux qui commencent par « evenements: ».
 */
final class Utilisateur implements JWTUserInterface
{
    public const ADMIN = 'ROLE_EVENEMENTS_ADMIN';

    private function __construct(
        private string $email,
        private ?string $compte,
        private ?string $personne,
        private array $droits,
    ) {}

    public static function createFromPayload($username, array $payload): self
    {
        return new self($username, $payload['compte'] ?? null, $payload['personne'] ?? null,
            array_values(array_filter($payload['droits'] ?? [], 'is_string')));
    }

    public function getUserIdentifier(): string { return $this->email; }
    public function getCompte(): ?string { return $this->compte; }
    public function getPersonne(): ?string { return $this->personne; }
    public function getDroits(): array { return $this->droits; }

    /** ROLE_EVENEMENTS_ADMIN pour « evenements:admin » (tout : événements, lieux, calendriers). */
    public function getRoles(): array
    {
        return in_array('evenements:admin', $this->droits, true) ? ['ROLE_USER', self::ADMIN] : ['ROLE_USER'];
    }

    public function eraseCredentials(): void {}
}
