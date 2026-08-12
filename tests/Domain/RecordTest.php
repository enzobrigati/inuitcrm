<?php

declare(strict_types=1);

/*
 * This file is part of the inuitcrm project.
 *
 * (c) Enzo Brigati <pro.enzobrg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Domain;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidRecord;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Domain\Record;
use DateTimeImmutable;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

final class RecordTest extends TestCase
{
    public function testNewHasNoIdentity(): void
    {
        $record = Record::new(['langue' => 'fr']);

        self::assertNull($record->id);
        self::assertSame('fr', $record->get('langue'));
    }

    public function testPersistedCarriesIdentity(): void
    {
        self::assertSame(42, Record::persisted(42, ['langue' => 'fr'])->id);
    }

    public function testHasDistinguishesAbsentFromNull(): void
    {
        $record = Record::new(['tarif' => null]);

        self::assertTrue($record->has('tarif'));   // présent, valeur null
        self::assertFalse($record->has('langue')); // absent
    }

    public function testGetThrowsOnAbsentField(): void
    {
        $this->expectException(OutOfBoundsException::class);

        Record::new([])->get('langue');
    }

    public function testValuesReturnsWholeBag(): void
    {
        $record = Record::new(['langue' => 'fr', 'tarif' => 1500]);

        self::assertSame(['langue' => 'fr', 'tarif' => 1500], $record->values());
    }

    public function testSetMutatesValue(): void
    {
        $record = Record::persisted(1, ['langue' => 'fr']);
        $record->set('langue', 'en');

        self::assertSame('en', $record->get('langue'));
    }

    public function testPersistedRecordStartsClean(): void
    {
        self::assertSame([], Record::persisted(1, ['langue' => 'fr'])->changes());
    }

    public function testChangesTracksModifiedFieldsOnly(): void
    {
        $record = Record::persisted(1, ['langue' => 'fr', 'capacite' => 10]);
        $record->set('langue', 'en');

        self::assertSame(['langue' => 'en'], $record->changes());
    }

    public function testNewRecordCountsEveryValueAsChange(): void
    {
        // Pas d'origine → tout est « neuf ».
        self::assertSame(['langue' => 'fr'], Record::new(['langue' => 'fr'])->changes());
    }

    public function testSettingBackToOriginalClearsChange(): void
    {
        $record = Record::persisted(1, ['langue' => 'fr']);
        $record->set('langue', 'en');
        $record->set('langue', 'fr'); // revenu à l'origine

        self::assertSame([], $record->changes());
    }

    public function testEqualDateValueIsNotAChange(): void
    {
        $record = Record::persisted(1, ['date' => new DateTimeImmutable('2026-07-01')]);
        $record->set('date', new DateTimeImmutable('2026-07-01')); // instance distincte, même valeur

        self::assertSame([], $record->changes()); // <=> compare par valeur → pas de faux changement
    }

    public function testValidateAcceptsCompleteRecord(): void
    {
        $this->expectNotToPerformAssertions();

        Record::new(['langue' => 'fr', 'tarif' => null])->validateAgainst(self::visite());
    }

    public function testValidateRejectsUnknownField(): void
    {
        $this->expectException(InvalidRecord::class);

        // Vaut aussi pour une colonne système : elle n'est pas un champ déclaré.
        Record::new(['langue' => 'fr', 'owner_id' => 1])->validateAgainst(self::visite());
    }

    public function testValidateRejectsMissingRequiredField(): void
    {
        $this->expectException(InvalidRecord::class);

        Record::new(['tarif' => 1500])->validateAgainst(self::visite());
    }

    /** Un update ne touche que ce qu'il déclare : l'absence d'un requis n'est pas une faute. */
    public function testValidateChangesAcceptsPartialSet(): void
    {
        $this->expectNotToPerformAssertions();

        $record = Record::persisted(1, ['langue' => 'fr', 'tarif' => 1500]);
        $record->set('tarif', 2000);

        $record->validateChangesAgainst(self::visite());
    }

    public function testValidateChangesRejectsNullOnRequiredField(): void
    {
        $record = Record::persisted(1, ['langue' => 'fr']);
        $record->set('langue', null);

        $this->expectException(InvalidRecord::class);

        $record->validateChangesAgainst(self::visite());
    }

    private static function visite(): EntityDefinition
    {
        return new EntityDefinition('visite', [
            new FieldDefinition('langue', FieldType::String),
            new FieldDefinition('tarif', FieldType::Money, nullable: true),
        ]);
    }
}
