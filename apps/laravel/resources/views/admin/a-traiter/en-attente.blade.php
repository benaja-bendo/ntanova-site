@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\AccordDePublication')
@use('App\Support\Demandes\Demande')
@use('App\Support\Demandes\MotsDEtat')
{{-- Prêt, mais cette personne ne peut pas finir seule : hors de « À publier », avec ce qu'on attend. --}}
@if ($enAttente->isNotEmpty() || $gardees)
    <section aria-labelledby="titre-en-attente">
        <h2 id="titre-en-attente">En attente</h2>
        {{-- Pendant un désaccord, rien ne se perd : chaque école, sa raison, ce qui attend, et où débloquer. --}}
        @foreach (collect($gardees)->groupBy('institutionId') as $ecole => $lignesGardees)
            <article class="dossier" data-gardees>
                @unless ($dossier)<h3>{{ $lignesGardees->first()->nom }}</h3>@endunless
                <p>{{ DesaccordOuvert::MOTIF }}</p>
                <ul>
                    @foreach ($lignesGardees as $ligne)
                        <li><a href="{{ $choisir($ligne->cle) }}">{{ $ligne->changement }}</a> <span class="indication">{{ implode(' · ', array_filter([$ligne->attente(), $dossier ? null : $ligne->lieu])) }}</span></li>
                    @endforeach
                </ul>
                @if (auth()->user()->peutEnInterne('acces'))
                    <p><x-ui.bouton :href="$lien(route('admin.gouvernance.voir', $ecole))" second>Régler le désaccord</x-ui.bouton></p>
                @else
                    <p>La personne qui gère les accès doit s’en occuper.</p>
                @endif
            </article>
        @endforeach
        @if ($nombreGardees > count($gardees))<p class="indication">Et {{ $nombreGardees - count($gardees) }} de plus, à lire dans le dossier de chaque école.</p>@endif
        @foreach ($enAttente as $accord)
            <article class="dossier">
                <h3><a href="{{ $lien(route('admin.accords.site', [$accord->campus, $accord->section])) }}">{{ $dossier ? $accord->section->titre() : $accord->campus->institution->name }}</a></h3>
                @unless ($dossier)<p>{{ $accord->section->titre() }} · {{ $accord->campus->nomEtVille() }}</p>@endunless
                <p><x-ui.etat>{{ MotsDEtat::mot('a_deux', false) }}</x-ui.etat></p>
                <p>{{ AccordDePublication::NUMERO_RETIRE }}</p>
                <p class="indication">{{ Demande::depuis('Noté', $accord->agreed_at, true) }}</p>
            </article>
        @endforeach
    </section>
@endif
