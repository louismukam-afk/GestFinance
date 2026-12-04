<h4>{{ $titre }}</h4>
<div class="table-responsive"><table class="table table-bordered table-striped">
<thead><tr><th>Entité</th><th>Cycle</th><th>Filière</th><th>Niveau</th><th>Spécialité / total</th>@foreach($colonnes as $libelle)<th>{{ $libelle }}</th>@endforeach</tr></thead>
<tbody>
@forelse($lignes->groupBy('entite_id') as $entite)
    @foreach($entite->groupBy('cycle_id') as $cycle)
        @foreach($cycle->groupBy('filiere_id') as $filiere)
            @foreach($filiere->groupBy('niveau_id') as $niveau)
                @foreach($niveau->groupBy('specialite_id') as $specialite)
                    @php($r = $specialite->first())
                    <tr><td>{{ $r['entite'] }}</td><td>{{ $r['cycle'] }}</td><td>{{ $r['filiere'] }}</td><td>{{ $r['niveau'] }}</td><td>{{ $r['specialite'] }}</td>
                    @foreach($colonnes as $champ => $libelle)<td class="montant">{{ $specialite->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($specialite->sum($champ), 2, ',', ' ') }}</td>@endforeach</tr>
                @endforeach
                <tr><th colspan="4">Total niveau : {{ $niveau->first()['niveau'] }} ({{ $filiere->first()['filiere'] }})</th><th></th>
                @foreach($colonnes as $champ => $libelle)<th class="montant">{{ $niveau->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($niveau->sum($champ), 2, ',', ' ') }}</th>@endforeach</tr>
            @endforeach
        @endforeach
        <tr><th colspan="5">Total cycle : {{ $cycle->first()['cycle'] }} — {{ $entite->first()['entite'] }}</th>
        @foreach($colonnes as $champ => $libelle)<th class="montant">{{ $cycle->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($cycle->sum($champ), 2, ',', ' ') }}</th>@endforeach</tr>
    @endforeach
    <tr><th colspan="5">Total entité : {{ $entite->first()['entite'] }}</th>
    @foreach($colonnes as $champ => $libelle)<th class="montant">{{ $entite->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($entite->sum($champ), 2, ',', ' ') }}</th>@endforeach</tr>
@empty
<tr><td colspan="{{ 5 + count($colonnes) }}">Aucune donnée.</td></tr>
@endforelse
</tbody><tfoot><tr><th colspan="5">Total général</th>@foreach($colonnes as $champ => $libelle)<th class="montant">{{ $lignes->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($lignes->sum($champ), 2, ',', ' ') }}</th>@endforeach</tr></tfoot>
</table></div>
<p><strong>Totaux par spécialité pour chaque entité</strong> (tous cycles, filières et niveaux confondus).</p>
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Entité</th><th>Spécialité</th>@foreach($colonnes as $libelle)<th>{{ $libelle }}</th>@endforeach</tr></thead><tbody>
@forelse($lignes->groupBy('entite_id') as $entite)
    @foreach($entite->groupBy('specialite_id') as $specialite)
    <tr><td>{{ $specialite->first()['entite'] }}</td><td>{{ $specialite->first()['specialite'] }}</td>
    @foreach($colonnes as $champ => $libelle)<td class="montant">{{ $specialite->contains(fn($x) => !isset($x[$champ])) ? 'Incomplet' : number_format($specialite->sum($champ), 2, ',', ' ') }}</td>@endforeach</tr>
    @endforeach
@empty<tr><td colspan="{{ 2 + count($colonnes) }}">Aucune donnée.</td></tr>@endforelse
</tbody></table></div>
