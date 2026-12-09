<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Idempotent first-time initialization: roles/permissions and the first super administrator.
 * Migrations are run separately (single "migrate" step, never in parallel).
 */
class InstallCommand extends Command
{
    protected $signature = 'ogm:install
        {--admin-email= : E-mail of the first super administrator}
        {--admin-name=Administrator : Name of the first super administrator}
        {--admin-password= : Password (generated and printed once when omitted)}';

    protected $description = 'Initialize roles, permissions and the first super administrator';

    public function handle(AuditLogger $audit): int
    {
        $this->call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);

        if (User::role(Roles::SUPER_ADMIN)->exists()) {
            $this->info('A super administrator already exists; nothing else to do.');

            return self::SUCCESS;
        }

        $email = $this->option('admin-email') ?: config('ogm.admin.email');
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Provide --admin-email (or OGM_ADMIN_EMAIL) to create the first administrator.');

            return self::FAILURE;
        }
        $password = $this->option('admin-password') ?: config('ogm.admin.password');
        $generated = false;
        if (! $password) {
            $password = Str::password(20);
            $generated = true;
        }
        if (strlen($password) < 12) {
            $this->error('The password must have at least 12 characters.');

            return self::FAILURE;
        }

        $user = User::query()->create([
            'name' => (string) $this->option('admin-name'),
            'email' => $email,
            'password' => Hash::make($password),
            'is_active' => true,
            'locale' => (string) config('app.locale'),
        ]);
        $user->assignRole(Roles::SUPER_ADMIN);
        $audit->log('user.created', $user, ['role' => Roles::SUPER_ADMIN, 'via' => 'ogm:install'], $user->id);

        $this->info("Super administrator {$email} created.");
        if ($generated) {
            $this->warn('Generated password (shown once): '.$password);
        }

        return self::SUCCESS;
    }
}
