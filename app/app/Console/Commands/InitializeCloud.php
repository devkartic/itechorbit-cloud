<?php

namespace App\Console\Commands;

use Database\Seeders\CloudInitializationSeeder;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class InitializeCloud extends Command
{
    protected $signature = 'cloud:initialize';

    protected $description = 'Seed essential Cloud defaults and environment-appropriate administrators without deleting existing data';

    public function handle(): int
    {
        try {
            if ($this->callSilent('db:seed', ['--class' => CloudInitializationSeeder::class, '--force' => true]) !== self::SUCCESS) {
                return self::FAILURE;
            }
        } catch (ValidationException $exception) {
            $this->error(array_key_exists('password', $exception->errors())
                ? 'Set CLOUD_BOOTSTRAP_ADMIN_PASSWORD to at least 16 characters including upper/lowercase letters, a number and a symbol. No credentials were changed.'
                : 'Application default validation failed. Check catalog configuration. Initialization was rolled back.');

            return self::FAILURE;
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info(app()->environment(['local', 'development', 'testing'])
            ? 'Cloud initialized with development Super Admin and Cloud Admin defaults. Existing accounts and credentials were preserved; MFA enrollment remains required.'
            : 'Cloud initialized. Existing data and credentials were preserved. Bootstrap account: kartic.gharami@gmail.com.');

        return self::SUCCESS;
    }
}
