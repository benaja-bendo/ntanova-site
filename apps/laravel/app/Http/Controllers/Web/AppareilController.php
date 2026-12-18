<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppareilRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Identite;
use App\Metier\Acces\SecuriteDuCompte;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

final class AppareilController extends Controller
{
    public function index(Request $r, Identite $personne): View
    {
        $r->session()->forget('appareil');

        $autres = $personne->secondsFacteurs;
        if ($personne->appareilUtilise !== null) {
            unset($autres[$personne->appareilUtilise]);
        }

        return view('securite.appareils', ['personne' => $personne, 'autres' => $autres]);
    }

    public function create(AppareilRequest $r, Identite $personne, Google2FA $totp): View|RedirectResponse
    {
        $ancien = $r->filled('ancien') ? $r->string('ancien')->value() : null;
        if (! $personne->preuveRecente || ($ancien !== null && (! isset($personne->secondsFacteurs[$ancien]) || $ancien === $personne->appareilUtilise))) {
            return $this->refus();
        }
        $secret = $totp->generateSecretKey(32);
        $r->session()->put('appareil', ['session' => hash('sha256', $personne->jeton->valeur()), 'fin' => time() + 300, 'nom' => $r->string('nom')->value(), 'ancien' => $ancien, 'secret' => $secret]);

        return view('securite.confirmer', ['secret' => $secret, 'courriel' => $personne->courriel]);
    }

    public function store(AppareilRequest $r, Identite $personne, Google2FA $totp, SecuriteDuCompte $comptes): RedirectResponse
    {
        $a = $r->session()->pull('appareil');
        if (! is_array($a) || ! is_string($a['secret'] ?? null) || ! is_string($a['nom'] ?? null) || ! array_key_exists('ancien', $a) || ($a['ancien'] !== null && ! is_string($a['ancien'])) || $a['fin'] < time() || $a['session'] !== hash('sha256', $personne->jeton->valeur())) {
            return $this->refus();
        }
        $pas = $totp->verifyKeyNewer($a['secret'], $r->string('code')->value(), 0, 1);
        if (! is_int($pas)) {
            return redirect()->route('appareils')->withErrors(['code' => 'Code incorrect. Recommencez avec une nouvelle clé.']);
        }

        return $this->terminer($r, $comptes->modifierAppareil($personne, $a['ancien'], $a['nom'], $a['secret'], $pas));
    }

    public function destroy(AppareilRequest $r, Identite $personne, SecuriteDuCompte $comptes): RedirectResponse
    {
        $ancien = $r->string('ancien')->value();

        return $this->terminer($r, isset($personne->secondsFacteurs[$ancien]) && $comptes->modifierAppareil($personne, $ancien, null, null, null));
    }

    private function terminer(Request $r, bool $ok): RedirectResponse
    {
        if (! $ok) {
            return $this->refus();
        }
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', 'Appareils mis à jour. Reconnectez-vous avec un code neuf.');
    }

    private function refus(): RedirectResponse
    {
        return redirect()->route('appareils')->withErrors(['appareil' => 'Modification refusée. Vérifiez le nom et le nombre d’appareils. Reconnectez-vous avec l’appareil que vous gardez puis réessayez sous cinq minutes.']);
    }
}
