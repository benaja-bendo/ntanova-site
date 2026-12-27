@use('App\Actions\Ecoles\FusionnerBrouillons')
@use('App\Actions\Ecoles\ReconnaitreEcole')
@use('App\Support\MotsDuDossier')
{{-- Deux fiches côte à côte. D'abord laquelle reste, puis ce qu'il faut trancher, puis ce qui passe seul. --}}
@php
    $repris = old('formulaire') === 'fusionner';
    $par = collect($lignes)->groupBy('etat');
    $choix = $par->get('choix', collect());
@endphp
<div class="comparaison" data-fusion="{{ $reste->id }}">
    <dl class="comparaison-cotes">
        @foreach ([['Cette fiche sera rangée', $site], ['Celle-ci reste', $reste]] as [$place, $fiche])
            <div @class(['comparaison-propose' => $loop->last])>
                <dt>{{ $place }}</dt>
                <dd><strong>@if ($loop->last)<a href="{{ route('admin.catalogue.site', $fiche) }}">{{ FusionnerBrouillons::nommer($fiche) }}</a>@else{{ FusionnerBrouillons::nommer($fiche) }}@endif</strong></dd>
                <dd>{{ Str::ucfirst(ReconnaitreEcole::etat($fiche)) }}</dd>
                <dd><span class="indication">Origine de la fiche (privé)</span>@foreach (MotsDuDossier::provenance($fiche) as $ligne)<br>{{ $ligne }}@endforeach</dd>
                <dd>@if ($photos[$fiche->id] ?? null)<img class="mt-2 h-auto w-full max-w-72 rounded-md" src="{{ $photos[$fiche->id] }}" alt="Photo de {{ $fiche->institution->name }}" loading="lazy">@else<span class="indication">Pas encore de photo</span>@endif</dd>
            </div>
        @endforeach
    </dl>
</div>
<p class="indication">Un portail partagé ou deux lieux d’une même école ne sont pas un doublon : compare le nom, l’adresse, la position et les photos avant de décider.</p>
@if ($gains !== [])
    <x-ui.message>{{ FusionnerBrouillons::direGains($gains) }} La fusion n’y change rien. <a href="{{ route('admin.paie.index') }}">Ouvrir la paie des relais</a></x-ui.message>
@endif
@if ($simulation['risques'] === [] && $peutDeplacer)
    <form method="post" action="{{ $ici->sur(route('admin.catalogue.fusionner', $site)) }}" @if ($repris) id="saisie" data-non-envoye @endif>
        @csrf
        <input type="hidden" name="formulaire" value="fusionner">
        <input type="hidden" name="reste" value="{{ $reste->id }}">
        <input type="hidden" name="preuve" value="{{ $preuve }}">
        <x-erreur champ="fusion" viser/>
@endif
<h4><strong>{{ $choix->isEmpty() ? 'Les deux fiches ne se contredisent pas' : 'Que faut-il garder ?' }}</strong></h4>
@foreach ($choix as $une)
    <fieldset class="rapprochement">
        <legend>{{ $une['champ'] }}</legend>
        @if ($une['note'])<p class="indication">{{ $une['note'] }}</p>@endif
        <x-erreur :champ="'choix.'.$une['cle']"/>
        <div>
            @foreach (['range' => 'Fiche rangée', 'reste' => 'Fiche qui reste'] as $cote => $nom)
                <label><input type="radio" name="choix[{{ $une['cle'] }}]" value="{{ $cote }}" required @checked($repris && old('choix.'.$une['cle']) === $cote)>
                    <span>{{ $nom }}<br><strong>{{ $une[$cote]['texte'] }}</strong>@if ($une[$cote]['source'] !== '')<br><span class="indication">{{ Str::ucfirst($une[$cote]['source']) }}</span>@endif
                        @if ($une[$cote]['photo'])<br><img src="{{ $une[$cote]['photo'] }}" alt="{{ $une['champ'] }}, {{ Str::lcfirst($nom) }}" loading="lazy">@endif</span></label>
            @endforeach
        </div>
    </fieldset>
@endforeach
@foreach (['range' => 'Repris de la fiche rangée', 'reste' => 'Gardé de la fiche qui reste', 'laisse' => 'Pas repris'] as $etat => $titre)
    @if ($par->has($etat))
        <h4><strong>{{ $titre }}</strong></h4>
        <ul>
            @foreach ($par[$etat] as $une)
                @php($dit = $une[$etat === 'reste' ? 'reste' : 'range'])
                <li>{{ $une['champ'] }} : <strong>{{ $dit['texte'] }}</strong>@if ($dit['source'] !== '') · {{ $dit['source'] }}@endif @if ($une['note']) ({{ rtrim($une['note'], '.') }})@endif</li>
            @endforeach
        </ul>
    @endif
@endforeach
@if ($par->has('pareil'))
    <p>Pareil des deux côtés : {{ $par['pareil']->pluck('champ')->implode(', ') }}.</p>
@endif
@if ($simulation['risques'] === [] && $peutDeplacer)
        <x-ui.champ nom="motif" id="motif-fusion" libelle="Pourquoi c’est la même école" aide="Reste dans l’administration." lignes="2" minlength="3" maxlength="500" required :fautif="$repris">{{ $repris ? old('motif') : '' }}</x-ui.champ>
        <x-ui.bouton second>Relire avant de réunir</x-ui.bouton>
    </form>
@elseif ($simulation['risques'] === [])
    <p class="indication">Pour réunir ces fiches, il faut aussi le droit de publier.</p>
@endif
