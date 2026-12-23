@use('App\Actions\Ecoles\LireReleve')
@use('App\Models\SchoolReportContact')
@use('App\Models\SchoolReportPhoto')
@use('App\Support\Enseignement')
@php
    // L'enseigne d'abord : elle confirme le nom.
    $photos = $item->photos->sortBy(fn (SchoolReportPhoto $photo): int => $photo->role === 'signboard' ? 0 : 1);
    $manques = [...$releve['manques'], ...($photos->contains('role', 'signboard') ? [] : ['photo de l’enseigne'])];
@endphp
<section class="dossier" aria-labelledby="titre-releve">
    <h2 id="titre-releve" class="mt-0">Ce que le relais a vu</h2>
    @if ($releve['corrige'])
        <p>Cette correction concerne
            <a href="{{ route('admin.signalements.examiner', $releve['corrige']) }}">{{ $releve['corrige']->school_name }}</a>
            · {{ $item::ETATS[$releve['corrige']->status] }}.
        </p>
    @elseif ($releve['enseigne_reprise'])
        <p>Relevé d’origine repris de l’ancien système · {{ $releve['enseigne_reprise'] }}</p>
    @endif
    <dl class="faits-releve">
        @if ($releve['pris_le'])
            <div><dt>{{ LireReleve::VISITES[$releve['visite_type']] }}</dt><dd>{{ $releve['pris_le']->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH:mm') }}</dd></div>
        @endif
        @if ($releve['visite_type'] === 'correction' && $releve['visite'])
            <div><dt>Visite sur place</dt><dd>{{ Enseignement::date($releve['visite']) }}</dd></div>
        @endif
        @foreach (['Type' => $releve['type'] ? $item::TYPES[$releve['type']] : null, 'Sigle' => $releve['sigle'],
            'Niveaux' => implode(', ', array_map(fn (string $cle): string => Enseignement::CYCLES[$cle], $releve['niveaux'])), 'Repère' => $releve['repere']] as $terme => $valeur)
            @if (filled($valeur))<div><dt>{{ $terme }}</dt><dd>{{ $valeur }}</dd></div>@endif
        @endforeach
        @if ($releve['position'])
            <div>
                <dt>Position</dt>
                <dd>
                    {{ implode(', ', $releve['position']) }}@if ($releve['precision'] !== null), à {{ round($releve['precision']) }} m près @endif<br>
                    <a class="lien-compte" rel="noreferrer" href="https://www.google.com/maps/search/?api=1&amp;query={{ implode(',', $releve['position']) }}">Voir ce point sur une carte</a>
                </dd>
            </div>
        @endif
        @if ($proche)
            <div><dt>École la plus proche</dt><dd>{{ $proche['site']->institution->name }}@if ($proche['site']->district) ({{ $proche['site']->district }})@endif, à {{ LireReleve::distance($proche['metres']) }}</dd></div>
        @endif
        @if ($releve['equipements'])
            <div><dt>Équipements</dt><dd>{{ implode(', ', array_map(LireReleve::equipement(...), array_keys($releve['equipements']), $releve['equipements'])) }}</dd></div>
        @endif
        @if ($releve['formations'])
            <div><dt>Formations vues</dt><dd>@foreach ($releve['formations'] as $formation){{ $formation['texte'] }}@if (! $loop->last)<br>@endif @endforeach</dd></div>
        @endif
        @foreach ($releve['notes'] as $terme => $valeur)
            <div><dt>{{ $terme }}</dt><dd>{{ $valeur }}</dd></div>
        @endforeach
        @if ($releve['enseigne'])
            <div><dt>Numéro sur l’enseigne</dt><dd>{{ $releve['enseigne'] }}<br><span class="indication">Privé tant que l’école n’a pas dit oui.</span></dd></div>
        @endif
    </dl>
    @if ($manques)
        <p class="attention"><strong>Non relevé :</strong> {{ implode(', ', $manques) }}.</p>
    @endif
</section>
@if ($photos->isNotEmpty())
    <section aria-label="Photos du relevé">
        <div class="photos-releve">
            @foreach ($photos as $photo)
                <figure>
                    <a href="{{ route('admin.signalements.photo', [$item, $photo]) }}"><img width="{{ $photo->width }}" height="{{ $photo->height }}" src="{{ route('admin.signalements.photo', [$item, $photo]) }}" alt="{{ SchoolReportPhoto::ROLES[$photo->role] ?? 'Photo' }}"></a>
                    <figcaption class="indication">{{ SchoolReportPhoto::ROLES[$photo->role] ?? 'Photo' }} · photo privée</figcaption>
                </figure>
            @endforeach
        </div>
    </section>
@endif
@if ($item->relationLoaded('contacts') && $item->contacts->isNotEmpty())
    <details class="dossier">
        <summary>Contacts privés de la direction</summary>
        @foreach ($item->contacts as $contact)
            @php($personne = $contact->details)
            <p><strong>{{ SchoolReportContact::FONCTIONS[$personne['fonction'] ?? ''] ?? 'Direction' }}</strong> {{ $personne['precisionFonction'] ?? '' }} · {{ $personne['nom'] ?? '' }}</p>
            @if ($personne['accord'] ?? false)
                @if (filled($personne['whatsapp'] ?? null))<p>WhatsApp · +{{ $personne['whatsapp'] }}</p>@endif
                @if (filled($personne['accordLe'] ?? null))<p>Accord du {{ Enseignement::date($personne['accordLe']) }}.</p>@endif
            @else
                <p>Aucun accord pour utiliser un numéro.</p>
            @endif
            @if (filled($personne['note'] ?? null))<p>{{ $personne['note'] }}</p>@endif
        @endforeach
    </details>
@endif
