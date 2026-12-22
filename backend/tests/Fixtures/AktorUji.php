<?php

namespace Tests\Fixtures;

/**
 * Id aktor uji yang dipakai bersama oleh test pajak.
 *
 * Dipisah dari trait supaya konstanta bisa dirujuk langsung dari kelas
 * test — konstanta trait tidak boleh diakses lewat nama trait.
 *
 * UUID ini **sengaja berbeda** dari UUID aktor yang dipakai test lain
 * (`00000000-0000-0000-0000-000000000001`): UUID itu dipakai test
 * baseline yang membuat baris `akun_pengguna` sendiri dengan atribut
 * berbeda, dan dua baris dengan id sama akan bentrok.
 */
final class AktorUji
{
    public const ID = '00000000-0000-4000-8000-00000000c3b0';
}
