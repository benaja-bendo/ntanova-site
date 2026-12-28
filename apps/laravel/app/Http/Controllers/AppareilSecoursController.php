<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ExigerAdministration;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

class AppareilSecoursController extends Controller
{
    public function __construct(private TwoFactorAuthenticationProvider $facteur) {}

    public function preparer(Request $request): RedirectResponse
    {
        $compte = DB::transaction(fn () => $this->verifier($request));
        abort_if($compte->backup_two_factor_secret !== null, 409);
        $request->session()->put('appareil', [
            'id' => $compte->id,
            'version' => $compte->authVersion(),
            'cle' => encrypt($this->facteur->generateSecretKey()),
            'expiration' => now()->addMinutes(5)->timestamp,
        ]);

        return redirect()->route('mon-compte.profil');
    }

    public function confirmer(Request $request): RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'digits:6']])['code'];
        DB::transaction(function () use ($request, $code): void {
            $compte = $this->verifier($request);
            $appareil = $request->session()->get('appareil');
            abort_if($compte->backup_two_factor_secret || ($appareil['id'] ?? null) !== $compte->id
                || $appareil['version'] !== $compte->authVersion()
                || $appareil['expiration'] <= now()->timestamp, 409);
            if (! $this->facteur->verify(decrypt($appareil['cle']), $code)) {
                throw ValidationException::withMessages(['code' => 'Ce code ne correspond pas au nouvel appareil.']);
            }
            $compte->forceFill(['backup_two_factor_secret' => $appareil['cle']])->save();
            activity('compte')->causedBy($compte)->event('appareil_ajoute')->log('Ajout du second appareil');
        });
        $request->session()->forget('appareil');

        return redirect()->route('mon-compte.profil')->with('status', 'Appareil de secours confirmé.');
    }

    /** Le seul appareil conservé est celui qui vient de réussir le défi. */
    public function perte(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $compte = $this->verifier($request);
            $preuve = $request->session()->get(ExigerAdministration::CLE_SESSION);
            abort_unless($compte->backup_two_factor_secret && in_array($preuve['appareil'] ?? null, ['principal', 'secours'], true)
                && ($preuve['version'] ?? null) === $compte->authVersion(), 403);
            $compte->forceFill([
                'two_factor_secret' => $preuve['appareil'] === 'secours' ? $compte->backup_two_factor_secret : $compte->two_factor_secret,
                'backup_two_factor_secret' => null,
            ])->save();
            $compte->fermerAutresSessions();
            activity('compte')->causedBy($compte)->event('appareil_retire')->log('Retrait de l’autre appareil');
        });
        $request->session()->forget(['appareil', ExigerAdministration::CLE_SESSION]);

        return redirect()->route('mon-compte.profil')->with('status', 'L’autre appareil a été retiré. Celui qui vient de servir devient l’appareil principal.');
    }

    private function verifier(Request $request): User
    {
        $compte = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
        $preuve = $request->session()->get(ExigerAdministration::CLE_SESSION);
        abort_unless($compte->hasEnabledTwoFactorAuthentication() && ($preuve['compte'] ?? null) === $compte->id
            && ($preuve['version'] ?? null) === $compte->authVersion()
            && ($preuve['a'] ?? 0) > now()->subMinutes(10)->timestamp, 403);

        return $compte;
    }
}
