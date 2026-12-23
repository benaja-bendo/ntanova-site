@use('App\Actions\Pages\RenseignementsPublics')
@use('App\Support\Enseignement')
@if($mot)
    <section>
        <h2>Le mot de la direction</h2>
        <blockquote>{{ $mot }}</blockquote>
        <p class="note">Déclaration du {{ Enseignement::date($site->statement_stated_on) }}.</p>
    </section>
@endif
@if($inscriptions->isNotEmpty() || $echeance)
    @php($calendrier = RenseignementsPublics::calendrier($inscriptions))
    <section id="inscriptions">
        <h2>Préparer l’inscription</h2>
        @if($echeance)
            <p class="alerte"><strong>{{ $echeance['school_year'] }}</strong> · Date limite annoncée pour le {{ Enseignement::date($echeance['deadline']) }}.</p>
            <p class="note">{{ Enseignement::provenance($echeance['source'] ?? null) }}, le {{ Enseignement::date($echeance['declared_on']) }}. Vérifiez la disponibilité avant de vous déplacer.</p>
        @endif
        @if(!$calendrier['utiles'] && !$echeance)<p>Aucune date annoncée pour les prochaines inscriptions.</p>@endif
        @foreach($calendrier['utiles'] as $dossier)
            @include('fiche.inscription')
        @endforeach
        @if($calendrier['precedentes'])
            <details>
                <summary>Années précédentes</summary>
                @foreach($calendrier['precedentes'] as $dossier)
                    @include('fiche.inscription')
                @endforeach
            </details>
        @endif
    </section>
@endif
@if($capacites)
    <section id="classes">
        <h2>Places et effectifs annoncés</h2>
        @foreach($capacites as $annonce)
            <p><strong>{{ $annonce['classe'] }}</strong> · {{ $annonce['etat'] }}@if($annonce['precision']) · {{ $annonce['precision'] }}@endif</p>
            <p class="note">{{ Enseignement::provenance($annonce['source'] ?? null) }}, le {{ Enseignement::date($annonce['date']) }}.</p>
        @endforeach
        <p>Un effectif ne garantit pas de place. Confirmez auprès de l’établissement.</p>
    </section>
@endif
@if($equipements)
    <section>
        <h2>Sur place</h2>
        @foreach($equipements as $fait)
            <p><strong>{{ $fait['nom'] }}</strong> · {{ $fait['etat'] }}@if($fait['note']) · {{ $fait['note'] }}@endif</p>
            <p class="note">{{ $fait['source'] }}, le {{ Enseignement::date($fait['date']) }}.</p>
        @endforeach
    </section>
@endif
@if($agrements->isNotEmpty())
    <section>
        <h2>Références administratives</h2>
        @foreach($agrements as $acte)
            <h3>{{ ($acte['custom_kind'] ?? null) ?: (['agrement'=>'Agrément','autorisation_ouverture'=>'Autorisation d’ouverture','reconnaissance'=>'Reconnaissance'][$acte['kind']] ?? 'Document') }}</h3>
            @if(!empty($acte['program_id']))<p>{{ $formations->find($acte['program_id'])?->title }}</p>@endif
            <p>{{ $acte['reference'] ?? '' }} @if(!empty($acte['issued_on'])) · {{ Enseignement::date($acte['issued_on']) }}@endif</p>
            @if($source=App\Actions\Reprise\LireVitrine::lien($acte['source_url'] ?? null))
                <a href="{{ $source }}" rel="noreferrer">{{ ($acte['source_label'] ?? null) ?: 'Consulter la source' }}</a>
            @elseif(!empty($acte['source_label']))<p>{{ $acte['source_label'] }}</p>@endif
        @endforeach
        <p class="note">Vérifiez la portée de chaque document auprès de l’autorité concernée.</p>
    </section>
@endif
@if($actualites->isNotEmpty())
    <section>
        <h2>Actualités</h2>
        @foreach($actualites as $article)
            <h3>{{ $article['title'] }}</h3>
            <p class="note">{{ ($article['provided_by_school'] ?? false) ? 'Établissement' : 'NTanova' }} · {{ Enseignement::date($article['published_on']) }}</p>
            <p>{{ $article['body'] }}</p>
            @if(!empty($article['media_code']) && $site->media->contains('public_code',$article['media_code']))
                <a data-photo href="{{ route('annuaire.media',[$numero,$article['media_code'],'grand']) }}">{{ ($article['media_caption'] ?? null) ?: 'Voir la photo' }}</a>
            @endif
        @endforeach
    </section>
@endif
