<?php

namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Premier compte du back office ; les suivants sont créés par invitation. */
class CreateSuperAdmin extends Command
{
    protected $signature = 'admin:create {name} {email}';

    protected $description = 'Crée un super-administrateur actif';

    public function handle(): int
    {
        $data = ['name' => $this->argument('name'), 'email' => Str::lower(trim($this->argument('email')))];
        $validator = Validator::make($data, ['name' => 'required|max:120', 'email' => 'required|email|unique:admins']);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        Admin::create($data + ['role' => 'super', 'status' => 'active']);
        $this->info("{$data['email']} peut se connecter au back office.");

        return self::SUCCESS;
    }
}
