<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class UtilisateursController extends Controller
{
    public function index(Request $request): View
    {
        $rolesConnus = array_map(fn (Role $r): string => $r->value, Role::cases());
        $champs = $request->validate([
            'recherche' => 'nullable|string|max:120',
            'role' => 'nullable|in:'.implode(',', [...$rolesConnus, 'ecole', 'abus']),
        ]);
        $recherche = trim((string) ($champs['recherche'] ?? ''));
        $role = (string) ($champs['role'] ?? '');

        $comptes = User::query()
            ->with([
                'roles:id,name',
                'schoolMemberships' => fn ($q) => $q->whereNull('revoked_at')->with(['institution:id,name', 'campus:'.Campus::COLONNES_DU_NOM]),
            ])
            ->addSelect([
                'abus_dialogue_count' => SchoolEnquiry::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('school_enquiries.user_id', 'users.id')
                    ->whereNotNull('abuse_reported_at'),
            ])
            ->when($recherche !== '', fn ($q) => $q->where(fn ($c) => $c
                ->where('name', 'ilike', '%'.$recherche.'%')
                ->orWhere('email', 'ilike', '%'.$recherche.'%')))
            ->when($role === 'ecole', fn ($q) => $q->whereHas('schoolMemberships', fn ($m) => $m->whereNull('revoked_at')))
            ->when($role === 'abus', fn ($q) => $q->where(fn ($c) => $c
                ->whereNotNull('dialogue_blocked_at')
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('school_enquiries')
                    ->whereColumn('school_enquiries.user_id', 'users.id')
                    ->whereNotNull('school_enquiries.abuse_reported_at'))))
            ->when($role !== '' && ! in_array($role, ['ecole', 'abus'], true), fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)->where('guard_name', 'web')))
            ->orderByDesc('created_at')->orderBy('id')
            ->paginate(20)->appends(['recherche' => $recherche, 'role' => $role]);

        $signalementsRecents = SchoolEnquiry::query()
            ->whereNotNull('abuse_reported_at')
            ->with('auteur:id,name,email,dialogue_blocked_at')
            ->orderByDesc('abuse_reported_at')->limit(10)
            ->get(['id', 'user_id', 'destination', 'abuse_reported_at', 'abuse_reason']);

        return view('admin.utilisateurs', compact('comptes', 'recherche', 'role', 'rolesConnus', 'signalementsRecents'));
    }

    public function basculerDialogue(Request $request, string $compte): RedirectResponse
    {
        $cible = User::query()->findOrFail($compte);
        abort_if($cible->id === $request->user()->id, 409, 'Vous ne pouvez pas bloquer votre propre compte.');

        $champs = $request->validate([
            'geste' => 'required|in:bloquer,retablir',
            'motif' => 'required_if:geste,bloquer|nullable|string|min:3|max:240',
        ]);

        if ($champs['geste'] === 'bloquer') {
            $cible->forceFill([
                'dialogue_blocked_at' => now(),
                'dialogue_blocked_reason' => trim((string) $champs['motif']),
                'dialogue_blocked_by' => $request->user()->id,
            ])->save();

            activity('dialogue')->causedBy($request->user())->performedOn($cible)->event('dialogue_bloque')
                ->withProperties(['motif' => $cible->dialogue_blocked_reason])->log('Messagerie visiteur suspendue');

            return back()->with('status', 'Envoi de messages suspendu pour ce compte.');
        }

        $cible->forceFill([
            'dialogue_blocked_at' => null,
            'dialogue_blocked_reason' => null,
            'dialogue_blocked_by' => null,
        ])->save();

        activity('dialogue')->causedBy($request->user())->performedOn($cible)->event('dialogue_retabli')
            ->log('Messagerie visiteur rétablie');

        return back()->with('status', 'Envoi de messages rétabli pour ce compte.');
    }
}
