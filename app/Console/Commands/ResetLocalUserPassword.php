<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ResetLocalUserPassword extends Command
{
    protected $signature = 'user:reset-local-password {email : Adresse du compte GestFinance}';
    protected $description = 'Reinitialiser le mot de passe d un utilisateur en environnement local';

    public function handle(): int
    {
        if (!app()->environment('local')) {
            $this->error('Cette commande est reservee a l environnement local.');
            return self::FAILURE;
        }
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('Compte introuvable.');
            return self::FAILURE;
        }
        $password = $this->secret('Nouveau mot de passe (8 caracteres minimum)');
        $confirmation = $this->secret('Confirmez le nouveau mot de passe');
        if (!is_string($password) || mb_strlen($password) < 8 || $password !== $confirmation) {
            $this->error('Mot de passe trop court ou confirmation differente.');
            return self::FAILURE;
        }
        $user->password = $password;
        $user->setRememberToken(null);
        $user->save();
        $this->info('Mot de passe mis a jour.');
        return self::SUCCESS;
    }
}
