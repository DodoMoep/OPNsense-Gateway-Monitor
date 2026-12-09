<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory, TenantScoped;

    protected $fillable = [
        'customer_id', 'name', 'code', 'description', 'address', 'timezone', 'status',
    ];

    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id', 'site' => 'id'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<Firewall, $this> */
    public function firewalls(): HasMany
    {
        return $this->hasMany(Firewall::class);
    }

    /** @return HasMany<Collector, $this> */
    public function collectors(): HasMany
    {
        return $this->hasMany(Collector::class);
    }

    public function effectiveTimezone(): string
    {
        return $this->timezone ?: ($this->customer->timezone ?? (string) config('app.display_timezone'));
    }
}
