<?php

namespace App\Exceptions;

/**
 * Pemetaan akun kendali customer credit tidak bisa dipakai.
 *
 * Penyebab yang mungkin: pemetaan `lembaga.customer_credit_liability_coa_id`
 * kosong, menunjuk akun yang tidak ada, tidak aktif, bukan milik tenant yang
 * concerned, bukan kewajiban lancar, atau bukan kelompok kredit.
 *
 * **Tidak ada fallback** ke akun mana pun (AC-5). Akun `2106` dan `2109`
 * dilarang dipakai otomatis (AC-3, AC-4).
 */
class CustomerCreditCoaMappingException extends CustomerCreditException {}
