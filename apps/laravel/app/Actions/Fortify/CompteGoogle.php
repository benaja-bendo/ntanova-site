<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\Demonstration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Socialite\Two\User as Identite;

final class CompteGoogle
{
    /** La vue et les deux routes prennent la même décision, y compris si un réglage manque. */
    public static function disponible(): bool
    {
        if (config('espaces.simulation')) {
            return true;
        }

        if (! config('services.google.enabled') || blank(config('services.google.client_id'))
            || blank(config('services.google.client_secret')) || blank(config('services.google.redirect'))) {
            return false;
        }

        if (! config('espaces.demonstration')) {
            return true;
        }

        return ! config('annuaire.indexable')
            && ! Demonstration::courrielsPartent()
            && filter_var(config('services.google.test_email'), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Un compte classique n’est jamais lié automatiquement, même si les adresses coïncident. */
    public function retrouver(Identite $identite): ?User
    {
        $sujet = $identite->getRaw()['sub'] ?? null;
        $adresse = $identite->getEmail();
        if (($identite->getRaw()['email_verified'] ?? false) !== true
            || ! is_string($sujet) || blank($sujet) || $sujet !== $identite->getId()
            || ! is_string($adresse) || ! filter_var(trim($adresse), FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $adresse = Str::lower(trim($adresse));
        if (config('espaces.demonstration') && ! config('espaces.simulation')) {
            return $this->profilEssai($sujet, $adresse);
        }

        $compte = User::query()->where('google_subject', $sujet)->first();
        if ($compte) {
            return $compte->hasVerifiedEmail() && $compte->email === $adresse ? $compte : null;
        }

        $domaine = $identite->getRaw()['hd'] ?? null;
        if (! self::inscription() || (! str_ends_with($adresse, '@gmail.com')
            && (! is_string($domaine) || blank($domaine)))) {
            return null;
        }

        return $this->creer($sujet, $adresse, 'Mon profil');
    }

    /** L’ouverture de nouvelles inscriptions reste distincte de la reprise des comptes déjà liés. */
    public static function inscription(): bool
    {
        return ! Demonstration::active() && config('services.google.registration') === true
            && Features::enabled(Features::registration());
    }

    /** Deux connexions simultanées, un compte classique ou une adresse déjà prise ne donnent jamais accès à un autre compte. */
    private function creer(string $sujet, string $adresse, string $nom): ?User
    {
        try {
            return DB::transaction(fn () => User::query()->forceCreate([
                'name' => $nom, 'email' => $adresse, 'google_subject' => $sujet,
                'email_verified_at' => now(), 'password' => null,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Un seul testeur sur le site fictif. Le mode « Test » de Google ne filtre pas
     * les connexions openid/email. Aucun nom, sujet brut ni e-mail Google en base.
     */
    private function profilEssai(string $sujet, string $adresse): ?User
    {
        if (! self::disponible() || $adresse !== Str::lower(trim(config('services.google.test_email')))) {
            return null;
        }

        $cle = hash_hmac('sha256', 'google-essai:'.$sujet, config('app.key'));
        $alias = 'essai-'.substr($cle, 0, 20).'@exemple.test';

        $compte = User::query()->where('google_subject', 'essai:'.$cle)->first()
            ?? $this->creer('essai:'.$cle, $alias, 'Visiteur de test');

        if (! $compte || $compte->email !== $alias || ! $compte->hasVerifiedEmail() || $compte->password !== null
            || $compte->roles()->exists() || $compte->permissions()->exists()
            || $compte->schoolMemberships()->exists() || $compte->promotions()->exists()) {
            return null;
        }

        return $compte;
    }
}
