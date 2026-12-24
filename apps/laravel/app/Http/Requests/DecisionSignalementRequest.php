<?php

namespace App\Http\Requests;

use App\Actions\Ecoles\ReconnaitreEcole;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\SchoolReport;
use App\Support\Enseignement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecisionSignalementRequest extends FormRequest
{
    /** Répondre devant les fiches qui ressemblent, c'est avoir comparé. */
    protected function prepareForValidation(): void
    {
        if ($this->input('reponse') === 'autre' || $this->filled('vues')) {
            $this->merge(['compare' => '1']);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        if (ReconnaitreEcole::choix($this->input('reponse')) !== null) {
            return ['reponse' => ['string']];
        }

        return [
            'revision' => ['required', 'integer', 'min:1'],
            'geste' => ['required', 'in:preciser,refuser,examen,creer,ajouter,rattacher'],
            'message' => ['required', 'string', 'max:500'],
            'nom' => ['required_if:geste,creer', 'nullable', 'string', 'max:200'],
            'type' => ['required_if:geste,creer', 'nullable', Rule::in(array_keys(SchoolReport::TYPES))],
            'ville' => ['required_if:geste,ajouter,creer', 'nullable', 'string', 'max:120'],
            'quartier' => ['nullable', 'string', 'max:120'],
            'libelle' => ['nullable', 'string', 'max:120'],
            'site' => ['required_if:geste,rattacher', 'nullable', 'uuid'],
            'ecole' => ['required_if:geste,ajouter', 'nullable', 'uuid'],
            'compare' => ['required_if:geste,creer,ajouter,rattacher', 'sometimes', 'accepted'],
            'portee' => ['sometimes', 'accepted'],
            ...ReconnaitreEcole::REPONSE,
            'crediter_relais' => ['sometimes', 'boolean'],
            'montant_relais' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            // Ce que le relais a relevé, vérifié et corrigé avant d'entrer dans la fiche.
            'sigle' => ['nullable', 'string', 'max:24'],
            'repere' => ['nullable', 'string', 'max:250'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-6,5'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:10,20'],
            'visite' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.ContenuRubrique::jour()],
            'cycles' => ['nullable', 'array'],
            'cycles.*' => ['string', Rule::in(array_keys(Enseignement::CYCLES))],
            'equipements' => ['nullable', 'array'],
            'equipements.*' => ['string', Rule::in(array_keys(ContenuRubrique::EQUIPEMENTS))],
            // Le choix fait devant la comparaison avec une fiche existante.
            'choix' => ['nullable', 'array'],
            'choix.*' => ['in:garder,remplacer'],
            'version_fiche' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        $position = 'Renseignez à la fois la latitude et la longitude, ou laissez les deux vides.';

        return [
            'message.required' => 'Écrivez l’explication envoyée à la personne.',
            'nom.required_if' => 'Indiquez le nom de l’école.',
            'ville.required_if' => 'Indiquez la ville ou la localité.',
            'compare.accepted' => 'Comparez les sites avant de décider.',
            'compare.required_if' => 'Comparez les sites avant de décider.',
            'sigle.max' => 'Le sigle doit rester sous :max caractères.',
            'repere.max' => 'Le repère doit rester sous :max caractères.',
            'latitude.required_with' => $position,
            'longitude.required_with' => $position,
            'latitude.between' => 'La latitude doit se situer en République du Congo (-6 à 5).',
            'longitude.between' => 'La longitude doit se situer en République du Congo (10 à 20).',
            'visite.before_or_equal' => 'La date de visite ne peut pas être dans le futur.',
        ];
    }
}
