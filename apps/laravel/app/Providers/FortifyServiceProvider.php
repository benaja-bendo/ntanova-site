<?php

namespace App\Providers;

use App\Actions\Dialogue\QuestionEnAttente;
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
        Fortify::loginView(fn (Request $request) => view('auth.connexion', ['question' => app(QuestionEnAttente::class)->demandee($request)]));
        Fortify::registerView(fn (Request $request) => view('auth.inscription', ['question' => app(QuestionEnAttente::class)->demandee($request)]));
        Fortify::requestPasswordResetLinkView('auth.mot-de-passe-oublie');
        Fortify::resetPasswordView('auth.reinitialisation');
        Fortify::verifyEmailView(function (Request $request) {
            $questions = app(QuestionEnAttente::class);

            return view('auth.verification', ['question' => $questions->demandee($request) ?? $questions->retenue($request)]);
        });
        Fortify::twoFactorChallengeView('auth.defi-deux-facteurs');
        Fortify::confirmPasswordView('auth.confirmation-mot-de-passe');

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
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
}
