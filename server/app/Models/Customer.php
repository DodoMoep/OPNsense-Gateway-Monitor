<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use App\Models\User as UserModel;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, TenantScoped;

    protected $fillable = [
        'name', 'customer_number', 'description', 'contact_name', 'contact_email',
        'contact_phone', 'status', 'timezone', 'notifications_enabled',
    ];

    protected $casts = ['notifications_enabled' => 'boolean'];

    /** Logo for e-mails/reports (base64); served via BrandingController by logo_key. */
    protected $hidden = ['logo_data'];

    public static function tenantColumns(): array
    {
        return ['customer' => 'id'];
    }

    /**
     * Customers that are fully or partially (via single sites) visible.
     */
    public function scopeVisibleTo(Builder $query, ?UserModel $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();
        if ($scope->unrestricted) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($scope) {
            $q->whereIn('customers.id', $scope->customerIds ?: [0]);
            if ($scope->siteIds !== []) {
                $q->orWhereIn('customers.id', Site::query()->whereIn('id', $scope->siteIds)->select('customer_id'));
            }
        });
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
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
}
