<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateSuperAdmin extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'make:super-admin
                            {--name= : The name of the super admin}
                            {--email= : The email address of the super admin}
                            {--password= : The password for the super admin}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create or update the initial Super Admin account securely';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('=== Create Super Admin Account ===');

        $name = $this->option('name') ?: $this->ask('Full Name', 'Super Admin');
        $email = $this->option('email') ?: $this->ask('Email address');

        if ($this->option('password')) {
            $password = $this->option('password');
        } else {
            $password = $this->secret('Password (min 8 characters)');
            $passwordConfirmation = $this->secret('Confirm Password');

            if ($password !== $passwordConfirmation) {
                $this->error('Passwords do not match.');
                return self::FAILURE;
            }
        }

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', Password::min(8)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $existingUser = User::where('email', $email)->first();

        if ($existingUser) {
            if ($this->input->isInteractive() && ! $this->confirm("A user with email [{$email}] already exists. Update this account to Super Admin?", true)) {
                $this->warn('Operation cancelled.');
                return self::SUCCESS;
            }

            $existingUser->update([
                'name' => $name,
                'password' => Hash::make($password),
                'role' => 'super_admin',
                'email_verified_at' => $existingUser->email_verified_at ?? now(),
            ]);

            $this->info("Super Admin account [{$email}] updated successfully.");
            return self::SUCCESS;
        }

        User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'super_admin',
            'email_verified_at' => now(),
        ]);

        $this->info("Super Admin account [{$email}] created successfully.");
        return self::SUCCESS;
    }
}
