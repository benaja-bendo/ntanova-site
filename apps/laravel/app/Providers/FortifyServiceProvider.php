<?php

namespace App\Providers;

use App\Actions\Dialogue\QuestionEnAttente;
use App\Actions\Ecoles\RepresentationDemandee;
use App\Actions\Fortify\CourrierLocal;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Middleware\ExigerAdministration;
use App\Http\Requests\DefiDeuxAppareils;
use App\Http\Requests\VerifierAdresse;
use App\Http\Responses\ReponseLienReinitialisationUniforme;
use App\Http\Responses\ReponseProfilMisAJour;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Laravel\Fortify\Http\Requests\VerifyEmailRequest;
use Laravel\Fortify\LoginRateLimiter;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(VerifyEmailRequest::class, VerifierAdresse::class);
        $this->app->bind(TwoFactorLoginRequest::class, DefiDeuxAppareils::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, ReponseLienReinitialisationUniforme::class);
        $this->app->singleton(ProfileInformationUpdatedResponse::class, ReponseProfilMisAJour::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(TwoFactorAuthenticationChallenged::class, function ($event): void {
            $donnees = ['login.expiration' => now()->addMinutes(5)->timestamp, 'login.version' => $event->user->authVersion()];
            if ($event->user instanceof User && $event->user->peutEnInterne('entrer')) {
                $donnees['login.remember'] = false;
            }
            session()->put($donnees);
        });
        Event::listen(TwoFactorAuthenticationDisabled::class, function ($event): void {
            $event->user->forceFill(['backup_two_factor_secret' => null])->save();
            $event->user->fermerAutresSessions();
            session()->forget(['appareil', ExigerAdministration::CLE_SESSION]);
        });

        VerifyEmail::createUrlUsing(VerifierAdresse::lien(...));
        ResetPassword::createUrlUsing(fn (User $compte, string $token): string => route('password.reset', ['token' => $token]));
        if (config('espaces.simulation')) {
            Event::listen(MessageSent::class, CourrierLocal::class);
        }

        // Ces pages rappellent la question en cours, quand c'est elle qui demande un compte.
        Fortify::loginView(fn (Request $request) => view('auth.connexion', $this->reprise($request)));
        Fortify::registerView(fn (Request $request) => view('auth.inscription', $this->reprise($request)));
        Fortify::requestPasswordResetLinkView(fn (Request $request) => view('auth.mot-de-passe-oublie', [
            'espaceEcole' => $this->vientDeLEspaceEcole($request),
        ]));
        Fortify::resetPasswordView('auth.reinitialisation');
        Fortify::verifyEmailView(function (Request $request) {
            $questions = app(QuestionEnAttente::class);

            return view('auth.verification', ['question' => $questions->demandee($request) ?? $questions->retenue($request)]);
        });
        // Le rappel sur l'administration ne concerne que ses comptes, une fois le mot de passe reconnu.
        Fortify::twoFactorChallengeView(fn (Request $request) => view('auth.defi-deux-facteurs', [
            'interne' => (bool) User::query()->find($request->session()->get('login.id'))?->peutEnInterne('entrer'),
        ]));
        Fortify::confirmPasswordView('auth.confirmation-mot-de-passe');

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
        });

        // Par adresse réseau, donc large : un même opérateur mobile y rassemble beaucoup de personnes.
        RateLimiter::for('acces', fn (Request $request) => match (true) {
            ! $request->isMethod('POST') => Limit::none(),
            $request->routeIs('login.store') => Limit::perMinute(60)->by('entrer|'.$request->ip()),
            $request->routeIs('register.store', 'password.email', 'password.update') => Limit::perMinute(12)->by('compte|'.$request->ip()),
            default => Limit::none(),
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip()
            );
        });
    }

    /**
     * Ce que la personne venait faire, rappelé au-dessus du formulaire.
     *
     * @return array{question:?array<string,?string>,demande:?array{ecole:string},espaceEcole:bool}
     */
    private function reprise(Request $request): array
    {
        $question = app(QuestionEnAttente::class)->demandee($request);
        $demande = $question ? null : app(RepresentationDemandee::class)->handle($request);
        $espaceEcole = $question === null && $demande === null && $this->vientDeLEspaceEcole($request);

        return ['question' => $question, 'demande' => $demande, 'espaceEcole' => $espaceEcole];
    }

    private function vientDeLEspaceEcole(Request $request): bool
    {
        if ($request->query('espace') === 'ecole') {
            return true;
        }

        $intended = $request->session()->get('url.intended');
        if (! is_string($intended) || $intended === '') {
            return false;
        }

        $hoteEcole = config('espaces.hotes.ecole');
        if (is_string($hoteEcole) && $hoteEcole !== '') {
            $query = (string) parse_url($intended, PHP_URL_QUERY);
            parse_str($query, $params);
            $redirectUri = $params['redirect_uri'] ?? null;
            if (is_string($redirectUri) && parse_url($redirectUri, PHP_URL_HOST) === $hoteEcole) {
                return true;
            }
        }

        $chemin = (string) parse_url($intended, PHP_URL_PATH);

        return str_starts_with($chemin, '/mon-ecole');
    }
}
