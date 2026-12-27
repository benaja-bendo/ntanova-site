<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\FraisPublics;
use App\Actions\Relais\GererPaieRelais;
use App\Http\Controllers\Controller;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Support\Enseignement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Les écritures de la paie. Tout se lit et se note sur la page du relais ; aucun argent ne part d'ici. */
final class PaieRelaisController extends Controller
{
    /** L'ancienne adresse mène à ceux qui attendent leur argent. */
    public function index(): RedirectResponse
    {
        return redirect()->to(route('admin.relais').'#a-payer');
    }

    public function ajouterGain(Request $request, GererPaieRelais $paie): RedirectResponse
    {
        $gain = $paie->ajouterGain($request->user(), $this->lire($request, ['relay_id', 'amount_xaf', 'earned_on', 'reason', 'envoi', 'reste_lu', 'autre_gain']));

        return $this->revenir($gain->relay_id, FraisPublics::argent($gain->amount_xaf).' ajoutés à ce qu’il a gagné.');
    }

    /** Deux temps : redire le montant et le reste, puis écrire. Sans confirmation complète, rien ne s'enregistre. */
    public function verser(Request $request, GererPaieRelais $paie): RedirectResponse
    {
        $champs = $this->lire($request, ['relay_id', 'amount_xaf', 'paid_on', 'reference', 'envoi', 'reste_lu']);
        if ($request->has('modifier')) {
            return back()->withInput($champs)->withFragment('versement');
        }
        if (! $request->boolean('confirme') || ! $request->filled(['envoi', 'reste_lu'])) {
            $prevu = $paie->preparerVersement($champs);

            return to_route('admin.relais.voir', $prevu['relais'])->with('versement', $prevu + ['envoi' => (string) Str::uuid7()])->withFragment('versement');
        }
        $versement = $paie->enregistrerVersement($request->user(), $champs);

        return $this->revenir($versement->relay_id, FraisPublics::argent($versement->amount_xaf).' versés le '.Enseignement::date($versement->paid_on).', c’est noté.');
    }

    public function annulerGain(Request $request, string $credit, GererPaieRelais $paie): RedirectResponse
    {
        $paie->annulerGain($request->user(), $credit, (string) $request->post('motif', ''));

        return $this->revenir(RelayPayoutCredit::query()->findOrFail($credit)->relay_id, 'Gain annulé. La ligne reste, barrée, avec sa raison.');
    }

    public function annulerVersement(Request $request, string $transfert, GererPaieRelais $paie): RedirectResponse
    {
        $paie->annulerVersement($request->user(), $transfert, (string) $request->post('motif', ''));

        return $this->revenir(RelayPayoutTransfer::query()->findOrFail($transfert)->relay_id, 'Versement annulé. La ligne reste, barrée, avec sa raison.');
    }

    /**
     * Le montant se tape comme on l'écrit, « 2 000 » compris.
     *
     * @param  list<string>  $noms
     * @return array<string,mixed>
     */
    private function lire(Request $request, array $noms): array
    {
        $champs = $request->only($noms);
        if (is_string($champs['amount_xaf'] ?? null)) {
            $champs['amount_xaf'] = preg_replace('/[\s\x{A0}\x{202F}]+/u', '', $champs['amount_xaf']);
        }

        return $champs;
    }

    private function revenir(string $relais, string $fait): RedirectResponse
    {
        return to_route('admin.relais.voir', $relais)->with('status', $fait);
    }
}
