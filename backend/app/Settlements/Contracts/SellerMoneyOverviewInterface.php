<?php

namespace App\Settlements\Contracts;

/**
 * A seller's recent settlements and bank payouts for read-only views outside Settlements (the seller app).
 */
interface SellerMoneyOverviewInterface
{
    /**
     * @return array{
     *     settlements: list<array{id: string, orderNumber: string|null, gross: int, deductions: int, net: int, status: string, holdUntil: string|null, paidAt: string|null, createdAt: string}>,
     *     payouts: list<array{id: string, net: int, status: string, bankAccount: string, utr: string|null, paidAt: string|null, createdAt: string}>
     * }
     */
    public function recent(int $sellerId, int $limit = 20): array;
}
