@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Fonctions de l’équipe">
    <x-contexte :mandat="$direction"/>
    <p><a href="{{ AdressesEcole::espace($direction) }}">Revenir à l’espace de direction</a></p>
    @if ($fonctions->count())
        <h2>Fonctions existantes</h2>
        @foreach ($fonctions as $f)
            <x-ui.ligne href="{{ AdressesEcole::fonctions($direction, ['fonction' => $f->id]) }}">
                <strong>{{ $f->name }}</strong>
                <span>{{ $f->campus?->displayName($sites) ?? 'Tous les sites' }} · version {{ $f->revision }}</span>
            </x-ui.ligne>
        @endforeach
    @endif
    <h2>Créer à partir d’un modèle</h2>
    <nav aria-label="Modèles de départ">
        @foreach (\App\Models\SchoolFunction::MODELES as $code=>$base)
            <a href="{{ AdressesEcole::fonctions($direction, ['modele' => $code]) }}">{{ $base['nom'] }}</a>
        @endforeach
    </nav>
    <form method="post" class="dossier" action="{{ AdressesEcole::fonctionsAdapter($direction) }}">
        @csrf
        <h2>{{ $fonction ? 'Modifier la version '.$fonction->revision : 'Nouvelle fonction' }}</h2>
        @if ($ancienne)<x-ui.message>Vous reprenez la version {{ $ancienne->revision }}. Les autres versions seront conservées.</x-ui.message>@endif
        <input type="hidden" name="modele" value="{{ $modele }}">
        <input type="hidden" name="revision" value="{{ $fonction?->revision ?? 0 }}">
        @if ($fonction)<input type="hidden" name="fonction" value="{{ $fonction->id }}">@endif
        <label>Intitulé <input name="nom" maxlength="80" required value="{{ old('nom',$nom) }}"></label>
        @if ($fonction || $direction->campus_id)
            <input type="hidden" name="site" value="{{ $fonction->campus_id ?? $direction->campus_id }}">
        @else
            <label>Où utiliser cette fonction ?
                <select name="site">
                    <option value="">Tous les sites de l’établissement</option>
                    @foreach ($sites as $site)
                        <option value="{{ $site->id }}" @selected(old('site')===$site->id)>{{ $site->nomEtVille($sites) }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <fieldset>
            <legend>Gestes autorisés</legend>
            @foreach (\App\Models\SchoolFunction::disponibles() as $cle=>$texte)
                <label><input type="checkbox" name="droits[]" value="{{ $cle }}" @checked(in_array($cle,old('droits',$droits),true))> {{ $texte }}</label>
            @endforeach
        </fieldset>
        @if (array_diff($fonction->permissions ?? [], array_keys(\App\Models\SchoolFunction::disponibles())))
            <p>Des droits liés à des essais aujourd’hui en pause restent sur cette fonction. Ils ne sont pas détaillés ici.</p>
        @endif
        <p>Les rôles, la gestion d’équipe et l’accord sur les frais restent réservés à la direction.</p>
        <button name="geste" value="apercu">Vérifier les changements</button>
    </form>
    @if ($versions->count()>1)
        <h2>Reprendre une version précédente</h2>
        @foreach ($versions->skip(1) as $v)
            <p><a href="{{ AdressesEcole::fonctions($direction, ['fonction' => $fonction->id, 'version' => $v->revision]) }}">{{ $v->name }} · version {{ $v->revision }}</a></p>
        @endforeach
    @endif
</x-mise-en-page>
