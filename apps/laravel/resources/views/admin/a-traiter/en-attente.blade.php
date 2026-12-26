@use('App\Actions\Pages\AccordDePublication')
@use('App\Support\Demandes\Demande')
@use('App\Support\Demandes\MotsDEtat')
{{-- Prêt, mais cette personne ne peut pas finir seule : hors de « À publier », avec ce qu'on attend. --}}
@if ($enAttente->isNotEmpty())
    <section aria-labelledby="titre-en-attente">
        <h2 id="titre-en-attente">En attente</h2>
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
