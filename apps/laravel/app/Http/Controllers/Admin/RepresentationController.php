<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\ConsequencesInvitation;
use App\Actions\Acces\DossierDeRepresentation;
use App\Actions\Ecoles\TraiterRepresentation;
use App\Http\Controllers\Controller;
use App\Models\RepresentationRequest;
use App\Support\Acces\Consequence;
use App\Support\Acces\Relecture;
use App\Support\DatesScolaires;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RepresentationController extends Controller
{
    public function index(Request $request, DossierDeRepresentation $dossier): View
    {
        $visee = Place::visee($request, 'representation');
        $demandes = RepresentationRequest::query()->ouvertes()->where('user_id', '!=', $request->user()->id)
            ->with(['campus.institution', 'user:id,name,email'])->when($visee, fn ($q) => $q->orderByRaw('case when id::text = ? then 0 else 1 end', [$visee]))->oldest()->orderBy('id')->paginate(10);

        $details = $demandes->getCollection()->mapWithKeys(fn (RepresentationRequest $une): array => [$une->id => $dossier->handle($une)]);

        return view('admin.representation', compact('demandes', 'visee', 'details'));
    }

    public function decider(Request $request, string $id, TraiterRepresentation $action, ConsequencesInvitation $consequences): RedirectResponse
    {
        $champs = $request->validate([
            'geste' => 'required|in:preciser,inviter,refuser', 'message' => 'required|string|min:3|max:500', 'revision' => 'required|integer|min:1',
            'canal' => 'required_if:geste,inviter|nullable|in:appel,sur_place', 'date' => 'required_if:geste,inviter|nullable|date_format:Y-m-d|before_or_equal:'.DatesScolaires::aujourdhui(),
            'independant' => 'accepted_if:geste,inviter', 'note' => 'required_if:geste,inviter|nullable|string|max:300',
        ], ['date.before_or_equal' => DatesScolaires::FUTUR, 'message.required' => 'Écris ta réponse : la personne la lira.',
            'canal.required_if' => 'Choisis comment tu as vérifié.', 'date.required_if' => 'Indique le jour de la vérification.', 'note.required_if' => 'Note qui a confirmé, et comment.',
            'independant.accepted_if' => 'Coche cette case seulement après une vérification faite sans passer par la personne.'],
            ['message' => $request->input('geste') === 'preciser' ? '« Ta question »' : '« Ta réponse à la personne »', 'canal' => '« Comment as-tu vérifié ? »', 'date' => '« Jour de la vérification »', 'note' => '« Qui a confirmé, et comment »']);
        $demande = RepresentationRequest::query()->with(['user', 'campus'])->findOrFail($id);
        $agir = fn (bool $essai) => $action->handle($request->user(), $id, $champs, true, $essai);
        $consequence = fn (): Consequence => $champs['geste'] === 'refuser' ? $consequences->refuser($demande, $champs['message'])
            : $consequences->inviter($demande->user->email, $demande->role, $demande->campus->institution()->withTrashed()->firstOrFail(), $demande->campus, $champs['message']);
        if ($champs['geste'] !== 'preciser' && ($page = Relecture::demander($request, fn () => $agir(true), $consequence))) {
            return $page;
        }
        $agir(false);

        return redirect()->route('admin.representation.index')->with('status', match ($champs['geste']) {
            'inviter' => 'Invitation envoyée. '.$demande->user->name.' doit encore l’accepter.',
            'refuser' => 'Demande refusée. '.$demande->user->name.' lira ta réponse dans son compte.',
            default => 'Question envoyée. La demande revient ici avec sa réponse.',
        });
    }
}
