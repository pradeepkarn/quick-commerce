<?php

namespace App\Alerts\Models;

use App\Alerts\OrderAlerts;
use Illuminate\Database\Eloquent\Model;

/**
 * Who gets the owner's order alerts and which kinds are switched on (docs/prompts/order-alerts.md, R3). One row.
 *
 * @property int $id
 * @property list<string>|null $recipients
 * @property list<string>|null $kinds switched-on keys of OrderAlerts::KINDS; null = all
 */
class OrderAlertSetting extends Model
{
    protected $fillable = ['recipients', 'kinds'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['recipients' => 'array', 'kinds' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self(['recipients' => [], 'kinds' => array_keys(OrderAlerts::KINDS)]);
    }

    /** @return list<string> */
    public function recipientList(): array
    {
        return array_values(array_filter((array) $this->recipients, fn (string $e) => $e !== ''));
    }

    public function wants(string $kind): bool
    {
        return $this->kinds === null || in_array($kind, (array) $this->kinds, true);
    }
}
