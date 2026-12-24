<?php

namespace App\Actions\Identite;

use App\Models\User;
use App\Notifications\AdresseDuCompte;
use App\Notifications\ConfirmerNouvelleAdresse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * L'adresse actuelle ouvre le compte jusqu'à ce que la nouvelle soit confirmée, puis plus jamais. Une adresse déjà prise
 * se lit partout comme une adresse libre : seul le courrier ne part pas.
 */
final class ChangerAdresse
{
    public const MINUTES = 60;

    public function demander(User $compte, string $nouvelle): void
    {
        $reference = Str::random(48);
        $fin = now()->addMinutes(self::MINUTES);
        // Une seule demande par compte : la dernière rend les liens précédents sans effet.
        Cache::put(self::cle($compte), ['reference' => $reference, 'adresse' => encrypt($nouvelle)], $fin);
        if (! User::query()->whereRaw('lower(email) = ?', [$nouvelle])->exists()) {
            $lien = URL::temporarySignedRoute('mon-compte.adresse.confirmer', $fin, ['reference' => $reference]);
            $envoyer = fn () => Notification::route('mail', $nouvelle)->notifyNow(new ConfirmerNouvelleAdresse($lien));
            // Après la réponse : ni sa durée ni une panne du courrier ne disent si l'adresse est libre.
            config('espaces.simulation') ? $envoyer() : defer($envoyer);
        }
        if ($compte->hasVerifiedEmail()) {
            Notification::route('mail', $compte->email)->notify(new AdresseDuCompte(changee: false));
        }
        activity('compte')->causedBy($compte)->event('adresse_demandee')->log('Changement d’adresse demandé');
    }

    public function enAttente(User $compte): ?string
    {
        $demande = Cache::get(self::cle($compte));

        return is_array($demande) ? decrypt($demande['adresse']) : null;
    }

    public function confirmer(User $compte, string $reference): bool
    {
        // Un second appui sur le lien retrouve l'adresse déjà changée.
        if (Cache::get('adresse-confirmee:'.$compte->id) === hash('sha256', $reference)) {
            return true;
        }
        $demande = Cache::get(self::cle($compte));
        if (! is_array($demande) || ! hash_equals($demande['reference'], $reference)) {
            return false;
        }
        $nouvelle = decrypt($demande['adresse']);
        try {
            $ancienne = DB::transaction(function () use ($compte, $nouvelle): ?string {
                $titulaire = User::query()->lockForUpdate()->findOrFail($compte->id);
                if (User::query()->whereKeyNot($compte->id)->whereRaw('lower(email) = ?', [$nouvelle])->exists()) {
                    return null;
                }
                $ancienne = $titulaire->email;
                $confirmee = $titulaire->hasVerifiedEmail();
                $titulaire->forceFill(['email' => $nouvelle, 'email_verified_at' => now()])->save();
                // Un lien « mot de passe oublié » parti avant le changement ne vaut plus.
                DB::table('password_reset_tokens')->whereIn('email', [$ancienne, $nouvelle])->delete();
                activity('compte')->causedBy($titulaire)->event('adresse_changee')->log('Adresse du compte changée après confirmation');

                return $confirmee ? $ancienne : '';
            });
        } catch (UniqueConstraintViolationException) {
            $ancienne = null;
        }
        Cache::forget(self::cle($compte));
        if ($ancienne === null) {
            return false;
        }
        Cache::put('adresse-confirmee:'.$compte->id, hash('sha256', $reference), now()->addMinutes(self::MINUTES));
        $compte->refresh();
        if ($ancienne !== '') {
            Notification::route('mail', $ancienne)->notify(new AdresseDuCompte(changee: true));
        }

        return true;
    }

    private static function cle(User $compte): string
    {
        return 'adresse-en-attente:'.$compte->id;
    }
}
