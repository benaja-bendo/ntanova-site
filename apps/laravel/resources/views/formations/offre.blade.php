@use('App\Support\Enseignement')
@use('App\Models\CampusProgram')
<p>{{ implode(' · ',array_filter([Enseignement::CYCLES[$offre['cycle']],$offre['domain_name'],...Enseignement::details(new CampusProgram($offre))])) }}</p>
@if ($offre['admission_level'] || $offre['selection'] || $offre['diploma_issuer'])
    <p>{{ implode(' · ',array_filter([$offre['admission_level'],Enseignement::SELECTION[$offre['selection']] ?? null,
        $offre['diploma_issuer'] ? 'Diplôme délivré par '.$offre['diploma_issuer'] : null])) }}</p>
@endif
@foreach ($offre['sessions'] as $groupe)
    <p><strong>{{ $groupe['title'] }}</strong></p>
    @include('formations.seance')
@endforeach
