@use('App\Support\AdressesEcole')
@php($moment = fn (object $v): string => \Illuminate\Support\Carbon::parse($v->created_at)->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH[ h ]mm'))
<x-mise-en-page :mandat="$direction" titre="Accès sur mesure">
    <x-contexte :mandat="$direction"/>
    <p>Composez un accès quand ceux de l’invitation ne conviennent pas. Une fois confirmé, il s’ajoute aux choix de l’invitation.</p>
    <p><a class="lien-compte" href="{{ AdressesEcole::invitations($direction) }}">Inviter une personne</a></p>
    @if ($fonctions->count())
        <h2>Accès déjà composés</h2>
        @foreach ($fonctions as $f)
            <x-ui.ligne href="{{ AdressesEcole::fonctions($direction, ['fonction' => $f->id]) }}">
                <strong>{{ $f->name }}</strong>
                <span>{{ $f->campus?->displayName($sites) ?? 'Tous les lieux' }}</span>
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
        <h2>{{ $fonction ? 'Modifier « '.$fonction->name.' »' : 'Nouvel accès' }}</h2>
        @if ($ancienne)<x-ui.message>Vous reprenez le réglage du {{ $moment($ancienne) }}. Rien ne change avant votre confirmation.</x-ui.message>@endif
        <input type="hidden" name="modele" value="{{ $modele }}">
        <input type="hidden" name="revision" value="{{ $fonction?->revision ?? 0 }}">
        @if ($fonction)<input type="hidden" name="fonction" value="{{ $fonction->id }}">@endif
        <label>Nom de cet accès <input name="nom" maxlength="80" required value="{{ old('nom',$nom) }}"></label>
        @if ($fonction || $direction->campus_id)
            <input type="hidden" name="site" value="{{ $fonction->campus_id ?? $direction->campus_id }}">
        @else
            <label>Pour quel lieu&nbsp;?
                <select name="site">
                    <option value="">Tous les lieux de l’école</option>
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
            <p>Des droits liés à des essais aujourd’hui en pause restent sur cet accès. Ils ne sont pas détaillés ici.</p>
        @endif
        <p>L’équipe et l’accord sur les prix restent toujours à la direction.</p>
        <button name="geste" value="apercu">Vérifier les changements</button>
    </form>
    @if ($versions->count()>1)
        <h2>Revenir à un réglage d’avant</h2>
        @foreach ($versions->skip(1) as $v)
            <p><a class="lien-compte" href="{{ AdressesEcole::fonctions($direction, ['fonction' => $fonction->id, 'version' => $v->revision]) }}">{{ $v->name }} · {{ $moment($v) }}</a></p>
        @endforeach
    @endif
</x-mise-en-page>
