<?php

namespace App\Billing\Exceptions;

use App\Billing\Enums\PlanLimit;
use Illuminate\Validation\ValidationException;

/**
 * Adding one more would go over the merchant's plan. A validation error on "plan", so web forms show it like any field
 * error; the API answers 422 with the code "plan_limit" (bootstrap/app.php).
 */
class PlanLimitReached extends ValidationException
{
    public PlanLimit $planLimit;

    public static function for(PlanLimit $limit, int $allowed, string $planName): self
    {
        $exception = self::withMessages(['plan' => "Your {$planName} plan allows {$limit->describe($allowed)}. Upgrade your plan to add more."]);
        $exception->planLimit = $limit;

        return $exception;
    }

    public function message(): string
    {
        return (string) ($this->errors()['plan'][0] ?? $this->getMessage());
    }
}
