<?php

namespace App\Models;

use App\Domain\Entitlements\Entitlements;
use App\Domain\Plans\ProductCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, int|bool>|null $limits
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property CarbonImmutable|null $paid_through
 */
class Subscription extends Model
{
    use HasUlids;

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    protected $fillable = ['organization_id', 'product_id', 'plan_id', 'status', 'price_minor', 'currency', 'limits', 'period_start', 'period_end', 'organization_product_id', 'plan_version_id', 'access_kind', 'current_period_id', 'billing_interval', 'paid_through', 'grace_ends_at', 'auto_renew', 'cancel_at_period_end', 'canceled_at', 'ended_at', 'administratively_suspended'];

    /** @var array<string,int|bool>|null */
    private ?array $pendingLimits = null;

    private bool $periodChanged = false;

    protected static function booted(): void
    {
        static::saving(function (self $subscription): void {
            $subscription->periodChanged = $subscription->isDirty(['period_start', 'period_end', 'access_kind', 'plan_version_id']);
        });
        static::saved(function (self $subscription): void {
            if ($subscription->pendingLimits === null) {
                return;
            }
            $values = [...ProductCatalog::defaults(), ...$subscription->pendingLimits];
            $subscription->pendingLimits = null;
            if (! $subscription->period_start || ! $subscription->period_end) {
                throw new \LogicException('Access dates required for entitlement snapshots.');
            }
            $period = $subscription->currentPeriod()->first();
            if (! $period || $subscription->periodChanged) {
                $period = $subscription->periods()->create(['organization_id' => $subscription->organization_id, 'plan_version_id' => $subscription->plan_version_id, 'starts_at' => $subscription->period_start, 'ends_at' => $subscription->period_end, 'access_kind' => $subscription->access_kind ?? 'legacy', 'price_minor' => $subscription->price_minor, 'currency' => $subscription->currency]);
                $subscription->forceFill(['current_period_id' => $period->id])->saveQuietly();
            }
            $features = ProductFeature::where('product_id', $subscription->product_id)->get();
            $pivot = [];
            foreach ($features as $feature) {
                $key = array_search($feature->code, ProductCatalog::MAP, true);
                if ($key !== false) {
                    $pivot[$feature->id] = ['organization_id' => $subscription->organization_id, 'value' => (int) $values[$key]];
                }
            }
            $period->features()->sync($pivot);
        });
    }

    /** @param array<string,int|bool> $values */
    public function setLimitsAttribute(array $values): void
    {
        $this->pendingLimits = $values;
    }

    /** @return array<string,int|bool>|null */
    public function getLimitsAttribute(): ?array
    {
        if ($this->pendingLimits !== null) {
            return $this->pendingLimits;
        }
        $values = $this->contractLimits();

        return $values === null ? null : app(Entitlements::class)->effective($this, $values);
    }

    /** @return array<string,int|bool>|null Contractual allowance, excluding temporary overrides. */
    public function contractLimits(): ?array
    {
        if ($this->pendingLimits !== null) {
            return $this->pendingLimits;
        }
        if (! $this->current_period_id) {
            return null;
        }
        $values = [];
        foreach ($this->currentPeriod()->firstOrFail()->features as $feature) {
            $key = array_search($feature->code, ProductCatalog::MAP, true);
            if ($key !== false) {
                $value = $feature->getRelation('pivot')->getAttribute('value');
                $values[$key] = $feature->type === 'boolean' ? (bool) $value : (int) $value;
            }
        }

        return $values;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['period_start' => 'immutable_datetime', 'period_end' => 'immutable_datetime', 'price_minor' => 'integer', 'paid_through' => 'immutable_datetime', 'grace_ends_at' => 'immutable_datetime', 'canceled_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'administratively_suspended' => 'boolean', 'auto_renew' => 'boolean', 'cancel_at_period_end' => 'boolean'];
    }

    /** @return HasMany<SubscriptionPeriod,$this> */
    public function periods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }

    /** @return BelongsTo<OrganizationProduct,$this> */
    public function ownership(): BelongsTo
    {
        return $this->belongsTo(OrganizationProduct::class, 'organization_product_id');
    }

    /** @return BelongsTo<SubscriptionPeriod,$this> */
    public function currentPeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class, 'current_period_id');
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
