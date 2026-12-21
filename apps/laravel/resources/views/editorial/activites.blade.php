<section class="ed-activites" id="o-activites" aria-labelledby="titre-activites" data-orientation>
    <div class="cadre ed-section">
        <div class="ed-consigne">
            <p class="ed-kicker">Six activités, à votre rythme</p>
            <h2 id="titre-activites">Qu’aimez-vous faire&nbsp;?</h2>
            <p>Pour chaque activité qui vous plaît, découvrez des domaines à explorer et une question à poser à une école.</p>
            <p>Aucune note. Vos réponses restent sur cette page et s’effacent quand vous la rechargez.</p>
            <a href="#o-domaines">Voir directement les dix domaines</a>
        </div>
        <div class="panneau" data-quiz hidden>
            <div data-questions>
                @foreach($activites as $activite)
                    <div class="ed-question" data-question hidden>
                        <p class="note">Activité {{ $loop->iteration }} sur {{ $loop->count }}</p>
                        <progress value="{{ $loop->iteration }}" max="{{ $loop->count }}" aria-label="Progression"></progress>
                        <img src="/dessins/{{ $activite['dessin'] }}.svg" width="140" height="112" alt="">
                        <h3 tabindex="-1">{{ $activite['texte'] }}</h3>
                    </div>
                @endforeach
                <div class="actions">
                    <button class="bouton" type="button" data-choix="oui">J’aime</button>
                    <button class="bouton secondaire" type="button" data-choix="peut">Je ne sais pas</button>
                    <button class="bouton secondaire" type="button" data-choix="non">Je n’aime pas</button>
                </div>
            </div>
            <div data-resultats hidden>
                <h3 tabindex="-1">Vos pistes à explorer</h3>
                <p data-aucune hidden>Vous n’avez retenu aucune activité. D’autres idées vous attendent parmi les <a href="#o-domaines">dix domaines de formation</a>.</p>
                @foreach($activites as $activite)
                    <div class="ed-piste" data-piste hidden>
                        <h4>Vous aimez {{ $activite['aime'] }}.</h4>
                        <ul>
                            @foreach($activite['pistes'] as $cle => $piste)
                                <li data-domaine="{{ $cle }}">
                                    @if($piste['lien'])
                                        <a href="{{ $piste['lien'] }}">{{ $piste['titre'] }} · {{ $piste['compte'] }}</a>
                                        <span>Par exemple, {{ $piste['exemple'] }}</span>
                                    @else
                                        <b>{{ $piste['titre'] }}</b>
                                        <span class="note">Aucune formation publiée pour le moment.</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <p>{{ $activite['conseil'] }}</p>
                    </div>
                @endforeach
            </div>
            <div class="actions">
                <button class="ed-retour" type="button" data-precedent hidden>Revenir à l’activité précédente</button>
                <button class="ed-retour" type="button" data-recommencer hidden>Recommencer</button>
            </div>
        </div>
    </div>
</section>
