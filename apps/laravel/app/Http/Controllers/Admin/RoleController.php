<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function index(): View
    {
        return view('admin.roles', ['roles' => Role::delegables()]);
    }

    public function modifier(Request $request): RedirectResponse
    {
        $champs = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'geste' => ['required', 'in:attribuer,retirer'],
            'role' => ['required', Rule::enum(Role::class)->only(Role::delegables())],
        ]);

        DB::transaction(function () use ($champs, $request): void {
            $auteur = $request->user();
            $compte = User::query()->where('email', Str::lower($champs['email']))->whereNotNull('email_verified_at')->firstOrFail();
            abort_if($auteur->is($compte), 403);
            User::query()->whereKey([$auteur->id, $compte->id])->orderBy('id')->lockForUpdate()->get();
            abort_unless($auteur->peutEnInterne('acces'), 403);
            $role = Role::from($champs['role']);
            $ajout = $champs['geste'] === 'attribuer';
            if ($compte->hasRole($role) === $ajout) {
                return;
            }

            if ($ajout) {
                $compte->assignRole($role->preparer());
            } else {
                $compte->removeRole($role);
            }
            activity('roles')->performedOn($compte)->causedBy($auteur)->event($champs['geste'])
                ->withProperties(['role' => $role->value, 'portee' => 'ntanova'])->log('Modification des accès internes');
        });

        return redirect()->route('admin.roles')->with('status', 'Les accès sont à jour.');
    }
}
