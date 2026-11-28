<?php

namespace App\Fees\Services;

use App\Fees\Models\FeeSchedule;
use App\Fees\Models\FeeShippingSlab;
use App\Shared\Enums\ShippingZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Khilauna's flat shipping rate for sellers (docs/prompts/settlement-pricing.md): "up to X grams = ₹Y, then +₹Z per
 * extra kg (or part of one)", the same in every zone. Saving it clones the active Fee Schedule, replaces only its
 * shipping slabs and activates the clone, so commission and the other fees are untouched and old orders keep the
 * schedule they were placed under. Money in paise, before GST.
 */
class FlatShippingRateService
{
    /** Slabs are written up to this weight; above it the last slab's price applies */
    public const MAX_KG = 50;

    public function __construct(private readonly FeeScheduleService $schedules) {}

    /**
     * The flat rate read back from the active schedule's national slabs (null when there is no schedule).
     *
     * @return array{base_grams: int, base_paise: int, per_kg_paise: int, flat: bool}|null
     */
    public function current(): ?array
    {
        $schedule = $this->schedules->getActiveSchedule();
        if ($schedule === null) {
            return null;
        }
        $slabs = $schedule->shippingSlabs()->orderBy('min_weight_grams')->get();
        $national = $slabs->where('zone', ShippingZone::National)->values();
        $first = $national->first();
        if ($first === null) {
            return null;
        }
        $second = $national->get(1);
        // Flat = every zone has the same slabs as national
        $flat = $slabs->groupBy(fn ($s) => $s->zone->value)->every(
            fn ($zoneSlabs) => $zoneSlabs->map(fn ($s) => [$s->min_weight_grams, $s->max_weight_grams, $s->fee_amount])->values()->all()
                === $national->map(fn ($s) => [$s->min_weight_grams, $s->max_weight_grams, $s->fee_amount])->all()
        );

        return [
            'base_grams' => (int) ($first->max_weight_grams ?? 0),
            'base_paise' => (int) $first->fee_amount,
            'per_kg_paise' => $second !== null ? (int) $second->fee_amount - (int) $first->fee_amount : 0,
            'flat' => $flat,
        ];
    }

    /** What a parcel of this charged weight pays under the given rate (before GST). */
    public static function priceFor(int $grams, int $baseGrams, int $basePaise, int $perKgPaise): int
    {
        if ($grams <= $baseGrams) {
            return $basePaise;
        }
        $extraKg = (int) ceil(($grams - $baseGrams) / 1000);

        return $basePaise + min($extraKg, (int) ceil((self::MAX_KG * 1000 - $baseGrams) / 1000)) * $perKgPaise;
    }

    /**
     * Activate a new schedule with this flat rate. Returns the new schedule.
     */
    public function apply(int $baseGrams, int $basePaise, int $perKgPaise, ?int $adminId = null): FeeSchedule
    {
        if ($baseGrams < 100 || $baseGrams > 10000 || $basePaise < 0 || $perKgPaise < 0) {
            throw new DomainException('Give a base weight between 100 g and 10 kg, and amounts of ₹0 or more.');
        }
        $active = $this->schedules->getActiveSchedule();
        if ($active === null) {
            throw new DomainException('There is no active Fee Schedule to update. Create one first.');
        }

        return DB::transaction(function () use ($active, $baseGrams, $basePaise, $perKgPaise, $adminId) {
            $clone = $this->schedules->cloneSchedule($active->load(['commissionSlabs', 'closingSlabs', 'shippingSlabs', 'collectionRules']));
            FeeShippingSlab::where('fee_schedule_id', $clone->id)->delete();

            $slabs = [[0, $baseGrams, $basePaise]];
            $from = $baseGrams;
            $step = 1;
            while ($from < self::MAX_KG * 1000) {
                $to = $from + 1000;
                $slabs[] = [$from + 1, $to >= self::MAX_KG * 1000 ? null : $to, $basePaise + $step * $perKgPaise];
                $from = $to;
                $step++;
            }
            foreach ([ShippingZone::Local, ShippingZone::Regional, ShippingZone::National] as $zone) {
                foreach ($slabs as $i => [$min, $max, $fee]) {
                    FeeShippingSlab::create([
                        'fee_schedule_id' => $clone->id, 'zone' => $zone, 'min_weight_grams' => $min, 'max_weight_grams' => $max,
                        'fee_amount' => $fee, 'is_default' => $i === 0,
                    ]);
                }
            }
            if ($adminId !== null) {
                $clone->update(['updated_by_id' => $adminId]);
            }

            return $this->schedules->activateSchedule($clone->fresh());
        });
    }
}
