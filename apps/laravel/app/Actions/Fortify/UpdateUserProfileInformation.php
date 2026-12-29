<?php

namespace App\Actions\Fortify;

use App\Actions\Identite\ChangerAdresse;
use App\Models\User;
use App\Support\Demonstration;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/** Le nom change tout de suite. L'adresse demande le mot de passe, puis une confirmation. */
class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    use MotDePasseActuel;

    /** Des courriers partent à chaque demande. */
    private const DEMANDES_PAR_HEURE = 5;

    public function __construct(private ChangerAdresse $adresses) {}

    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        $avecAdresse = array_key_exists('email', $input);
        $nouvelle = Str::lower(trim((string) ($input['email'] ?? '')));
        $change = $avecAdresse && $nouvelle !== Str::lower($user->email);

        if ($change && ! Demonstration::adresseConfirmable()) {
            throw ValidationException::withMessages(['email' => 'Le changement d’adresse est indisponible pour le moment.'])->errorBag('updateProfileInformation');
        }

        $champs = Validator::make($input, [
            'name' => [Rule::requiredIf(! $avecAdresse), 'string', 'max:255'],
            ...($avecAdresse ? ['email' => [
                'bail', 'required', 'string', 'email', 'max:255',
                Rule::when(config('espaces.simulation'), ['ends_with:@exemple.test,@example.test']),
                Rule::when(! $change && ! array_key_exists('name', $input), [fn (string $champ, mixed $valeur, callable $refuser) => $refuser('C’est déjà l’adresse de votre compte.')]),
            ]] : []),
            ...($change ? ['current_password' => $this->motDePasseActuel($user)] : []),
        ])->validateWithBag('updateProfileInformation');

        if (isset($champs['name'])) {
            $user->forceFill(['name' => Str::squish($champs['name'])])->save();
            if ($user->wasChanged('name')) {
                activity('compte')->causedBy($user)->event('nom_change')->log('Nom du compte changé');
            }
        }
        if ($change) {
            if (! RateLimiter::attempt('changer-adresse:'.$user->id, self::DEMANDES_PAR_HEURE, fn () => true, 3600)) {
                throw ValidationException::withMessages(['email' => 'Trop de demandes. Réessayez dans une heure.'])->errorBag('updateProfileInformation');
            }
            $this->adresses->demander($user, $nouvelle);
        }
    }
}
