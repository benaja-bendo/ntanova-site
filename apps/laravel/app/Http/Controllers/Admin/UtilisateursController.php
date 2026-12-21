<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class UtilisateursController extends Controller
{
    public function index(Request $request): View
    {
        $rolesConnus = array_map(fn (Role $r): string => $r->value, Role::cases());
        $champs = $request->validate([
            'recherche' => 'nullable|string|max:120',
            'role' => 'nullable|in:'.implode(',', [...$rolesConnus, 'ecole']),
        ]);
        $recherche = trim((string) ($champs['recherche'] ?? ''));
        $role = (string) ($champs['role'] ?? '');

        $comptes = User::query()
            ->with([
                'roles:id,name',
                'schoolMemberships' => fn ($q) => $q->whereNull('revoked_at')->with(['institution:id,name', 'campus:id,label']),
            ])
            ->when($recherche !== '', fn ($q) => $q->where(fn ($c) => $c
                ->where('name', 'ilike', '%'.$recherche.'%')
                ->orWhere('email', 'ilike', '%'.$recherche.'%')))
            ->when($role === 'ecole', fn ($q) => $q->whereHas('schoolMemberships', fn ($m) => $m->whereNull('revoked_at')))
            ->when($role !== '' && $role !== 'ecole', fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)->where('guard_name', 'web')))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20)->appends(['recherche' => $recherche, 'role' => $role]);

        return view('admin.utilisateurs', compact('comptes', 'recherche', 'role', 'rolesConnus'));
    }
}
