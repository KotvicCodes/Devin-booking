<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {--name=} {--email=}';

    protected $description = 'Creates a super admin account (the password is asked for, never passed as an argument)';

    public function handle(): int
    {
        $data = [
            'name' => $this->option('name') ?: $this->ask('Jméno'),
            'email' => $this->option('email') ?: $this->ask('E-mail'),
            'password' => $this->secret('Heslo (alespoň 12 znaků)'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users'],
            'password' => ['required', Password::default()],
        ]);

        if ($validator->fails()) {
            array_map($this->error(...), $validator->errors()->all());

            return self::FAILURE;
        }

        User::create($data + ['is_super_admin' => true]);
        $this->info('Účet je vytvořený, přihlaste se na '.url('/admin'));

        return self::SUCCESS;
    }
}
