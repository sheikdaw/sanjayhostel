<?php
namespace App\Services;

class BankVerificationService
{
    /** Return true ONLY after authentic bank confirmation of a final incoming credit,
     * exact UTR, amount in paise, date, intended beneficiary and resident attribution.
     * Do not implement using request values alone. Provider contract not supplied.
     */
    public function verify(int $hostelId, int $residentId, string $utr, int $amountPaise, string $date): bool
    {
        return false;
    }
}
