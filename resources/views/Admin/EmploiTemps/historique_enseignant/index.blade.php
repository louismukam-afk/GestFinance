@extends('layouts.app')
@section('content')
<div class="container"><h3 class="text-primary">{{ $title }}</h3>
<a href="{{ route('emploi_temps.index') }}" class="btn btn-default">Ressources humaines</a>
<form method="get" class="row" style="margin-top:20px">
<div class="col-sm-4 form-group"><label>Enseignant</label><select name="id_personnel" required class="form-control"><option value="">Choisir un enseignant</option>@foreach($personnels as $p)<option value="{{ $p->id }}" {{ (string)($data['id_personnel'] ?? '') === (string)$p->id ? 'selected' : '' }}>{{ $p->nom }}</option>@endforeach</select></div>
<div class="col-sm-3 form-group"><label>Debut</label><input type="date" name="date_debut" class="form-control" value="{{ $data['date_debut'] ?? '' }}"></div>
<div class="col-sm-3 form-group"><label>Fin</label><input type="date" name="date_fin" class="form-control" value="{{ $data['date_fin'] ?? '' }}"></div>
<div class="col-sm-2" style="padding-top:25px"><button class="btn btn-primary">Consulter</button></div></form>
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@if($personnel)
<h4>Sanctions dans les ordres valides</h4>
<p>Ces montants proviennent des details archives des ordres. Le solde de sanction reporte est en cours d'integration et n'est pas encore disponible.</p>
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Import</th><th>Ordre</th><th>Mois</th><th>Entite</th><th>Sanction retenue</th></tr></thead><tbody>
@forelse($retenues as $retenue)<tr><td>#{{ $retenue['import'] }}</td><td>#{{ $retenue['ordre'] }}</td><td>{{ $retenue['mois'] }}</td><td>{{ $retenue['entite'] }}</td><td>{{ $retenue['sanction'] === null ? 'Non archivee' : number_format($retenue['sanction'], 2, ',', ' ').' FCFA' }}</td></tr>@empty<tr><td colspan="5">Aucun detail de sanction archive pour cette selection.</td></tr>@endforelse
</tbody></table></div>
<p>Imports dont la periode chevauche la selection. Les documents couvrent chaque import entier.</p>
<a class="btn btn-info" href="{{ route('historique_enseignant.synthese', $data) }}">Synthese des paiements</a>
<div class="table-responsive" style="margin-top:15px"><table class="table table-bordered table-striped"><thead><tr><th>Import</th><th>Periode</th><th>Documents de {{ $personnel->nom }}</th></tr></thead><tbody>
@forelse($imports as $import)
<tr><td>#{{ $import->id }} - {{ $import->libelle }}</td><td>{{ $import->date_debut->format('d/m/Y') }} - {{ $import->date_fin->format('d/m/Y') }}</td><td>
@if($import->pointages_personnel_count)<a class="btn btn-default btn-sm" target="_blank" href="{{ route('historique_enseignant.pointages', ['import' => $import->id, 'id_personnel' => $personnel->id]) }}">Pointages</a>@endif
@if($import->heures_personnel_count)
<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="{{ route('biometrie_heures.pdf', ['id_biometrie_import' => $import->id, 'id_personnel' => $personnel->id, 'tableau' => 'detail']) }}">Détail des heures</a>
<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="{{ route('biometrie_heures.pdf', ['id_biometrie_import' => $import->id, 'id_personnel' => $personnel->id, 'tableau' => 'totaux']) }}">Rapport global</a>
<a class="btn btn-default btn-sm" target="_blank" href="{{ route('biometrie_heures.rapport_import', ['import' => $import->id, 'rapport' => 'discipline', 'id_personnel' => $personnel->id]) }}">Discipline</a>
<a class="btn btn-default btn-sm" target="_blank" href="{{ route('biometrie_heures.rapport_import', ['import' => $import->id, 'rapport' => 'financier', 'id_personnel' => $personnel->id]) }}">Impact paie</a>@endif
@if($import->heures_personnel_count || in_array($import->id, $archives))<a class="btn btn-primary btn-sm" target="_blank" href="{{ route('bulletins_vacataires.pdf', ['import' => $import->id, 'id_personnel' => $personnel->id]) }}">Bulletin de paie</a>@endif
</td></tr>@empty<tr><td colspan="3">Aucun import pour cette selection.</td></tr>@endforelse</tbody></table></div>@endif</div>
@endsection
