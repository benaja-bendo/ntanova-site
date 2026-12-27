@use('App\Actions\Messages\Retirer')
@use('App\Support\Demandes\Place')
<section class="dossier" aria-labelledby="titre-retrait">
    @if ($etape === 'verifier')
        @php($ici = $repris === 'verifier')
        <h2 id="titre-retrait">1. Vérifier qui demande</h2>
        <p>Parle à cette personne avant de retirer quoi que ce soit.</p>
        <form method="post" action="{{ $agir }}" @if ($ici) id="saisie" data-non-envoye @endif>
            @csrf
            <input type="hidden" name="version" value="{{ $message->row_version }}">
            <input type="hidden" name="formulaire" value="verifier">
            <fieldset>
                <legend>Comment as-tu vérifié ?</legend>
                @foreach (Retirer::CONTROLES as $cle => $texte)
                    <label><input type="radio" name="controle" value="{{ $cle }}" required @checked($ici && old('controle') === $cle)> {{ $texte }}</label>
                @endforeach
            </fieldset>
            <x-ui.champ nom="precisions" libelle="Si c’est autrement, dis comment" maxlength="160" autocomplete="off" value="{{ $ici ? old('precisions') : '' }}"/>
            <x-ui.bouton name="geste" value="verifier">C’est bien la bonne personne</x-ui.bouton>
            <x-ui.bouton name="geste" value="verification_impossible" second formnovalidate>Impossible de vérifier</x-ui.bouton>
        </form>
    @elseif ($etape === 'confirmer')
        <h2 id="titre-retrait">2. Confirmer le retrait</h2>
        <p>Les familles ne voient déjà plus cette information. <strong>Une autre personne doit confirmer ce retrait.</strong> Ce message avancera alors tout seul.</p>
        @if ($site)<p><a class="lien-compte" href="{{ route('admin.catalogue.site', $site) }}">Voir la demande dans le dossier de l’école</a></p>@endif
    @else
        <h2 id="titre-retrait">2. Retirer l’information</h2>
        @if (! $site)
            <p>Dis d’abord de quelle école il s’agit, plus bas.</p>
        @else
            @foreach ($faits as $fait)<p>{{ Retirer::parti($fait) }}</p>@endforeach
            @if ($restes)<x-ui.message>Ce numéro reste écrit dans : {{ implode(', ', $restes) }}. <a href="{{ Place::garder(route('admin.catalogue.site', $site)) }}">Corriger ce texte</a></x-ui.message>@endif
            @if ($visibles)
                <ul class="a-retirer">
                    @foreach ($visibles as $visible)
                        <li>
                            @if ($visible['photo'])<img src="{{ route('annuaire.media', [$site->public_number, $visible['photo']->public_code, 'apercu']) }}" alt="{{ $visible['photo']->alt_text }}" width="{{ $visible['photo']->width }}" height="{{ $visible['photo']->height }}" loading="lazy">@endif
                            <p><strong>{{ $visible['nom'] }}</strong><br>@if ($visible['texte'])« {{ $visible['texte'] }} »<br>@endif<span class="indication">Visible sur la page aujourd’hui</span></p>
                            <form method="post" action="{{ $agir }}">
                                @csrf
                                <input type="hidden" name="version" value="{{ $message->row_version }}">
                                <input type="hidden" name="quoi" value="{{ $visible['quoi'] }}">
                                @if ($visible['cible'])<input type="hidden" name="cible" value="{{ $visible['cible'] }}">@endif
                                <x-ui.bouton name="geste" value="retirer" data-retirer :aria-label="Retirer::BOUTONS[$visible['quoi']].($visible['quoi'] === 'page' ? '' : ' : '.$visible['nom'])">{{ Retirer::BOUTONS[$visible['quoi']] }}</x-ui.bouton>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @elseif ($faits->isEmpty())
                <p>{{ ['tel' => 'Aucun numéro ne se retire ici par un bouton.', 'photo' => 'Aucune photo ne se retire ici par un bouton.'][$message->contenu()['aRetirer'] ?? ''] ?? 'Rien ne se retire ici par un bouton.' }}</p>
            @endif
            @if (! in_array($message->contenu()['aRetirer'] ?? '', ['tel', 'photo', 'fiche'], true))
                <h3>Les textes de la page</h3>
                <p>NTanova ne peut pas savoir si un texte parle de cette personne. {{ $textes ? 'Lis chacun d’eux, et corrige celui qui en parle.' : 'Relis la page en entier.' }}</p>
                @if ($textes)
                    <dl class="textes-page">
                        @foreach ($textes as $texte)
                            <div>
                                <dt>{{ $texte['nom'] }}</dt>
                                <dd>« {{ $texte['texte'] }} » <a class="lien-compte" href="{{ Place::garder(route('admin.rubriques.site', [$site, $texte['rubrique']])) }}" aria-label="Corriger : {{ $texte['nom'] }}">Corriger</a></dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            @endif
            <details class="detail-fiche" @if (! $visibles) open @endif>
                <summary>C’est déjà retiré, ou écrit dans un texte</summary>
                <p>Corrige ou retire l’information depuis <a href="{{ Place::garder(route('admin.catalogue.site', $site)) }}">le dossier de l’école</a>. Relis ensuite @if ($site->public_number && $site->publication === \App\Enums\Publication::Publiee)<a href="{{ $site->adressePublique() }}/">la page publique</a>@else la page @endif, puis reviens ici.</p>
                <form method="post" action="{{ $agir }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $message->row_version }}">
                    <label><input type="checkbox" name="relu" value="1" required> J’ai relu la page : l’information n’y est plus</label>
                    <x-ui.bouton name="geste" value="fait" second>Noter que c’est fait</x-ui.bouton>
                </form>
            </details>
        @endif
    @endif
</section>
