{{-- Le choix direct se lit sans script ; les six questions sont une autre lecture des mêmes correspondances. --}}
<section class="cadre or-bloc" id="o-activites" aria-labelledby="titre-activites" data-orientation tabindex="-1">
    <h2 id="titre-activites">Qu’aimez-vous faire&nbsp;?</h2>
    <p class="or-chapo">Choisissez une activité pour voir où elle peut mener. Essayez-en autant que vous voulez.</p>

    <div data-direct>
        <button class="bouton secondaire or-guider" type="button" data-guider hidden>Répondre à six questions</button>
        <ul class="or-activites">
            @foreach($activites as $activite)
                <li @class(['or-carte', 'or-carte-unique' => count($activite['pistes']) === 1])>
                    <img src="/build/assets/orientation/{{ $activite['dessin'] }}.svg" width="96" height="69" loading="lazy" alt="">
                    <div>
                        <h3>{{ $activite['texte'] }}</h3>
                        <ul>
                            @foreach($activite['pistes'] as $slug => $piste)
                                <li><a href="{{ route('orienter.domaine', $slug) }}/">{{ $piste['titre'] }}<x-public.icone nom="chevron"/></a></li>
                            @endforeach
                        </ul>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="actions or-directs">
            <span>Ou directement&nbsp;:</span>
            @foreach($directs as $slug => $titre)
                <a href="{{ route('orienter.domaine', $slug) }}/">{{ $titre }}</a>
            @endforeach
        </div>
        <div class="actions">
            <a class="lien-icone" href="{{ route('orienter.domaines') }}/">Tous les domaines <x-public.icone nom="fleche"/></a>
        </div>
    </div>

    <div class="or-quiz" data-quiz hidden>
        <div data-questions>
            @foreach($activites as $activite)
                <div class="or-question" data-question hidden>
                    <p class="note">Activité {{ $loop->iteration }} sur {{ $loop->count }}</p>
                    <progress value="{{ $loop->iteration }}" max="{{ $loop->count }}" aria-label="Progression"></progress>
                    <img src="/build/assets/orientation/{{ $activite['dessin'] }}.svg" width="140" height="100" loading="lazy" alt="">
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
            <p data-aucune hidden>Vous n’avez retenu aucune activité. Recommencez ou regardez <a href="{{ route('orienter.domaines') }}/">tous les domaines</a>.</p>
            @foreach($activites as $activite)
                <div class="or-piste" data-piste hidden>
                    <h4>Vous aimez {{ $activite['aime'] }}.</h4>
                    <ul>
                        @foreach($activite['pistes'] as $slug => $piste)
                            <li data-domaine="{{ $slug }}">
                                <a href="{{ route('orienter.domaine', $slug) }}/">{{ $piste['titre'] }}<x-public.icone nom="chevron"/></a>
                                <span class="note">{{ $piste['compte'] ?? 'Aucune formation publiée pour le moment' }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p>{{ $activite['conseil'] }}</p>
                </div>
            @endforeach
        </div>
        <div class="actions or-retours">
            <button type="button" data-precedent hidden>Revenir à l’activité précédente</button>
            <button type="button" data-recommencer hidden>Recommencer</button>
            <button type="button" data-fermer>Revenir au choix direct</button>
        </div>
        <p class="note">Aucune note. Vos réponses restent sur cette page et s’effacent quand vous la rechargez.</p>
    </div>
</section>
