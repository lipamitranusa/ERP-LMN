<?php

namespace App\Exceptions;

/**
 * Skenario customer credit **BLOCKED** — kebijakannya belum diputuskan.
 *
 * Contoh: refund sebelumnya yang tidak punya jejak akuntansi (ACC-05), atau
 * invoice yang memuat komponen pajak yang perlakuannya belum disetujui
 * (ADR-11/12/16).
 *
 * Skenario seperti ini **tidak boleh** dieksekusi dan **tidak boleh**
 * dijadikan expectation akuntansi. Yang boleh dilakukan adalah berhenti
 * dengan pesan yang jelas dan disertai investigasi.
 */
class CustomerCreditBlockedException extends CustomerCreditException {}
