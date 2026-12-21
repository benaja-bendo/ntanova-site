<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Relais\GererPaieRelais;
use App\Http\Controllers\Controller;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PaieRelaisController extends Controller
{
    public function index(GererPaieRelais $paie): View
    {
        $relaisIds = User::query()->whereHas('roles', fn ($r) => $r->where('name', 'relais')->where('guard_name', 'web'))
            ->pluck('id')
            ->merge(RelayPayoutCredit::query()->distinct()->pluck('relay_id'))
            ->merge(RelayPayoutTransfer::query()->distinct()->pluck('relay_id'))
            ->unique()->values();

        $relais = User::query()->whereIn('id', $relaisIds)->orderBy('name')->get(['id', 'name', 'email']);
        $soldes = $relais->map(fn (User $compte): array => ['relais' => $compte] + $paie->solde($compte->id));

        $gains = RelayPayoutCredit::query()->with('relais:id,name')->orderByDesc('earned_on')->orderByDesc('id')->paginate(12, ['*'], 'gains');
        $versements = RelayPayoutTransfer::query()->with('relais:id,name')->orderByDesc('paid_on')->orderByDesc('id')->paginate(12, ['*'], 'versements');

        return view('admin.paie', [
            'soldes' => $soldes,
            'relais' => $relais,
            'gains' => $gains,
            'versements' => $versements,
            'jour' => now('Africa/Brazzaville')->toDateString(),
        ]);
    }

    public function ajouterGain(Request $request, GererPaieRelais $paie): RedirectResponse
    {
        try {
            $paie->ajouterGain($request->user(), $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.paie.index')->with('status', 'Gain ajouté au solde du relais.');
    }

    public function verser(Request $request, GererPaieRelais $paie): RedirectResponse
    {
        try {
            $paie->enregistrerVersement($request->user(), $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.paie.index')->with('status', 'Versement enregistré.');
    }

    public function annulerGain(Request $request, string $credit, GererPaieRelais $paie): RedirectResponse
    {
        try {
            $paie->annulerGain($request->user(), $credit, (string) $request->post('motif', ''));
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.paie.index')->with('status', 'Gain annulé.');
    }

    public function annulerVersement(Request $request, string $transfert, GererPaieRelais $paie): RedirectResponse
    {
        try {
            $paie->annulerVersement($request->user(), $transfert, (string) $request->post('motif', ''));
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return to_route('admin.paie.index')->with('status', 'Versement annulé.');
    }
}
