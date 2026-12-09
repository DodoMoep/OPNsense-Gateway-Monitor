<?php

namespace App\Http\Controllers\Web;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Logos for notification e-mails and reports. Served publicly by a random key (no tokens,
 * no enumeration of customers); only PNG/JPEG up to 512 KB.
 */
class BrandingController extends WebController
{
    private const MIMES = ['image/png', 'image/jpeg'];

    public function logo(string $key): Response
    {
        if (str_starts_with($key, 'app-')) {
            abort_unless(hash_equals((string) Setting::read('ogm.branding.app_logo_key', ''), substr($key, 4)), 404);
            $mime = (string) Setting::read('ogm.branding.app_logo_mime');
            $data = (string) Setting::read('ogm.branding.app_logo_data');
        } else {
            abort_unless(preg_match('/^[A-Za-z0-9]{32,40}$/', $key) === 1, 404);
            $customer = Customer::query()->where('logo_key', $key)->first(['logo_mime', 'logo_data']);
            abort_if($customer === null || ! $customer->logo_data, 404);
            $mime = (string) $customer->logo_mime;
            $data = (string) $customer->logo_data;
        }
        abort_unless(in_array($mime, self::MIMES, true) && $data !== '', 404);

        return response((string) base64_decode($data, true), 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    public function customerLogo(Request $request, Customer $customer, AuditLogger $audit): RedirectResponse
    {
        $this->requireVisible($request, $customer);
        $this->requirePermission($request, 'customers.manage');
        if ($request->boolean('remove')) {
            $customer->forceFill(['logo_key' => null, 'logo_mime' => null, 'logo_data' => null])->save();
        } else {
            [$mime, $data] = $this->upload($request);
            $customer->forceFill(['logo_key' => Str::random(40), 'logo_mime' => $mime, 'logo_data' => $data])->save();
        }
        $audit->log('customer.logo_updated', $customer, ['removed' => $request->boolean('remove')]);

        return back()->with('status', __('ui.saved'));
    }

    public function appLogo(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->requirePermission($request, 'settings.manage');
        if ($request->has('footer')) {
            $data = $request->validate(['footer' => ['nullable', 'string', 'max:500']]);
            Setting::write('ogm.notifications.footer', $data['footer'] ?? '');
            $audit->log('settings.notification_footer_updated', null, []);

            return back()->with('status', __('ui.saved'));
        }
        if ($request->boolean('remove')) {
            Setting::write('ogm.branding.app_logo_key', null);
            Setting::write('ogm.branding.app_logo_mime', null);
            Setting::write('ogm.branding.app_logo_data', null);
        } else {
            [$mime, $data] = $this->upload($request);
            Setting::write('ogm.branding.app_logo_key', Str::random(40));
            Setting::write('ogm.branding.app_logo_mime', $mime);
            Setting::write('ogm.branding.app_logo_data', $data);
        }
        $audit->log('settings.app_logo_updated', null, ['removed' => $request->boolean('remove')]);

        return back()->with('status', __('ui.saved'));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function upload(Request $request): array
    {
        $request->validate(['logo' => ['required', 'file', 'max:512', 'mimetypes:image/png,image/jpeg']]);
        $file = $request->file('logo');
        abort_if($file === null || is_array($file), 422);
        $content = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($content);
        abort_if($info === false || ! in_array($info['mime'], self::MIMES, true), 422, __('Only PNG or JPEG images are allowed.'));

        return [$info['mime'], base64_encode($content)];
    }
}
