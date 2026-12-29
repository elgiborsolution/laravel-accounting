<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use ESolution\LaravelAccounting\Tests\TestCase;

/** NPWP / NIK / NITKU / faktur / masa / billing / NTPN formats (compliance reference §4.2-§4.5). */
class TaxIdentityTest extends TestCase
{
    public function test_npwp_is_16_digits_and_legacy_15_is_normalised(): void
    {
        $this->assertSame('0012345678901000', TaxIdentity::normalizeNpwp('01.234.567.8-901.000'));
        $this->assertSame('3201012345678901', TaxIdentity::normalizeNpwp('3201012345678901'));
        $this->assertNull(TaxIdentity::npwpError(TaxIdentity::normalizeNpwp('01.234.567.8-901.000')));
        $this->assertNotNull(TaxIdentity::npwpError(TaxIdentity::normalizeNpwp('12345678901234')));
        $this->assertNotNull(TaxIdentity::npwpError('320101234567890A'));
    }

    public function test_nik_nitku_formats(): void
    {
        $this->assertNull(TaxIdentity::nikError('3201012345678901'));
        $this->assertNotNull(TaxIdentity::nikError('320101234567890'));
        $this->assertNull(TaxIdentity::nitkuError('0012345678901000000000', '0012345678901000'));
        $this->assertNotNull(TaxIdentity::nitkuError('0012345678901000000000', '0099999999999999'), 'NITKU must start with the NPWP');
        $this->assertNotNull(TaxIdentity::nitkuError('001234567890100000000'));
    }

    public function test_faktur_number_17_digits_with_matching_kode(): void
    {
        $this->assertNull(TaxIdentity::fakturError('04002600000000123', '04'));
        $this->assertNotNull(TaxIdentity::fakturError('04002600000000123', '01'));
        $this->assertNotNull(TaxIdentity::fakturError('11002600000000123'));
        $this->assertNotNull(TaxIdentity::fakturError('0400260000000012'));
        $this->assertNull(TaxIdentity::documentNumberError('faktur', '04.00-26.00000000123', '04'));
    }

    public function test_masa_billing_ntpn_and_other_documents(): void
    {
        $this->assertNull(TaxIdentity::masaError('2026-12'));
        $this->assertNotNull(TaxIdentity::masaError('2026-13'));
        $this->assertNotNull(TaxIdentity::masaError('2026-1'));
        $this->assertSame(3, TaxIdentity::masaDiff('2026-11', '2027-02'));
        $this->assertNull(TaxIdentity::documentNumberError('billing', '123456789012345'));
        $this->assertNotNull(TaxIdentity::documentNumberError('billing', '12345678901234'));
        $this->assertNull(TaxIdentity::documentNumberError('ssp', 'A1B2C3D4E5F6G7H8'));
        $this->assertNotNull(TaxIdentity::documentNumberError('ssp', 'a1b2c3d4e5f6g7h8'));
        $this->assertNull(TaxIdentity::documentNumberError('bupot_bppu', '2600000123'));
        $this->assertNotNull(TaxIdentity::documentNumberError('bupot_bppu', '=cmd|calc'));
    }

    public function test_messages_are_indonesian_by_default_and_english_on_request(): void
    {
        app()->setLocale('id');
        $this->assertSame('NPWP harus 16 digit (NPWP 15 digit lama dinormalisasi dengan awalan 0).', TaxIdentity::npwpError('123'));
        $this->assertSame('Masa pajak harus berformat YYYY-MM.', TaxIdentity::masaError('2026'));
        app()->setLocale('en');
        $this->assertSame('The tax period must use the YYYY-MM format.', TaxIdentity::masaError('2026'));
    }
}
