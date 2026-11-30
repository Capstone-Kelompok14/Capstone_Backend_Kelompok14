<?php

namespace App\Support;

/**
 * Penyaring alamat email tujuan. Domain dengan TLD cadangan RFC 2606 (.test, .example, .invalid, .localhost)
 * tidak pernah ada, sehingga email ke sana pasti bounce dan merusak reputasi pengirim (Brevo).
 * Akun demo seeder memakai @intellisys.test, jadi semua jalur email harus melewatinya.
 */
class AlamatEmail
{
    /** @var list<string> */
    public const TLD_CADANGAN = ['test', 'example', 'invalid', 'localhost'];

    /** True bila email boleh benar-benar dikirim ke alamat ini. */
    public static function bisaDikirim(?string $email): bool
    {
        $domain = strtolower(rtrim((string) substr((string) strrchr((string) $email, '@'), 1), '.'));
        if ($domain === '') {
            return false;
        }

        $tld = substr((string) strrchr('.'.$domain, '.'), 1);

        return ! in_array($tld, self::TLD_CADANGAN, true);
    }
}
