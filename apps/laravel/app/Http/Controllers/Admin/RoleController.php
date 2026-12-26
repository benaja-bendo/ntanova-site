<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\ConsequencesCompte;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Acces\Relecture;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoleController extends Controller
{
    public function index(): View
    {
        return view('admin.roles', [
            'roles' => Role::delegables(),
            'equipe' => User::query()->whereHas('roles', fn ($q) => $q->where('guard_name', 'web')->where('name', '!=', Role::Relais->value))
                ->with('roles')->orderByRaw('lower(name)')->orderBy('id')->get(),
        ]);
    }

    public function modifier(Request $request, ConsequencesCompte $consequences): RedirectResponse
    {
        $champs = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'geste' => ['required', 'in:attribuer,retirer'],
            'role' => ['required', Rule::enum(Role::class)->only(Role::delegables())],
        ], ['email.required' => 'Écris l’adresse du compte.', 'role.required' => 'Choisis une fonction.'], ['email' => '« Adresse e-mail de la personne »', 'role' => '« Fonction »']);
        $auteur = $request->user();
        $compte = User::query()->where('email', Str::lower($champs['email']))->whereNotNull('email_verified_at')->first();
        $role = Role::from($champs['role']);
        $ajout = $champs['geste'] === 'attribuer';
        $refus = match (true) {
            $compte === null => 'Aucun compte confirmé ne porte cette adresse. Vérifie-la, ou demande à la personne de confirmer son compte.',
            $auteur->is($compte) => 'C’est ton propre compte : un autre membre de l’équipe doit le faire. Rien n’a changé.',
            $compte->hasRole($role) === $ajout => $compte->name.($ajout ? ' a déjà cette fonction.' : ' n’a pas cette fonction.').' Rien n’a changé.',
            default => null,
        };
        if ($refus !== null) {
            throw ValidationException::withMessages(['email' => $refus]);
        }
        $agir = fn () => $this->changer($auteur, $compte, $role, $ajout);
        if ($page = Relecture::demander($request, $agir, fn () => $consequences->fonction($compte, $role, $ajout))) {
            return $page;
        }
        $agir();

        return back(fallback: route('admin.roles'))->with('status', $compte->name.($ajout ? ' a maintenant la fonction « ' : ' n’a plus la fonction « ').$role->libelle().' ».');
    }

    private function changer(User $auteur, User $compte, Role $role, bool $ajout): void
    {
        DB::transaction(function () use ($auteur, $compte, $role, $ajout): void {
            abort_if($auteur->is($compte), 403);
            User::query()->whereKey([$auteur->id, $compte->id])->orderBy('id')->lockForUpdate()->get();
            abort_unless($auteur->peutEnInterne('acces'), 403);
            $compte = User::query()->findOrFail($compte->id);
            abort_if($compte->hasRole($role) === $ajout, 409);
            if ($ajout) {
                $compte->assignRole($role->preparer());
            } else {
                $compte->removeRole($role);
            }
            activity('roles')->performedOn($compte)->causedBy($auteur)->event($ajout ? 'attribuer' : 'retirer')
                ->withProperties(['role' => $role->value, 'portee' => 'ntanova'])->log('Modification des accès internes');
        });
    }
}
