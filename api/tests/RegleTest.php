<?php

namespace App\Tests;

use App\Service\Regle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** La grammaire de la feuille du calendrier, avec les exemples de son README. */
class RegleTest extends TestCase
{
    private function jours(string $regle, int $annee = 2027): array
    {
        return array_map(fn ($o) => $o[0]->format('Y-m-d').($o[0] == $o[1] ? '' : '..'.$o[1]->format('Y-m-d')), Regle::occurrences($regle, $annee));
    }

    public function testDatesEtPeriodes(): void
    {
        self::assertSame(['2027-03-13'], $this->jours('2027-03-13'));
        self::assertSame(['2027-03-13'], $this->jours('13/03/2027'));
        self::assertSame(['2027-03-13'], $this->jours('13 mars'));
        self::assertSame(['2028-03-13'], $this->jours('13 mars', 2028), 'une date sans année vaut pour toutes les années');
        self::assertSame(['2027-03-13'], $this->jours('sam. 13 mars 2027'));
        self::assertSame(['2027-09-10..2027-09-12'], $this->jours('2027-09-10..2027-09-12'));
        self::assertSame(['2027-04-10..2027-04-11'], $this->jours('10/04 au 11/04'));
        self::assertSame(['2027-09-10..2027-09-12'], $this->jours('10 au 12 septembre'));
        self::assertSame(['2028-02-29'], $this->jours('29/02', 2028));
    }

    public function testRythmesMensuels(): void
    {
        $deuxiemes = $this->jours('2e vendredi');
        self::assertCount(12, $deuxiemes);
        self::assertSame(['2027-01-08', '2027-02-12'], array_slice($deuxiemes, 0, 2));
        self::assertCount(10, $this->jours('dernier vendredi sauf juillet, août'));
        self::assertNotContains('2027-07-30', $this->jours('dernier vendredi sauf juillet, août'));
        self::assertCount(52, $this->jours('chaque mardi'));
        self::assertSame($this->jours('chaque mardi'), $this->jours('tous les mardis'));
        self::assertSame(['2027-01-05', '2027-01-12'], array_slice($this->jours('chaque mardi'), 0, 2));
    }

    public function testJourDeLAnneeEtWeekEnd(): void
    {
        self::assertSame(['2027-01-30'], $this->jours('dernier samedi de janvier'));
        self::assertSame(['2027-04-03'], $this->jours("1er samedi d'avril"));
        self::assertSame(['2027-01-09..2027-01-10'], $this->jours('2e week-end de janvier'));
        self::assertSame(['2027-01-09..2027-01-10'], $this->jours('2e weekend en janvier'));
        self::assertCount(12, $this->jours('2e week-end'));
    }

    public function testMensuelOuAnnuel(): void
    {
        self::assertTrue(Regle::estMensuelle('2e vendredi'));
        self::assertTrue(Regle::estMensuelle('dernier vendredi sauf juillet, août'));
        self::assertFalse(Regle::estMensuelle('dernier samedi de janvier'));
        self::assertFalse(Regle::estMensuelle('13 mars'));
    }

    #[DataProvider('invalides')]
    public function testRegleIncomprise(string $regle): void
    {
        self::assertNotNull(Regle::valider($regle));
    }

    public static function invalides(): array
    {
        return [['n\'importe quoi'], [''], ['31/02'], ['2027-09-12..2027-09-10'], ['1 au 2 au 3 mars'], ['dernier vendredi sauf blorg'], ['10/04/2027 au 10/05/2028']];
    }

    public function testRegleComprise(): void
    {
        self::assertNull(Regle::valider('2e vendredi'));
        self::assertNull(Regle::valider('29/02'));
    }
}
