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
        if (is_string($this->input('montant_relais'))) {
            $this->merge(['montant_relais' => preg_replace('/[\s\x{A0}\x{202F}]+/u', '', $this->input('montant_relais'))]);
        }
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
            // Une réponse sans décision se contrôle avec la règle commune des motifs, qui nomme le champ.
            'message' => in_array($this->input('geste'), ['preciser', 'refuser', 'examen'], true) ? ['nullable', 'string'] : ['required', 'string', 'max:500'],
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
            'montant_relais' => ['exclude_unless:crediter_relais,1', 'sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'gain_lu' => ['nullable', 'string', 'max:32'],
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
            'photo' => ['nullable', 'uuid'],
            'controle_personnes' => ['nullable', 'string', 'max:3'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        $position = 'Renseigne à la fois la latitude et la longitude, ou laisse les deux vides.';

        return [
            'message.required' => 'Écris l’explication envoyée à la personne.',
            'nom.required_if' => 'Indique le nom de l’école.',
            'ville.required_if' => 'Indique la ville ou la localité.',
            'compare.accepted' => 'Compare les sites avant de décider.',
            'compare.required_if' => 'Compare les sites avant de décider.',
            'montant_relais.required' => $montant = 'Écris le montant en chiffres, sans virgule, par exemple 500.',
            'montant_relais.integer' => $montant,
            'montant_relais.min' => $montant,
            'montant_relais.max' => 'Ce montant dépasse 1 000 000 FCFA : vérifie les zéros.',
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
