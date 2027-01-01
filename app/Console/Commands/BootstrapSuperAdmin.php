<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class BootstrapSuperAdmin extends Command
{
    protected $signature = 'admin:bootstrap
                            {--email= : Email address for the superadmin account}
                            {--username= : Username for the superadmin account}
                            {--password= : Password for the superadmin account}';

    protected $description = 'Create or promote the initial platform superadmin account with mandatory 2FA enabled';

    public function handle(): int
    {
        $this->call(RoleSeeder::class);

        $email = trim((string) ($this->option('email') ?: $this->ask('Superadmin email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('A valid email address is required.');
            return self::FAILURE;
        }

        $username = trim((string) ($this->option('username') ?: Str::before($email, '@')));
        $password = (string) ($this->option('password') ?: $this->secret('Superadmin password (min 8 chars)'));
        if (strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');
            return self::FAILURE;
        }

        $superadminRole = Role::where('slug', 'superadmin')->firstOrFail();
        $user = User::where('email', $email)->first();

        $recoveryCodes = [];
        for ($i = 0; $i < 8; $i++) {
            $recoveryCodes[] = strtoupper(Str::random(10));
        }

        if (!$user) {
            $baseUsername = Str::slug($username, '_') ?: 'superadmin';
            $uniqueUsername = $baseUsername;
            $suffix = 1;
            while (User::where('username', $uniqueUsername)->exists()) {
                $uniqueUsername = $baseUsername . '_' . $suffix++;
            }

            $user = User::create([
                'email' => $email,
                'username' => $uniqueUsername,
                'password' => Hash::make($password),
                'two_factor_enabled' => true,
                'two_factor_recovery_codes' => json_encode($recoveryCodes),
            ]);
        } else {
            $user->password = Hash::make($password);
            $user->two_factor_enabled = true;
            if (empty($user->two_factor_recovery_codes)) {
                $user->two_factor_recovery_codes = json_encode($recoveryCodes);
            }
        }

        $user->forceFill([
            'email_verified_at' => $user->email_verified_at ?: now(),
            'is_active' => true,
            'deactivated_at' => null,
            'deactivated_by' => null,
        ])->save();

        $user->roles()->syncWithoutDetaching([$superadminRole->id]);

        AdminAuditLog::record(
            action: 'superadmin.bootstrapped',
            actorId: $user->id,
            targetType: User::class,
            targetId: $user->id,
            outcome: 'success',
            metadata: ['email' => $user->email]
        );

        $this->info("Superadmin ready: {$user->email} (username: {$user->username})");
        $this->warn('2FA is enabled. Store these recovery codes securely:');
        foreach (json_decode($user->two_factor_recovery_codes, true) ?: [] as $code) {
            $this->line("  - {$code}");
        }

        return self::SUCCESS;
    }
}
