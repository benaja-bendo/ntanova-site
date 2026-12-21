<?php

namespace App\Actions\Formations;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Support\Enseignement;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class ConstaterFormation
{
    /** Lecture anonyme de la fiche et du lien partagé avant de rouvrir la transaction. */
    public function handle(ProgramProposal $item, string $origine): bool
    {
        $site = Campus::query()->publiques()->find($item->campus_id);
        $formation = $site?->programs()->find($item->program_id);
        if (! $site || ! $formation || ! $this->correspond($formation, $item)) {
            return false;
        }
        $url = $origine.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
        $code = $this->codeGroupe($item);
        $partage = $url.'?'.Arr::query(array_filter(['formation' => $formation->public_code, 'groupe' => $code]));
        try {
            $conforme = $this->observer($url, $site, $formation, null, false) && $this->observer($partage, $site, $formation, $code, true);
        } catch (ConnectionException) {
            $conforme = false;
        }

        return DB::transaction(function () use ($item, $site, $conforme): bool {
            $courant = Campus::query()->publiques()->lockForUpdate()->find($site->id);
            $proposition = ProgramProposal::query()->lockForUpdate()->findOrFail($item->id);
            $formation = $courant?->programs()->lockForUpdate()->find($proposition->program_id);
            if (! $courant || ! $formation || $courant->page_version !== $site->page_version
                || $proposition->revision !== $item->revision || ! $this->correspond($formation, $proposition)) {
                return false;
            }
            $proposition->status = $conforme ? 'constatee' : 'echec';
            $proposition->observed_at = $conforme ? now() : null;
            $proposition->save();
            $proposition->tracer(null, $proposition->status);

            return $conforme;
        });
    }

    private function correspond(CampusProgram $formation, ProgramProposal $item): bool
    {
        return in_array($item->status, ProgramProposal::A_VERIFIER, true)
            && $formation->revision === ($item->base_revision ?? 0) + 1
            && ($item->operation === 'retirer' ? $formation->retired_at !== null
                : $formation->retired_at === null && ContenuFormation::edition($formation) == $item->payload['apres']);
    }

    private function codeGroupe(ProgramProposal $item): ?string
    {
        if ($item->operation === 'ajouter_groupe') {
            $groupes = $item->payload['apres']['sessions'];

            return $groupes[array_key_last($groupes)]['code'];
        }

        return $item->session_code;
    }

    private function observer(string $url, Campus $site, CampusProgram $formation, ?string $code, bool $partage): bool
    {
        $reponse = Http::withoutRedirecting()->timeout(4)->withHeaders(['Cache-Control' => 'no-cache'])->get($url);
        if (! $reponse->ok() || blank($reponse->body())) {
            return false;
        }
        $document = HTMLDocument::createFromString($reponse->body(), LIBXML_NOERROR, 'UTF-8');
        $fiches = $document->querySelectorAll('main article[data-fiche]');
        $fiche = $fiches->item(0);
        if ($fiches->length !== 1 || ! $fiche || ! $this->visible($fiche)
            || $fiche->getAttribute('data-fiche') !== (string) $site->public_number
            || $fiche->getAttribute('data-version-page') !== (string) $site->page_version) {
            return false;
        }
        $selecteur = '[data-offre="'.$formation->public_code.'"]';
        $groupes = collect($formation->sessions)->filter(fn ($g) => ! filled($g['ends_on'] ?? null) || $g['ends_on'] >= ContenuFormation::jour())->keyBy('code');
        $retrait = $formation->retired_at !== null;
        $groupeRetire = $code !== null && ! $groupes->has($code);
        if ($partage && ($retrait || $groupeRetire)) {
            $alerte = $fiche->querySelector('[role="status"].alerte');
            if (! $alerte || ! $this->visible($alerte) || ! str_contains($alerte->textContent, 'Ce choix n’est plus disponible')
                || $fiche->querySelector('.choix-recu')) {
                return false;
            }
        }
        if ($retrait) {
            return ! $fiche->querySelector($selecteur) && ! $fiche->querySelector('a[href*="?formation='.$formation->public_code.'"]');
        }
        $selection = $partage && ! $groupeRetire;
        $cartes = $fiche->querySelectorAll(($selection ? '.choix-recu ' : '#cours ').$selecteur);
        $carte = $cartes->item(0);
        if ($cartes->length !== 1 || ! $carte || ! $this->visible($carte)
            || $carte->getAttribute('data-revision') !== (string) $formation->revision
            || ! $this->texte($carte, $selection ? 'h2' : 'h3 a', $formation->title)) {
            return false;
        }
        $details = Enseignement::details($formation);
        if ($details && ! $this->texte($carte, 'p', implode(' · ', $details))) {
            return false;
        }
        $conditions = array_filter([$formation->admission_level, Enseignement::SELECTION[$formation->selection] ?? null,
            $formation->diploma_issuer ? 'Diplôme délivré par '.$formation->diploma_issuer : null]);
        if ($conditions && ! $this->texte($carte, 'p', implode(' · ', $conditions))) {
            return false;
        }
        if ($selection && $code !== null) {
            $groupes = $groupes->only($code);
        }
        if ($carte->querySelectorAll('[data-groupe]')->length !== $groupes->count()) {
            return false;
        }
        foreach ($groupes as $groupe) {
            if (! $this->seance($carte, $groupe, $formation->public_code)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $groupe */
    private function seance(Element $carte, array $groupe, string $offre): bool
    {
        $session = $carte->querySelector('[data-groupe="'.$groupe['code'].'"]');
        if (! $session || ! $this->visible($session) || ! $this->texte($session, 'a', $groupe['title'])
            || ! str_ends_with((string) $session->querySelector('a')?->getAttribute('href'), '?formation='.$offre.'&groupe='.$groupe['code'])
            || $this->texte($session, 'span', 'Groupe complet') !== ($groupe['full'] ?? false)) {
            return false;
        }
        if (filled($groupe['starts_on'] ?? null)) {
            $debut = $groupe['starts_on'] > ContenuFormation::jour() ? 'Début prévu le ' : 'Début le ';
            if (! $this->texte($session, 'p', $debut.Enseignement::date($groupe['starts_on']))) {
                return false;
            }
        }
        $creneaux = $groupe['slots'] ?? [];
        foreach ($creneaux as $creneau) {
            $texte = Enseignement::JOURS[$creneau['day']].' de '.str_replace(':', ' h ', $creneau['start']).' à '.str_replace(':', ' h ', $creneau['end']);
            if (! $this->texte($session, 'p', $texte)) {
                return false;
            }
        }

        return $creneaux || $this->texte($session, 'p', 'Horaires à confirmer avec l’établissement.');
    }

    private function texte(Element $racine, string $selecteur, string $attendu): bool
    {
        foreach ($racine->querySelectorAll($selecteur) as $element) {
            if ($this->visible($element) && Str::squish($element->textContent) === Str::squish($attendu)) {
                return true;
            }
        }

        return false;
    }

    private function visible(Element $element): bool
    {
        return ! $element->closest('[hidden], [aria-hidden="true"], template, script, style');
    }
}
