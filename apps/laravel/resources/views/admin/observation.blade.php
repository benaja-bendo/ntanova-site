@use('App\Actions\Ecoles\AlertesReleve')
@use('App\Actions\Ecoles\LireReleve')
@use('App\Http\Controllers\CarteController')
@use('App\Models\SchoolReportContact')
@use('App\Models\SchoolReportPhoto')
@use('App\Support\Enseignement')
@php
    // L'enseigne d'abord : elle confirme le nom.
    $photos = $item->photos->sortBy(fn (SchoolReportPhoto $photo): int => $photo->role === 'signboard' ? 0 : 1)->values();
    $autres = array_diff($releve['manques'], AlertesReleve::ATTENDUS, ['position']);
    $tuiles = CarteController::urlTuiles();
    $voisine = $proche ? ['longitude' => (float) $proche['site']->longitude, 'latitude' => (float) $proche['site']->latitude, 'nom' => $proche['site']->institution->name, 'metres' => $proche['metres']] : null;
@endphp
<div class="examen-releve">
    <section class="photos-examen" aria-label="Photos du relevé">
        @forelse ($photos as $photo)
            @php($role = SchoolReportPhoto::ROLES[$photo->role] ?? 'Photo')
            <figure>
                <a data-photo href="{{ route('admin.signalements.photo', [$item, $photo]) }}"><img width="{{ $photo->width }}" height="{{ $photo->height }}" src="{{ route('admin.signalements.photo', [$item, $photo]) }}" alt="{{ $role }}" @unless ($loop->first) loading="lazy" @endunless></a>
                <figcaption class="indication">{{ $role }}@if ($loop->first) · photo privée, touche pour agrandir @endif</figcaption>
            </figure>
        @empty
            <p class="sans-photo">{{ $releve['visite_type'] === 'correction' ? 'Les photos sont dans le relevé d’origine.' : 'Aucune photo dans ce relevé.' }}</p>
        @endforelse
    </section>

    <section aria-labelledby="titre-releve">
        <h2 id="titre-releve">Ce que le relais a vu</h2>
        @if ($releve['corrige'])
            <p>Cette correction concerne
                <a href="{{ route('admin.signalements.examiner', $releve['corrige']) }}">{{ $releve['corrige']->school_name }}</a>
                · {{ $item::ETATS[$releve['corrige']->status] }}.
            </p>
        @elseif ($releve['enseigne_reprise'])
            <p>Relevé d’origine repris de l’ancien système · {{ $releve['enseigne_reprise'] }}</p>
        @endif
        <dl class="faits-releve">
            @if ($releve['visite'])
                <div><dt>Visite sur place</dt><dd>{{ Enseignement::date($releve['visite']) }}</dd></div>
            @endif
            @foreach (['Type' => $releve['type'] ? $item::TYPES[$releve['type']] : null, 'Sigle' => $releve['sigle'],
                'Niveaux' => implode(', ', array_map(fn (string $cle): string => Enseignement::CYCLES[$cle], $releve['niveaux'])), 'Repère' => $releve['repere']] as $terme => $valeur)
                @if (filled($valeur))<div><dt>{{ $terme }}</dt><dd>{{ $valeur }}</dd></div>@endif
            @endforeach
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
        @if ($autres)<p class="indication">Pas noté non plus : {{ implode(', ', $autres) }}.</p>@endif
        @if ($item->relationLoaded('contacts') && $item->contacts->isNotEmpty())
            <details>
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
    </section>

    <section class="lieu-releve" aria-labelledby="titre-lieu">
        <h2 id="titre-lieu">Où c’est</h2>
        @if ($releve['position'])
            {{-- Rien ne part ailleurs : le fond de carte est celui du site. Sans lui, les mots disent la même chose. --}}
            <div class="carte-releve" hidden data-carte-releve data-tuiles="{{ $tuiles }}" data-point='@json($releve['position'] + ['precision' => $releve['precision']])' data-voisine='@json($voisine)'></div>
            <p class="indication" data-legende hidden>En vert, l’école relevée<span data-cercle hidden> ; le cercle dit la précision</span>.@if ($voisine) En jaune, l’école connue la plus proche{{ $proche['metres'] < 1500 ? '' : ' : éloigne la carte pour la voir' }}.@endif @if ($tuiles)<a href="https://www.openstreetmap.org/copyright" rel="noreferrer">© les contributeurs d’OpenStreetMap</a>@endif</p>
            <p class="indication" role="status" data-panne hidden>La carte ne s’affiche pas. Le lieu se lit ici en mots.</p>
            <p><strong>Position relevée{{ $releve['precision'] !== null ? ', à '.round($releve['precision']).' m près' : '' }}</strong> · {{ implode(', ', $releve['position']) }}</p>
        @else
            <p>Le relais n’a pas pu prendre la position.</p>
        @endif
        @if ($proche)
            <p>École connue la plus proche : <strong>{{ $proche['site']->institution->name }}</strong>@if ($proche['site']->district) ({{ $proche['site']->district }})@endif, à {{ LireReleve::distance($proche['metres']) }}.</p>
        @elseif ($releve['position'])
            <p>Aucune école connue n’a de position à comparer.</p>
        @endif
    </section>

    <div>
        <section class="cloche-releve" aria-labelledby="titre-cloche">
            <h2 id="titre-cloche">Ce qui cloche</h2>
            @if ($alertes || $proches)
                <ul>
                    @foreach ($alertes as $alerte)<li>{{ $alerte }}</li>@endforeach
                    @if ($proches)<li>{{ Enseignement::nombre(count($proches), 'école enregistrée lui ressemble', 'écoles enregistrées lui ressemblent') }}</li>@endif
                </ul>
            @else
                <p>Rien à signaler.</p>
            @endif
        </section>
        @include('admin.signalement.decision')
    </div>
</div>
