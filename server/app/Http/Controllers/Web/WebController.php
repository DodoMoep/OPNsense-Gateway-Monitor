<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Common helpers for the WebGUI: permission + tenant checks.
 */
abstract class WebController extends Controller
{
    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    protected function requirePermission(Request $request, string $permission): void
    {
        abort_unless($this->user($request)->can($permission), 403);
    }

    /**
     * Not visible -> 404 (does not reveal existence of foreign tenants' objects).
     */
    protected function requireVisible(Request $request, Model $model): void
    {
        abort_unless(method_exists($model, 'isVisibleTo') && $model->isVisibleTo($this->user($request)), 404);
    }

    /**
     * Customer/site ids selected in a form must belong to the user's scope.
     */
    protected function requireTenant(Request $request, int $customerId, ?int $siteId = null): void
    {
        $scope = $this->user($request)->tenantScope();
        if ($siteId !== null) {
            $site = Site::query()->whereKey($siteId)->where('customer_id', $customerId)->first();
            abort_if($site === null, 422, 'Site does not belong to customer');
            abort_unless($scope->allowsSite($customerId, $siteId), 403);

            return;
        }
        abort_unless($scope->allowsCustomer($customerId), 403);
    }

    /**
     * @return \Illuminate\Support\Collection<int, Customer>
     */
    protected function customers(Request $request)
    {
        return Customer::query()->visibleTo($this->user($request))->orderBy('name')->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Site>
     */
    protected function sites(Request $request)
    {
        return Site::query()->visibleTo($this->user($request))->with('customer')->orderBy('name')->get();
    }
}
