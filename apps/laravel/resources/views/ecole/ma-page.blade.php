@use('App\Actions\Pages\LignesDeMaPage')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@use('App\Support\TelephoneCongo')
@php
    $apercuUrl = AdressesEcole::apercuFamille($site, $mandat);
    $urgentUrl = AdressesEcole::retraitUrgent($site, $mandat);
    $retirable = $mediasRetirables->isNotEmpty() || filled($telephoneRetirable);
@endphp
{{-- Ce que lisent les familles, rubrique par rubrique, et ce qui attend. La même page sert à l'école et à NTanova, chacune avec ses mots et ses gestes. --}}
<x-mise-en-page :mandat="$mandat" :titre="$mandat ? 'Ma page · '.$site->displayName() : 'Corriger la page · '.$site->institution->name" :ecole="$site->institution">
    @if ($mandat)
        <x-contexte :mandat="$mandat" :site="$site"/>
        @if ($lieux->count() > 1)
            <nav class="lieux-freres" aria-label="Vos lieux">
                @foreach ($lieux as $lieu)
                    @if ($lieu->is($site))<strong aria-current="page">{{ $lieu->displayName($lieux) }}</strong>
                    @else<a href="{{ AdressesEcole::maPage($lieu, $mandat) }}">{{ $lieu->displayName($lieux) }}</a>@endif
                @endforeach
            </nav>
        @endif
    @else
        <p class="contexte">{{ $site->displayName() }}@if ($site->public_number) · nº {{ $site->public_number }}@else · Page pas encore en ligne @endif</p>
        @if (! Place::portee(request()) && auth()->user()->peutEnInterne('decider'))
            <p><a class="lien-compte" href="{{ route('admin.catalogue.site', $site) }}">Dossier de l’école</a></p>
        @endif
    @endif

    @if ($masques)
        <div class="attention" role="status">
            @foreach ($masques as $phrase)
                <p>{{ $phrase }}</p>
            @endforeach
            <p>NTanova traite {{ $mandat ? 'votre' : 'la' }} demande de retrait urgent en priorité.</p>
            @if ($estPubliee)
                <p><a class="lien-compte" href="{{ $site->adressePublique() }}/">Vérifier sur la page publique</a></p>
            @endif
        </div>
    @endif

    @if ($aConfirmer->isNotEmpty() || $accordsAConfirmer->isNotEmpty())
        <section id="a-confirmer" aria-labelledby="titre-a-confirmer">
            <h2 id="titre-a-confirmer">À confirmer ({{ $aConfirmer->count() + $accordsAConfirmer->count() }})</h2>
            @foreach ($aConfirmer as $item)
                @include($item instanceof ProgramProposal ? 'formations.suivi' : 'rubriques.suivi', ['relecture' => false, 'decision' => false, 'publication' => false])
            @endforeach
            @foreach ($accordsAConfirmer as $item)
                <x-accord-a-confirmer :item="$item" :site="$site" :mandat="$mandat"/>
            @endforeach
        </section>
    @endif

    <div class="ma-page">
        <section class="etat-page" aria-label="{{ $mandat ? 'Où en est votre page' : 'Où en est la page' }}">
            @if ($etatPage)
                <h2 data-ton="{{ $etatPage['ton'] }}"><x-public.icone :nom="$etatPage['ton'] === 'publie' ? 'coche' : 'horloge'"/>{{ $etatPage['titre'] }}</h2>
                <p>{{ $etatPage['phrase'] }}</p>
                <p class="indication">Chaque modification envoyée ici est relue par NTanova avant de paraître sur la page publique.</p>
            @elseif ($blocageRepresentation)
                <x-ui.message><x-raison :phrase="$blocageRepresentation" :ecole="$site->institution_id"/></x-ui.message>
            @elseif ($ecoleConfirme)
                <p>L’école confirme chaque correction avant qu’elle paraisse.</p>
            @else
                <p>Choisis ce que tu veux corriger. Rien ne paraît sans une décision de NTanova.</p>
            @endif
            <div class="ma-page-barre">
                @if ($estPubliee)
                    <x-ui.bouton href="{{ $apercuUrl }}">Aperçu famille</x-ui.bouton>
                    <x-ui.bouton href="{{ $site->adressePublique() }}/" second>Voir la page publique</x-ui.bouton>
                @else
                    <x-ui.bouton href="{{ Place::garder(route('admin.catalogue.publier.voir', $site)) }}">Préparer {{ $site->miseEnLigne() }}</x-ui.bouton>
                @endif
            </div>
            @if ($retirable)<p><a class="lien-compte" href="#titre-retrait-urgent">Retirer vite une photo ou un numéro</a></p>@endif
        </section>

        @if ($suivisUnifies !== [])
            <section class="demandes-page" id="suivi" aria-labelledby="titre-demandes">
                <h2 id="titre-demandes">{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }} ({{ count($suivisUnifies) }})</h2>
                <ul class="dossier">
                    @foreach ($suivisUnifies as $suivi)
                        <li>
                            <p>
                                @if ($suivi['urgent'])<x-ui.etat ton="urgent">Prioritaire · Urgent</x-ui.etat>@endif
                                <strong>{{ $suivi['titre'] }}</strong> · {{ $suivi['resume'] }}
                            </p>
                            <p class="demande-suite"><x-ui.etat :ton="$suivi['pastille']">{{ $suivi['etat'] }}</x-ui.etat> <span class="indication">{{ $suivi['date'] }}</span></p>
                            @if (filled($suivi['motif']))<p class="demande-motif">{{ $suivi['motif'] }}</p>@endif
                            @if (filled($suivi['revient'] ?? null))<p><strong>{{ $suivi['revient'] }}</strong></p>@endif
                            <p class="demande-gestes">
                                <a @class(['revoir' => $suivi['circuit'] === 'refus']) href="{{ $suivi['url'] }}">{{ $suivi['geste'] }}</a>
                                @if ($suivi['apercu_url'])<a href="{{ $suivi['apercu_url'] }}" aria-label="Prévisualiser cette modification : {{ $suivi['titre'] }}">Prévisualiser</a>@endif
                            </p>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="groupes-page">
            @foreach ($groupes as $titre => $lignes)
                <section class="dossier rubriques-dossier" aria-labelledby="groupe-{{ Str::slug($titre) }}">
                    <h2 id="groupe-{{ Str::slug($titre) }}" data-groupe><x-public.icone :nom="LignesDeMaPage::ICONES[$titre]"/>{{ $titre }}</h2>
                    <ul>
                        @foreach ($lignes as $ligne)
                            <li data-rubrique="{{ $ligne['cle'] }}" @if ($ligne['valeur'] === null) data-vide @endif>
                                <div>
                                    @if ($ligne['url'])<a href="{{ $ligne['url'] }}">{{ $ligne['titre'] }}</a>@else<strong>{{ $ligne['titre'] }}</strong>@endif
                                    <span @class(['valeur-rubrique', 'indication' => $ligne['valeur'] === null])>{{ $ligne['valeur'] ?? $ligne['utilite'] }}</span>
                                    @if ($ligne['date'])<span class="indication">{{ $ligne['date'] }}</span>@endif
                                    <span class="etats-rubrique">@foreach ($ligne['etats'] as $etat)<x-ui.etat :ton="$etat['ton']">{{ $etat['libelle'] }}</x-ui.etat> @endforeach</span>
                                    @if ($ligne['motif'])<span class="indication">{{ $ligne['motif'] }}</span>@endif
                                    @if ($ligne['qui'])<span class="indication">{{ $ligne['qui'] }}</span>@endif
                                </div>
                                @if ($ligne['url'])<x-public.icone nom="chevron"/>@endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>

        <section aria-labelledby="titre-et-aussi">
            <h2 id="titre-et-aussi">Et aussi</h2>
            <div class="lignes-courtes">
                @if ($peutConfirmer)<x-ui.ligne href="{{ AdressesEcole::confirmer($site, $mandat) }}"><strong>Confirmer la page</strong><span>Dire aux familles que tout est juste</span></x-ui.ligne>@endif
                @if ($mandat && $site->public_number)
                    <x-ui.ligne href="{{ AdressesEcole::historique($site, $mandat) }}"><strong>Historique des modifications</strong></x-ui.ligne>
                @elseif (! $mandat)
                    <x-ui.ligne href="{{ Place::garder(route('admin.historique', ['site' => $site->id])) }}"><strong>Historique des modifications</strong></x-ui.ligne>
                @endif
            </div>
            <x-affiche-ecole :etat="$affiche" :site="$site"/>
        </section>

        @if ($retirable)
            <section class="dossier retrait-urgent" aria-labelledby="titre-retrait-urgent">
                <h2 id="titre-retrait-urgent">Demander un retrait urgent</h2>
                <p>Un visage reconnaissable, un numéro qui n’est plus à l’école : les familles ne le voient plus dès l’envoi. NTanova vérifie ensuite.</p>
                @if (filled($telephoneRetirable))
                    <details id="retrait-numero" @if ($retraitOuvert === 'telephone') open @endif>
                        <summary>Retirer le numéro {{ TelephoneCongo::lisible($telephoneRetirable) ?? $telephoneRetirable }}</summary>
                        <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent du numéro public">
                            @csrf
                            <input type="hidden" name="rubrique" value="telephone">
                            <input type="hidden" name="cible" value="{{ $telephoneRetirable }}">
                            <x-ui.champ nom="motif" id="urgent-tel-motif" libelle="Pourquoi retirer ce numéro en urgence ?" lignes="2" :fautif="old('rubrique') === 'telephone'" minlength="3" maxlength="500" required>{{ old('rubrique') === 'telephone' ? old('motif') : '' }}</x-ui.champ>
                            <button type="submit" value="retirer">Retirer le numéro en urgence</button>
                        </form>
                    </details>
                @endif
                @if ($mediasRetirables->isNotEmpty())
                    <details id="retrait-photo" @if ($retraitOuvert === 'photos') open @endif>
                        <summary>Retirer une photo</summary>
                        <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent d’une photo" data-retrait-photo>
                            @csrf
                            <input type="hidden" name="rubrique" value="photos">
                            <fieldset class="choix-photos">
                                <legend>Quelle photo retirer ?</legend>
                                @if (old('rubrique') === 'photos')<x-erreur champ="cible"/>@endif
                                @foreach ($mediasRetirables as $media)
                                    <label class="choix-photo">
                                        <input type="radio" name="cible" value="{{ $media->id }}" required @checked(old('cible') === $media->id)>
                                        @if ($estPubliee)<img src="{{ route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']) }}" alt="{{ $media->alt_text }}" width="{{ $media->width }}" height="{{ $media->height }}" loading="lazy">@endif
                                        <span class="nom-photo">{{ $nomsDesPhotos[$media->id] }}
                                            @if ($media->caption || isset(ContenuRubrique::SUJETS_MEDIA[$media->subject]))<span class="indication">{{ $media->caption ?: ContenuRubrique::SUJETS_MEDIA[$media->subject] }}</span>@endif
                                            @if ($media->taken_at)<span class="indication">Prise le {{ Enseignement::date($media->taken_at) }}</span>@endif
                                        </span>
                                    </label>
                                @endforeach
                            </fieldset>
                            <x-ui.champ nom="motif" id="urgent-photo-motif" libelle="Pourquoi retirer cette photo en urgence ?" lignes="2" :fautif="old('rubrique') === 'photos'" minlength="3" maxlength="500" required>{{ old('rubrique') === 'photos' ? old('motif') : '' }}</x-ui.champ>
                            <div class="photo-choisie" role="status" data-photo-choisie hidden><p>Cette photo part tout de suite&nbsp;:<br><strong></strong></p></div>
                            <button type="submit" value="retirer">Retirer cette photo en urgence</button>
                        </form>
                    </details>
                @endif
            </section>
            @vite('resources/js/retrait-photo.js')
        @endif
    </div>
</x-mise-en-page>
