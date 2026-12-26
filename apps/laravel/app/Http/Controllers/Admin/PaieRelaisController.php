<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Relais\GererPaieRelais;
use App\Http\Controllers\Controller;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        $gain = $paie->ajouterGain($request->user(), $request->post());

        return $this->revenir($gain->relay_id, 'Gain ajouté.');
    }

    public function verser(Request $request, GererPaieRelais $paie): RedirectResponse
    {
        $versement = $paie->enregistrerVersement($request->user(), $request->post());

        return $this->revenir($versement->relay_id, 'Versement noté.');
    }

    public function annulerGain(Request $request, string $credit, GererPaieRelais $paie): RedirectResponse
    {
        $paie->annulerGain($request->user(), $credit, (string) $request->post('motif', ''));

        return $this->revenir(RelayPayoutCredit::query()->findOrFail($credit)->relay_id, 'Gain annulé. La ligne reste, avec ta raison.');
    }

    public function annulerVersement(Request $request, string $transfert, GererPaieRelais $paie): RedirectResponse
    {
        $paie->annulerVersement($request->user(), $transfert, (string) $request->post('motif', ''));

        return $this->revenir(RelayPayoutTransfer::query()->findOrFail($transfert)->relay_id, 'Versement annulé. La ligne reste, avec ta raison.');
    }

    private function revenir(string $relais, string $fait): RedirectResponse
    {
        return to_route('admin.relais.voir', $relais)->with('status', $fait);
    }
}
