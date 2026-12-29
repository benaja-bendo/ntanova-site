@use('App\Support\TelephoneCongo')
@use('App\Actions\Pages\PresenterSite')
{{-- Une seule action pleine, la meilleure façon de joindre l'école. Les autres façons de lui écrire en boutons, le reste en liens. --}}
@php
    $gestes = array_filter([
        'telephone' => $telephone ? ['tel:'.$telephone, 'telephone'] : null,
        'question' => $joignable ? [route('dialogue.ecrire', [$numero, ...$choixPublic, ...($choixPublic ? ['sujet' => isset($choixPublic['classe']) ? 'inscription' : 'formation'] : [])]), 'message'] : null,
        'whatsapp' => $whatsapp ? [$whatsapp, 'message'] : null,
        'site_web' => $siteWeb ? [$siteWeb, 'fleche'] : null,
        'repere' => $site->landmark ? ['#lieu', 'lieu'] : null,
        'carte' => $position && !$site->landmark ? [route('annuaire').'/?vue=carte&ecole='.$numero, 'carte'] : null,
        'prevenir' => $sansContact ? [$cheminContact, 'message'] : null,
        'facebook' => $facebook ? [$facebook, 'fleche'] : null,
    ]);
    $noms = PresenterSite::ACTIONS + ['whatsapp' => 'WhatsApp', 'facebook' => 'Facebook'];
    $boutons = array_filter($gestes, fn ($cle) => in_array($cle, [$premiereAction, 'question', 'whatsapp'], true), ARRAY_FILTER_USE_KEY);
@endphp
@if($sansContact)<p>{{ PresenterSite::SANS_CONTACT }}</p>@endif
<div class="actions">
    @foreach($boutons as $cle => [$adresse, $icone])
        <a @class(['bouton', 'secondaire' => $cle !== $premiereAction]) href="{{ $adresse }}" @if(Str::startsWith($adresse, 'http') && $cle !== 'question') rel="noreferrer" @endif @if(!in_array($cle, ['repere', 'carte', 'prevenir'], true)) data-mesure-contact="{{ $cle }}" @endif><x-public.icone :nom="$icone"/>{{ $noms[$cle] }}</a>
    @endforeach
    {{-- Avec JavaScript, le bouton ouvre aussitôt le partage du téléphone, ou copie le lien. Sinon il montre le lien à copier. --}}
    <details class="partage">
        <summary class="bouton secondaire" aria-label="Partager la page"><x-public.icone nom="partager"/>Partager</summary>
        <div class="panneau">
            <label for="lien-partage">{{ $selection ? 'Lien vers votre sélection' : 'Lien court, accessible sans compte' }}</label>
            <input id="lien-partage" readonly value="{{ $court }}">
            <p class="note" role="status"></p>
        </div>
    </details>
    @foreach(array_diff_key($gestes, $boutons) as $cle => [$adresse, $icone])
        <a class="lien-icone" href="{{ $adresse }}" @if(Str::startsWith($adresse, 'http')) rel="noreferrer" @endif @if(in_array($cle, ['site_web', 'facebook'], true)) data-mesure-contact="{{ $cle }}" @endif>{{ $noms[$cle] }}</a>
    @endforeach
</div>
@if($telephone)
    <div class="telephone">
        @if(isset($rubriques['telephone']))
            <x-public.accord section="telephone" :numero="$numero" :rubrique="$rubriques['telephone']"/>
        @else
            <strong>{{ TelephoneCongo::lisible($telephone) }}</strong>
        @endif
        <p class="note">{{ $sourceTelephone }}</p>
    </div>
@endif
