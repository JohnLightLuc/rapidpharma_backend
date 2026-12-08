<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    #[TestWith(['0708123456'])]
    #[TestWith(['07 08 12 34 56'])]
    #[TestWith(['07.08-12 34 56'])]
    #[TestWith(['+225 07 08 12 34 56'])]
    #[TestWith(['002250708123456'])]
    #[TestWith(['2250708123456'])]
    public function test_same_number_has_one_form(string $input): void
    {
        $this->assertSame('0708123456', Phone::normalize($input));
    }

    #[TestWith(['2722521840'])] // fixe
    #[TestWith(['08123456'])] // ancien format à 8 chiffres
    #[TestWith(['+33612345678'])]
    #[TestWith(['070812345a'])]
    #[TestWith([''])]
    public function test_other_numbers_are_not_mobiles(string $input): void
    {
        $this->assertDoesNotMatchRegularExpression(Phone::MOBILE, Phone::normalize($input));
    }
}
