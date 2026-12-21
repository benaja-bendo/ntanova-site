<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\Institution;
use App\Support\Enseignement;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogueController extends Controller
{
    public function index(Request $request): View
    {
        $champs = $request->validate([
            'recherche' => 'nullable|string|max:120',
            'statut' => ['nullable', Rule::in(array_map(fn (Publication $p): string => $p->value, Publication::cases()))],
        ]);
        $recherche = trim((string) ($champs['recherche'] ?? ''));
        $statut = (string) ($champs['statut'] ?? '');

        $sites = Campus::query()->whereHas('institution')->with('institution:id,name,kind')
            ->when($statut !== '', fn ($q) => $q->where('publication', $statut))
            ->when($recherche !== '', fn ($q) => $q->where(fn ($choix) => $choix
                ->whereRaw('public_number::text = ?', [$recherche])
                ->orWhere('city', 'ilike', '%'.$recherche.'%')
                ->orWhere('district', 'ilike', '%'.$recherche.'%')
                ->orWhere('label', 'ilike', '%'.$recherche.'%')
                ->orWhereHas('institution', fn ($ecole) => $ecole->where('name', 'ilike', '%'.$recherche.'%'))))
            ->orderByDesc('updated_at')->orderBy('id')
            ->paginate(15)->appends(['recherche' => $recherche, 'statut' => $statut]);

        $etablissements = Institution::query()->orderBy('name')->limit(200)->get(['id', 'name']);

        return view('admin.catalogue', compact('sites', 'recherche', 'statut', 'etablissements'));
    }

    public function creer(Request $request): RedirectResponse
    {
        $champs = $request->validate([
            'institution_id' => ['nullable', 'uuid'],
            'nom' => ['required_without:institution_id', 'nullable', 'string', 'max:160'],
            'type' => ['required_without:institution_id', 'nullable', Rule::in(array_keys(Enseignement::TYPES))],
            'libelle' => ['nullable', 'string', 'max:120'],
            'ville' => ['required', 'string', 'max:120'],
            'quartier' => ['nullable', 'string', 'max:120'],
            'compare' => ['accepted'],
        ], [
            'compare.accepted' => 'Vérifiez d’abord que l’école ou ce site n’existe pas déjà dans le catalogue.',
        ]);

        try {
            $site = DB::transaction(function () use ($request, $champs): Campus {
                $ecole = ! empty($champs['institution_id'])
                    ? Institution::query()->lockForUpdate()->findOrFail($champs['institution_id'])
                    : Institution::create(['name' => trim((string) $champs['nom']), 'kind' => (string) $champs['type']]);

                $site = new Campus;
                $site->institution_id = $ecole->id;
                $site->label = isset($champs['libelle']) && trim((string) $champs['libelle']) !== '' ? trim((string) $champs['libelle']) : null;
                $site->city = trim($champs['ville']);
                $site->district = isset($champs['quartier']) && trim((string) $champs['quartier']) !== '' ? trim((string) $champs['quartier']) : null;
                $site->publication = Publication::Brouillon;
                $cle = array_map(fn (?string $v): string => Str::slug($v ?? ''), [$ecole->name, $site->city, $site->district, $site->label]);
                $site->registration_key = hash('sha256', implode('|', $cle));
                $site->save();

                activity('ecoles')->causedBy($request->user())->performedOn($site)->event('creation_catalogue')
                    ->withProperties(['ecole' => $ecole->id])->log('Site créé au catalogue (brouillon)');

                return $site;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'campuses_registration_key_unique')) {
                throw $e;
            }
            throw ValidationException::withMessages(['nom' => 'Un site identique existe déjà pour cet établissement et ce lieu.']);
        }

        return to_route('admin.catalogue.index')->with('status', 'Site ajouté en brouillon ('.$site->displayName().').');
    }
}
