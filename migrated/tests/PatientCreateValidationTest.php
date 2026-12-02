<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PatientManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PatientManager::createPatient() input validation (no database required: every
 * case here is rejected before any query runs). Successful inserts are covered by
 * PatientSearchRegressionTest (integration suite).
 *
 * Synthetic values only; no real PII.
 */
#[Group('patients')]
final class PatientCreateValidationTest extends TestCase
{
    private const REQUIRED_ERROR = 'MRN, first name and last name are required';
    private const DOB_ERROR      = 'Invalid date of birth (expected YYYY-MM-DD)';

    public static function setUpBeforeClass(): void
    {
        // Loading the class does not open a DB connection (db_connect() is lazy).
        require_once dirname(__DIR__) . '/classes/PatientManager.php';
    }

    /**
     * @return array<string, string>
     */
    private static function validInput(): array
    {
        return [
            'mrn'        => 'TEST-0001',
            'first_name' => 'Test',
            'last_name'  => 'Patient',
            'dob'        => '1985-06-15',
            'gender'     => 'F',
        ];
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function missingRequiredFields(): array
    {
        return [
            'mrn empty'              => ['mrn', ''],
            'mrn whitespace only'    => ['mrn', '   '],
            'first_name missing'     => ['first_name', null],
            'last_name array-valued' => ['last_name', ['x']],
        ];
    }

    #[Test]
    #[DataProvider('missingRequiredFields')]
    public function requiredFieldsMustBePresent(string $field, mixed $value): void
    {
        $input = self::validInput();
        if ($value === null) {
            unset($input[$field]);
        } else {
            $input[$field] = $value;
        }

        self::assertSame(['error' => self::REQUIRED_ERROR], (new PatientManager(1))->createPatient($input));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidDobs(): array
    {
        return [
            'not a date'          => ['not-a-date'],
            'slashes'             => ['1985/06/15'],
            'day overflow'        => ['2020-02-30'],
            'month 13'            => ['1985-13-01'],
            'trailing data'       => ['1985-06-15x'],
            'zero date'           => ['0000-00-00'],
            'before 1900'         => ['1899-12-31'],
            'in the future'       => [(new \DateTimeImmutable('tomorrow'))->format('Y-m-d')],
            'legacy "0" sentinel' => ['0'],
        ];
    }

    #[Test]
    #[DataProvider('invalidDobs')]
    public function invalidDateOfBirthIsRejected(string $dob): void
    {
        $input = ['dob' => $dob] + self::validInput();

        self::assertSame(['error' => self::DOB_ERROR], (new PatientManager(1))->createPatient($input));
    }

    #[Test]
    public function unknownGenderIsRejected(): void
    {
        $input = ['gender' => 'X'] + self::validInput();

        self::assertSame(['error' => 'Invalid gender'], (new PatientManager(1))->createPatient($input));
    }
}
