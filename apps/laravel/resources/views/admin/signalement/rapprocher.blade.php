@use('App\Support\Demandes\Place')
@use('App\Enums\Publication')
@use('App\Models\SchoolReportPhoto')
<p>
    <strong>{{ $site->institution->name }}</strong>@if ($site->label) · {{ $site->label }}@endif<br>
    {{ $site->city ?? 'Ville à vérifier' }} {{ $site->district }} · {{ $site->publication->libelle() }}
    @if ($site->publication === Publication::Publiee && $site->public_number)
        · <a href="{{ $site->adressePublique() }}/">Voir la page publique</a>
    @endif
</p>
<form id="fiche" method="post" action="{{ Place::garder(route('admin.signalements.decider', $item)) }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    <input type="hidden" name="geste" value="rattacher">
    <input type="hidden" name="site" value="{{ $site->id }}">
    <x-erreur champ="version_fiche" viser/>
    <x-erreur champ="choix" viser/>
    @if ($rapprochement && $rapprochement['lignes'])
        <input type="hidden" name="version_fiche" value="{{ $rapprochement['version'] }}">
        <p>Choisis ligne par ligne. {{ $ecoleConfirme ? 'Cette école a un compte : chaque changement retenu lui sera envoyé et ne paraîtra qu’avec son accord.' : 'Chaque changement retenu sera relu avant de paraître : la page ne bouge pas maintenant.' }}</p>
        @foreach ($rapprochement['lignes'] as $ligne)
            @php($retenu = $errors->has('version_fiche') ? $ligne['choix'] : old('choix.'.$ligne['cle'], $ligne['choix']))
            <fieldset class="rapprochement">
                <legend>{{ $ligne['champ'] }}</legend>
                @if ($ligne['choix'] === null)
                    <p>Fiche actuelle : {{ $ligne['fiche'] ?? 'non renseigné' }}<br>Relevé : {{ $ligne['releve'] }}</p>
                @else
                    <div>
                        <label>
                            <input type="radio" name="choix[{{ $ligne['cle'] }}]" value="garder" @checked($retenu === 'garder')>
                            <span><strong>Garder</strong> · fiche actuelle<br>{{ $ligne['fiche'] ?? 'Non renseigné' }}</span>
                        </label>
                        <label>
                            <input type="radio" name="choix[{{ $ligne['cle'] }}]" value="remplacer" @checked($retenu === 'remplacer')>
                            <span><strong>{{ $ligne['geste'] }}</strong> · relevé<br>{{ $ligne['releve'] }}</span>
                        </label>
                    </div>
                @endif
                @if ($ligne['note'])<p class="indication">{{ $ligne['note'] }}</p>@endif
            </fieldset>
        @endforeach
    @elseif ($rapprochement && $rapprochement['modifiable'])
        <p>Tout ce que le relais a relevé figure déjà sur la fiche.</p>
    @elseif ($rapprochement)
        <x-ui.message>Cette fiche est retirée ou suspendue : le relevé peut y être rattaché, sans rien y changer.</x-ui.message>
    @endif
    @if ($photosPage && $photosPage['choix']->isNotEmpty())
        <fieldset class="rapprochement" id="photo-de-la-page">
            <legend>Photo de la page</legend>
            <p>La page n’a pas de photo. {{ $ecoleConfirme ? 'Une photo choisie ici sera envoyée à l’école et ne paraîtra qu’avec son accord.' : 'Une photo choisie ici sera relue avant de paraître.' }}</p>
            <x-erreur champ="photo" viser/>
            <div>
                @foreach ($photosPage['choix'] as $photo)
                    <label>
                        <input type="radio" name="photo" value="{{ $photo->id }}" @checked(old('photo') === $photo->id)>
                        <span><strong>Proposer</strong> · {{ SchoolReportPhoto::ROLES[$photo->role] }}
                            <img src="{{ route('admin.signalements.photo', [$item, $photo]) }}" width="{{ $photo->width }}" height="{{ $photo->height }}" loading="lazy" alt=""></span>
                    </label>
                @endforeach
                <label>
                    <input type="radio" name="photo" value="" @checked(old('geste') === 'rattacher' && request()->old() && array_key_exists('photo', request()->old()) && old('photo') === null)>
                    <span><strong>Aucune pour l’instant</strong><br>Les photos du relevé restent privées. Tu les retrouves dans « Photos » de cette école.</span>
                </label>
            </div>
            <label class="mt-2"><input type="checkbox" name="controle_personnes" value="1" @checked(old('controle_personnes'))> <span>Sans enfant ni personne reconnaissable (obligatoire pour proposer une photo)</span></label>
        </fieldset>
    @elseif ($photosPage && $photosPage['note'])
        <p class="indication">{{ $photosPage['note'] }} Celles du relevé restent privées : tu les retrouves dans « Photos » de cette école.</p>
    @endif
    @if ($rapprochement && $rapprochement['pareils'])
        <p class="indication">Déjà pareil : {{ implode(', ', $rapprochement['pareils']) }}.</p>
    @endif
    @if ($rapprochement && $rapprochement['modifiable'] && $releve['formations'])
        <p class="indication">Les formations vues et absentes de la fiche deviendront une question à poser à l’école, jamais une formation publiée d’office.</p>
    @endif
    <label><input type="checkbox" name="compare" value="1" required @checked(old('geste') === 'rattacher' && old('compare') && ! $errors->has('version_fiche'))> C’est bien la même école, au même endroit.</label>
    <x-erreur champ="compare" viser/>
    <label for="rattacher-message">Message envoyé {{ $releve ? 'au relais' : 'à la personne' }}</label>
    <textarea id="rattacher-message" name="message" rows="3" maxlength="500" required>{{ old('geste') === 'rattacher' ? old('message') : 'Merci. NTanova connaît déjà cette école : ces renseignements servent à relire sa fiche.' }}</textarea>
    @if (old('geste') === 'rattacher')<x-erreur champ="message" viser/>@endif

    @if ($gain)@include('admin.signalement.gain', ['sien' => old('geste') === 'rattacher'])@endif
    <button type="submit">Rattacher à cette fiche</button>
</form>
